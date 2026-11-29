<?php
/**
 * Launch Providers
 *
 * The authoritative list of Git hosts a theme or plugin may be installed from
 * by pasting a repository URL, together with the parser that turns such a URL
 * into the provider/owner/repo triple the installer needs.
 *
 * The URL shortcut is deliberately hosted-only. Every other host — including
 * a self-hosted GitLab instance — must be configured through the ordinary
 * provider/owner/repository fields, where the enterprise URL is supplied and
 * validated separately. Letting a pasted URL name an arbitrary host would turn
 * the install shortcut into a request-forwarding primitive aimed at any
 * address the server can reach.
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
 * Hosted Git provider identities and their URL parser.
 *
 * Only the three hosted domains are launchable from a pasted URL. Self-hosted
 * instances remain fully supported by the provider drivers — they are simply
 * reached through the manual configuration form rather than this shortcut.
 *
 * @package Puck_Push_Pull
 */
class Puck_Launch_Providers {

	/**
	 * Provider identifiers accepted by the install-from-URL shortcut.
	 *
	 * @var string[]
	 */
	const IDS = array( 'github', 'gitlab', 'bitbucket' );

	/**
	 * Map of allowed hosted domains to provider identifiers.
	 *
	 * Exact matches only: a subdomain or lookalike suffix is not equal to one
	 * of these hosts and is therefore rejected.
	 *
	 * @var array<string, string>
	 */
	const HOSTS = array(
		'github.com'    => 'github',
		'gitlab.com'    => 'gitlab',
		'bitbucket.org' => 'bitbucket',
	);

	/**
	 * Static helpers only; this class is never instantiated.
	 */
	private function __construct() {
	}

	/**
	 * Returns the authoritative list of launch provider identifiers.
	 *
	 * @return string[]
	 */
	public static function ids() {
		return self::IDS;
	}

	/**
	 * Whether a provider identifier is one of the launch providers.
	 *
	 * The comparison is made on the sanitized key so callers passing a value
	 * straight from a form field get the same answer as callers passing a
	 * canonical identifier.
	 *
	 * @param string $provider_id Provider identifier.
	 * @return bool
	 */
	public static function is_launch( $provider_id ) {
		$key = function_exists( 'sanitize_key' )
			? sanitize_key( (string) $provider_id )
			: strtolower( (string) $provider_id );

		return in_array( $key, self::IDS, true );
	}

	/**
	 * Parses a hosted repository URL into provider, owner and repository name.
	 *
	 * Accepted forms are HTTPS/HTTP web URLs and SCP-style SSH URLs for the
	 * three hosted domains. Query strings, fragments, a trailing slash and a
	 * `.git` suffix are ignored. GitLab subgroups are kept in the owner as a
	 * slash-separated namespace; GitHub and Bitbucket owners are single
	 * segments. Credentials are stripped, except that a value resembling a
	 * token is rejected outright rather than silently discarded.
	 *
	 * @param string $url Repository URL.
	 * @return array|WP_Error Array with provider, owner and repo_name on success.
	 */
	public static function parse_repository_url( $url ) {
		if ( ! is_string( $url ) ) {
			return self::invalid_url( 'The repository URL must be a string.' );
		}

		$url = trim( $url );
		if ( '' === $url ) {
			return self::invalid_url( 'The repository URL is empty.' );
		}

		// A query or fragment is never part of a repository path.
		$url = preg_replace( '/[?#].*$/', '', $url );
		if ( ! is_string( $url ) || '' === $url ) {
			return self::invalid_url( 'The repository URL is malformed.' );
		}

		if ( 1 === preg_match( '#^https?://#i', $url ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- fallback only for contexts where WordPress has not loaded wp_parse_url().
			$parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $url ) : parse_url( $url );

			if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
				return self::invalid_url( 'The repository URL is malformed.' );
			}

			$scheme = isset( $parts['scheme'] ) ? strtolower( (string) $parts['scheme'] ) : '';
			if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
				return self::invalid_url( 'Unsupported repository URL scheme.' );
			}

			$userinfo = '';
			if ( isset( $parts['user'] ) ) {
				$userinfo = (string) $parts['user'];
				if ( isset( $parts['pass'] ) ) {
					$userinfo .= ':' . (string) $parts['pass'];
				}
			}

			$host = strtolower( (string) $parts['host'] );
			$path = isset( $parts['path'] ) ? (string) $parts['path'] : '';
		} elseif ( 1 === preg_match( '#^(?:([^@\s]+)@)?([^:/\s]+):([^\s]+)$#', $url, $matches ) ) {
			// SCP-style SSH: [user@]host:owner/repo[.git].
			$userinfo = (string) $matches[1];
			$host     = strtolower( $matches[2] );
			$path     = (string) $matches[3];
		} else {
			return self::invalid_url( 'The repository URL is malformed.' );
		}

		if ( self::looks_like_token( $userinfo ) ) {
			return self::invalid_url( 'Embedded credentials are not allowed in a repository URL.' );
		}

		if ( ! isset( self::HOSTS[ $host ] ) ) {
			return self::invalid_url( 'Unsupported Git host: only github.com, gitlab.com and bitbucket.org can be installed by URL.' );
		}

		$provider  = self::HOSTS[ $host ];
		$segments  = self::path_segments( $path );
		$repo_name = count( $segments ) > 1 ? array_pop( $segments ) : '';

		// Strip the suffix before validation so `repo.git` and `repo` are the same
		// name, while a bare `.git` cannot slip through as a repository.
		if ( '' !== $repo_name ) {
			$repo_name = preg_replace( '#\.git$#i', '', $repo_name );
		}

		if ( ! self::valid_segment( $repo_name ) ) {
			return self::invalid_url( 'The repository URL must include a valid repository name.' );
		}

		if ( 'gitlab' === $provider ) {
			if ( empty( $segments ) ) {
				return self::invalid_url( 'The repository URL must include an owner.' );
			}

			foreach ( $segments as $segment ) {
				if ( ! self::valid_segment( $segment ) ) {
					return self::invalid_url( 'The GitLab namespace contains an invalid segment.' );
				}
			}

			$owner = implode( '/', $segments );
		} else {
			if ( 1 !== count( $segments ) || ! self::valid_segment( $segments[0] ) ) {
				return self::invalid_url( 'The repository URL must have a single owner segment.' );
			}

			$owner = $segments[0];
		}

		return array(
			'provider'  => $provider,
			'owner'     => $owner,
			'repo_name' => $repo_name,
		);
	}

	/**
	 * Builds the error used for every rejected URL.
	 *
	 * @param string $message Reason the URL was rejected.
	 * @return WP_Error
	 */
	private static function invalid_url( $message ) {
		return new WP_Error( 'puck_install_invalid_url', $message );
	}

	/**
	 * Splits a URL path into decoded, non-empty segments.
	 *
	 * Decoding before validation means `%2e%2e` is caught by the same segment
	 * check that catches a literal `..`.
	 *
	 * @param string $path URL path component.
	 * @return string[]
	 */
	private static function path_segments( $path ) {
		$segments = array();

		foreach ( explode( '/', str_replace( '\\', '/', (string) $path ) ) as $part ) {
			$decoded = rawurldecode( $part );
			if ( '' !== $decoded ) {
				$segments[] = $decoded;
			}
		}

		return $segments;
	}

	/**
	 * Validates one owner or repository path segment.
	 *
	 * Dots are allowed inside a name but a lone dot or double dot is traversal,
	 * not a name. The allowlist deliberately excludes slashes so a nested path
	 * cannot be folded into a single segment.
	 *
	 * @param string $segment Path segment.
	 * @return bool
	 */
	private static function valid_segment( $segment ) {
		if ( '' === $segment || '.' === $segment || '..' === $segment ) {
			return false;
		}

		return 1 === preg_match( '/^[A-Za-z0-9_.-]+$/', $segment );
	}

	/**
	 * Whether user information carries a credential rather than a plain SSH user.
	 *
	 * A `user:token` pair or a known token prefix is rejected even though the
	 * host is otherwise valid: a pasted URL must not be a way to hand the
	 * server a credential it did not ask for. The ordinary SSH user `git` is
	 * the one benign case and is stripped by the caller.
	 *
	 * @param string $userinfo URL user information.
	 * @return bool
	 */
	private static function looks_like_token( $userinfo ) {
		$userinfo = (string) $userinfo;

		if ( '' === $userinfo || 'git' === strtolower( $userinfo ) ) {
			return false;
		}

		if ( false !== strpos( $userinfo, ':' ) ) {
			return true;
		}

		if ( 1 === preg_match( '/^(?:gh[pousr]_[A-Za-z0-9]{16,}|github_pat_[A-Za-z0-9_]{20,}|glpat-[A-Za-z0-9_-]{16,}|xox[baprs]-|AKIA[0-9A-Z]{16}|AIza[0-9A-Za-z_-]{30,})/', $userinfo ) ) {
			return true;
		}

		return strlen( $userinfo ) > 64 && 1 === preg_match( '/^[A-Za-z0-9_-]+$/', $userinfo );
	}
}
