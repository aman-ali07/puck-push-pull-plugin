<?php
/**
 * Abstract Git Provider
 *
 * Implements shared HTTP handling, SSL verification rules, rate-limit tracking,
 * and error normalization across all provider drivers.
 *
 * This file is part of Puck Push & Pull.
 *
 * Puck Push & Pull is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 2 of the License, or
 * (at your option) any later version.
 *
 * Puck Push & Pull is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with Puck Push & Pull. If not, see <https://www.gnu.org/licenses/>.
 *
 * @package Puck_Push_Pull
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shared base for provider drivers with common HTTP, SSL, and rate-limit
 * handling.
 *
 * @package Puck_Push_Pull
 */
abstract class Puck_Abstract_Provider implements Puck_Git_Provider_Interface {

	/**
	 * Default HTTP request timeout in seconds.
	 */
	const HTTP_TIMEOUT = 35;

	/**
	 * Makes an authenticated HTTP GET request.
	 *
	 * @param string $url Target endpoint.
	 * @param array  $headers Additional headers.
	 * @return array|WP_Error Response or WP_Error.
	 */
	protected function http_get( $url, array $headers = array() ) {
		$args = array(
			'timeout'     => self::HTTP_TIMEOUT,
			'redirection' => 5,
			'headers'     => array_merge( $this->get_default_headers(), $headers ),
			'sslverify'   => $this->should_verify_ssl( $url ),
		);

		$response = wp_remote_get( $url, $args );
		return $this->handle_response( $response, $url );
	}

	/**
	 * Makes an authenticated HTTP POST or PUT request.
	 *
	 * An array body is encoded as JSON *and labelled as JSON*. The label is not
	 * decoration: Gitea/Forgejo (and therefore Codeberg) only parse the body when
	 * `Content-Type: application/json` is present. Without it the Contents API
	 * silently creates an empty file and rejects an update with "[SHA]:
	 * Required", both of which look like a successful call at the transport
	 * level — this was found by the live Gitea lane, not by any mocked test.
	 *
	 * A caller that passes its own `Content-Type` keeps it (Bitbucket sends a
	 * hand-built multipart body), and a string body is left untouched.
	 *
	 * @param string       $url Target endpoint.
	 * @param array|string $body Request body (raw JSON or array).
	 * @param array        $headers Additional headers.
	 * @param string       $method 'POST', 'PUT', 'PATCH'.
	 * @return array|WP_Error
	 */
	protected function http_request( $url, $body, array $headers = array(), $method = 'POST' ) {
		if ( is_array( $body ) ) {
			$body = wp_json_encode( $body );

			if ( ! isset( $headers['Content-Type'] ) && ! isset( $headers['content-type'] ) ) {
				$headers['Content-Type'] = 'application/json';
			}
		}

		$args = array(
			'method'      => $method,
			'timeout'     => self::HTTP_TIMEOUT,
			'redirection' => 5,
			'headers'     => array_merge( $this->get_default_headers(), $headers ),
			'body'        => $body,
			'sslverify'   => $this->should_verify_ssl( $url ),
		);

		$response = wp_remote_request( $url, $args );
		return $this->handle_response( $response, $url );
	}

	/**
	 * Default User-Agent and Accept headers.
	 *
	 * @return array
	 */
	protected function get_default_headers() {
		return array(
			'User-Agent' => 'Puck-Push-Pull/' . PUCK_VERSION . ' (WordPress; +' . home_url() . ')',
			'Accept'     => 'application/json',
		);
	}

	/**
	 * Whether a URL path addresses one specific repository.
	 *
	 * `filter_http_args()` runs on *every* HTTP request, not only package
	 * downloads, so it must attach a repository's credentials only to that
	 * repository's own URLs. Matching is segment-aware: a repository named
	 * `demo` must not match the path of `demo-extra`, and a query string that
	 * happens to contain `/owner/repo` must not match at all.
	 *
	 * @param string $url  Full request URL.
	 * @param string $path Path needle, e.g. '/repos/acme/demo-repo'.
	 * @return bool
	 */
	protected function url_targets_path( $url, $path ) {
		$request_path = wp_parse_url( $url, PHP_URL_PATH );
		if ( ! is_string( $request_path ) || '' === $request_path ) {
			return false;
		}

		$request_segments = array_values(
			array_filter(
				explode( '/', trim( $request_path, '/' ) ),
				static function ( $segment ) {
					return '' !== $segment;
				}
			)
		);
		$needle_segments  = array_values(
			array_filter(
				explode( '/', trim( (string) $path, '/' ) ),
				static function ( $segment ) {
					return '' !== $segment;
				}
			)
		);

		if ( empty( $needle_segments ) || count( $needle_segments ) > count( $request_segments ) ) {
			return false;
		}

		// Compare whole segments so a path such as `/v1/repos/acme/demo-repo`
		// matches, while `/v1/repos/acme/demo-repo-extra` and a query string
		// that merely contains the text do not.
		$last = count( $request_segments ) - count( $needle_segments );
		for ( $i = 0; $i <= $last; $i++ ) {
			if ( array_slice( $request_segments, $i, count( $needle_segments ) ) === $needle_segments ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a URL's host is exactly the expected host.
	 *
	 * A substring check is not a host check: `bitbucket.org.evil.example` and
	 * `evil.example/?next=bitbucket.org` both contain the expected text. Every
	 * credential-bearing filter must compare the parsed host instead.
	 *
	 * @param string $url  Full request URL.
	 * @param string $host Expected host name.
	 * @return bool
	 */
	protected function url_targets_host( $url, $host ) {
		$request_host = wp_parse_url( $url, PHP_URL_HOST );
		return is_string( $request_host ) && strtolower( $request_host ) === strtolower( (string) $host );
	}

	/**
	 * Adds authentication headers without overriding headers the caller set.
	 *
	 * The caller knows what it asked for: a raw-file read sends
	 * `Accept: application/vnd.github.v3.raw`, and replacing that with JSON made
	 * the driver parse a metadata document and return an empty body. An explicit
	 * `Authorization` from a driver's own request must likewise win.
	 *
	 * @param array $args    Request arguments.
	 * @param array $headers Headers to add when the caller supplied none.
	 * @return array
	 */
	protected function merge_request_headers( array $args, array $headers ) {
		$existing = isset( $args['headers'] ) && is_array( $args['headers'] ) ? $args['headers'] : array();

		$args['headers'] = array_merge( $headers, $existing );

		return $args;
	}

	/**
	 * Determines whether SSL verification should be enforced.
	 *
	 * @param string $url Target URL.
	 * @return bool
	 */
	protected function should_verify_ssl( $url ) {
		// Allow local development domains to bypass SSL checks if configured.
		if ( defined( 'PUCK_DISABLE_SSL_VERIFY' ) && PUCK_DISABLE_SSL_VERIFY ) {
			return false;
		}

		$host = wp_parse_url( $url, PHP_URL_HOST );

		// Bare `localhost` has no dot, so the dotted-suffix pattern below could
		// never match it; check it explicitly rather than leaving a dead branch
		// inside the pattern.
		if ( $host && ( 'localhost' === $host || preg_match( '/\.(local|test|localhost|localdomain)$/i', $host ) ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Standardizes and validates an HTTP response.
	 *
	 * @param array|WP_Error $response Result from wp_remote_*.
	 * @param string         $url Request URL.
	 * @return array|WP_Error Decoded JSON body on 2xx, or WP_Error.
	 */
	protected function handle_response( $response, $url ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code    = wp_remote_retrieve_response_code( $response );
		$body    = wp_remote_retrieve_body( $response );
		$headers = wp_remote_retrieve_headers( $response );

		// Track rate limits if provider emitted them.
		$this->record_rate_limits( $headers );

		$decoded = json_decode( $body, true );

		if ( $code >= 200 && $code < 300 ) {
			return is_array( $decoded ) ? $decoded : array( 'raw' => $body );
		}

		$error_message = sprintf( 'HTTP %d error when communicating with provider API.', $code );
		if ( is_array( $decoded ) ) {
			if ( ! empty( $decoded['message'] ) ) {
				$error_message = $decoded['message'];
			} elseif ( ! empty( $decoded['error'] ) ) {
				$error_message = is_string( $decoded['error'] ) ? $decoded['error'] : (string) wp_json_encode( $decoded['error'] );
			}
		}

		return new WP_Error(
			'puck_http_' . $code,
			$error_message,
			array(
				'status'  => $code,
				'url'     => $url,
				'headers' => $headers,
			)
		);
	}

	/**
	 * Inspects rate limit headers and stores in transient if close to depletion.
	 *
	 * @param array $headers Response headers.
	 * @return void
	 */
	protected function record_rate_limits( $headers ) {
		$remaining = null;
		$reset     = null;

		if ( isset( $headers['x-ratelimit-remaining'] ) ) {
			$remaining = (int) $headers['x-ratelimit-remaining'];
		} elseif ( isset( $headers['ratelimit-remaining'] ) ) {
			$remaining = (int) $headers['ratelimit-remaining'];
		}

		if ( isset( $headers['x-ratelimit-reset'] ) ) {
			$reset = (int) $headers['x-ratelimit-reset'];
		}

		if ( null !== $remaining && $remaining < 10 ) {
			set_transient(
				'puck_rate_warning_' . $this->get_id(),
				array(
					'remaining' => $remaining,
					'reset_at'  => $reset,
				),
				300
			);
		}
	}
}
