<?php
/**
 * Bitbucket Cloud Provider Driver
 *
 * Implements Atlassian Bitbucket 2.0 REST API:
 * - App Password authentication
 * - Archive download
 * - Multi-file commits via /src endpoint
 * - Secret query parameter webhook verification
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
 * Bitbucket Cloud driver using app-password authentication.
 *
 * @package Puck_Push_Pull
 */
class Puck_Provider_Bitbucket extends Puck_Abstract_Provider {

	/**
	 * Maximum branch reads when confirming a just-pushed commit.
	 */
	const READ_BACK_ATTEMPTS = 6;

	/**
	 * Unique provider identifier.
	 *
	 * @return string
	 */
	public function get_id() {
		return 'bitbucket';
	}

	/**
	 * Human-readable provider name.
	 *
	 * @return string
	 */
	public function get_name() {
		return 'Bitbucket';
	}

	/**
	 * Resolves API base URL.
	 *
	 * @param array $config Repository config.
	 * @return string
	 */
	protected function get_api_base( array $config ) {
		return 'https://api.bitbucket.org/2.0';
	}

	/**
	 * Generates auth headers.
	 *
	 * @param array $config Repository config.
	 * @return array
	 */
	protected function get_auth_headers( array $config ) {
		$token = isset( $config['token'] ) ? $config['token'] : '';
		if ( empty( $token ) && ! empty( $config['encrypted_token'] ) ) {
			$token = Puck_Secret_Vault::decrypt( $config['encrypted_token'] );
		}

		$headers = array(
			'Accept' => 'application/json',
		);

		if ( ! empty( $token ) ) {
			// In Bitbucket, App Passwords are used as Basic Auth (username:app_password).
			$username = ! empty( $config['owner'] ) ? $config['owner'] : '';
			if ( false !== strpos( $token, ':' ) ) {
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic authentication requires base64 credentials.
				$headers['Authorization'] = 'Basic ' . base64_encode( $token );
			} else {
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic authentication requires base64 credentials.
				$headers['Authorization'] = 'Basic ' . base64_encode( $username . ':' . $token );
			}
		}

		return $headers;
	}

	/**
	 * Tests connection to repository.
	 *
	 * @param array $config Repository config.
	 * @return array Array with 'success', 'message', and optional 'repo_info'.
	 */
	public function test_connection( array $config ) {
		$workspace = $config['owner'];
		$repo_slug = $config['repo_name'];
		$url       = $this->get_api_base( $config ) . "/repositories/{$workspace}/{$repo_slug}";

		$response = $this->http_get( $url, $this->get_auth_headers( $config ) );
		if ( is_wp_error( $response ) ) {
			return array(
				'success' => false,
				'message' => $response->get_error_message(),
			);
		}

		return array(
			'success'   => true,
			'message'   => sprintf( 'Successfully connected to Bitbucket repo %s/%s.', $workspace, $repo_slug ),
			'repo_info' => array(
				'default_branch' => isset( $response['mainbranch']['name'] ) ? $response['mainbranch']['name'] : 'main',
				'private'        => ! empty( $response['is_private'] ),
				'description'    => isset( $response['description'] ) ? $response['description'] : '',
			),
		);
	}

	/**
	 * Fetches latest commit on branch.
	 *
	 * @param array  $config Repository config.
	 * @param string $branch Branch name.
	 * @return array|WP_Error Array with 'sha', 'message', 'author', 'timestamp' or WP_Error.
	 */
	public function get_branch_commit( array $config, string $branch = 'main' ) {
		$workspace = $config['owner'];
		$repo_slug = $config['repo_name'];
		$url       = $this->get_api_base( $config ) . "/repositories/{$workspace}/{$repo_slug}/commits/" . rawurlencode( $branch );

		$response = $this->http_get( $url, $this->get_auth_headers( $config ) );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$latest = isset( $response['values'][0] ) ? $response['values'][0] : $response;

		return array(
			'sha'       => isset( $latest['hash'] ) ? $latest['hash'] : '',
			'message'   => isset( $latest['message'] ) ? $latest['message'] : '',
			'author'    => isset( $latest['author']['raw'] ) ? $latest['author']['raw'] : '',
			'timestamp' => isset( $latest['date'] ) ? strtotime( $latest['date'] ) : time(),
		);
	}

	/**
	 * Fetches latest tag.
	 *
	 * @param array $config Repository config.
	 * @return array|WP_Error Array with 'tag_name', 'name', 'zipball_url', 'body' or WP_Error.
	 */
	public function get_latest_release( array $config ) {
		$workspace = $config['owner'];
		$repo_slug = $config['repo_name'];
		$url       = $this->get_api_base( $config ) . "/repositories/{$workspace}/{$repo_slug}/refs/tags?sort=-target.date";

		$response = $this->http_get( $url, $this->get_auth_headers( $config ) );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( empty( $response['values'][0] ) ) {
			return new WP_Error( 'puck_no_tags', 'No tags found for this repository.' );
		}

		$tag = $response['values'][0];
		return array(
			'tag_name'     => isset( $tag['name'] ) ? $tag['name'] : '',
			'name'         => isset( $tag['name'] ) ? $tag['name'] : '',
			'zipball_url'  => "https://bitbucket.org/{$workspace}/{$repo_slug}/get/" . rawurlencode( $tag['name'] ) . '.zip',
			'body'         => isset( $tag['message'] ) ? $tag['message'] : '',
			'published_at' => isset( $tag['target']['date'] ) ? strtotime( $tag['target']['date'] ) : time(),
		);
	}

	/**
	 * Retrieves raw file content.
	 *
	 * @param array  $config Repository config.
	 * @param string $file_path Path relative to repo root.
	 * @param string $branch Target branch.
	 * @return string|WP_Error
	 */
	public function get_file_content( array $config, string $file_path, string $branch = 'main' ) {
		$workspace = $config['owner'];
		$repo_slug = $config['repo_name'];
		$url       = $this->get_api_base( $config ) . "/repositories/{$workspace}/{$repo_slug}/src/" . rawurlencode( $branch ) . '/' . ltrim( $file_path, '/' );

		$response = $this->http_get( $url, $this->get_auth_headers( $config ) );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return isset( $response['raw'] ) ? $response['raw'] : ( is_string( $response ) ? $response : '' );
	}

	/**
	 * Returns archive download URL.
	 *
	 * @param array  $config Repository config.
	 * @param string $ref Branch name or release tag.
	 * @return array|WP_Error Array with 'url' and 'headers'.
	 */
	public function get_archive_package( array $config, string $ref = 'main' ) {
		$workspace = $config['owner'];
		$repo_slug = $config['repo_name'];
		$url       = "https://bitbucket.org/{$workspace}/{$repo_slug}/get/" . rawurlencode( $ref ) . '.zip';

		return array(
			'url'     => $url,
			'headers' => $this->get_auth_headers( $config ),
		);
	}

	/**
	 * Filters HTTP args for archive downloads.
	 *
	 * @param array  $args Request arguments.
	 * @param string $url Target download URL.
	 * @param array  $config Repository config.
	 * @return array Filtered args.
	 */
	public function filter_http_args( array $args, string $url, array $config ) {
		if ( $this->url_targets_host( $url, 'bitbucket.org' ) && $this->url_targets_path( $url, '/' . $config['owner'] . '/' . $config['repo_name'] ) ) {
			$args = $this->merge_request_headers( $args, $this->get_auth_headers( $config ) );
		}
		return $args;
	}

	/**
	 * Verifies incoming Bitbucket webhook secret (query param or handshake header).
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @param string          $secret Webhook secret key.
	 * @return bool
	 */
	public function verify_webhook_signature( WP_REST_Request $request, string $secret ) {
		// Fail closed. The registry issues a secret for every repository, so an
		// empty one means the record is incomplete or was tampered with; accepting
		// the request would let anyone trigger a deployment.
		if ( '' === $secret ) {
			return false;
		}

		// Bitbucket Cloud signs the raw body with the webhook secret and sends
		// the digest as `X-Hub-Signature: sha256=<hex>`. Verify that first: it
		// is the mechanism Bitbucket itself uses, and it never places the secret
		// in a URL where proxies and logs can capture it.
		$signature = (string) $request->get_header( 'x-hub-signature' );
		if ( '' !== $signature ) {
			$parts = explode( '=', $signature, 2 );
			if ( 2 !== count( $parts ) || 'sha256' !== strtolower( $parts[0] ) ) {
				return false;
			}

			$expected = hash_hmac( 'sha256', (string) $request->get_body(), $secret );
			return hash_equals( $expected, $parts[1] );
		}

		// Legacy query/header forms remain for installations configured before
		// the signed header was supported. They are never accepted when a
		// signature header is present but invalid (handled above).
		$query_secret = $request->get_param( 'secret_key' );
		if ( ! empty( $query_secret ) && hash_equals( $secret, $query_secret ) ) {
			return true;
		}

		$auth_header = $request->get_header( 'x-hook-secret' );
		if ( ! empty( $auth_header ) && hash_equals( $secret, $auth_header ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Normalizes Bitbucket webhook payload.
	 *
	 * @param array $payload Raw JSON webhook payload.
	 * @return array Array with 'ref', 'branch', 'after_sha', 'pusher_name', 'commits'.
	 */
	public function parse_webhook_payload( array $payload ) {
		$changes = isset( $payload['push']['changes'][0]['new'] ) ? $payload['push']['changes'][0]['new'] : array();
		$branch  = isset( $changes['name'] ) ? $changes['name'] : '';
		$sha     = isset( $changes['target']['hash'] ) ? $changes['target']['hash'] : '';

		return array(
			'ref'         => 'refs/heads/' . $branch,
			'branch'      => $branch,
			'after_sha'   => $sha,
			'pusher_name' => isset( $payload['actor']['display_name'] ) ? $payload['actor']['display_name'] : '',
			'commits'     => isset( $payload['push']['changes'][0]['commits'] ) ? (array) $payload['push']['changes'][0]['commits'] : array(),
		);
	}

	/**
	 * Commits files via Bitbucket's multipart/form-data /src endpoint.
	 *
	 * @param array  $config Repository config.
	 * @param array  $files Array of changes: ['path' => string, 'content' => string, 'action' => 'update'|'create'|'delete'].
	 * @param string $message Commit message.
	 * @param string $branch Target branch.
	 * @return array|WP_Error Array with 'new_commit_sha' or WP_Error.
	 */
	public function push_commit( array $config, array $files, string $message, string $branch = 'main' ) {
		$workspace = $config['owner'];
		$repo_slug = $config['repo_name'];
		$url       = $this->get_api_base( $config ) . "/repositories/{$workspace}/{$repo_slug}/src";

		// Bitbucket commits via multipart/form-data POST to /src.
		$boundary = wp_generate_password( 24, false );
		$body     = '';

		// Add message.
		$body .= "--{$boundary}\r\n";
		$body .= "Content-Disposition: form-data; name=\"message\"\r\n\r\n";
		$body .= "{$message}\r\n";

		// Add branch.
		$body .= "--{$boundary}\r\n";
		$body .= "Content-Disposition: form-data; name=\"branch\"\r\n\r\n";
		$body .= "{$branch}\r\n";

		// Add files.
		$deleted_files = array();
		foreach ( $files as $file ) {
			$action = isset( $file['action'] ) ? $file['action'] : 'update';
			$path   = ltrim( $file['path'], '/' );

			if ( 'delete' === $action ) {
				$deleted_files[] = $path;
				continue;
			}

			$body .= "--{$boundary}\r\n";
			$body .= "Content-Disposition: form-data; name=\"{$path}\"; filename=\"" . basename( $path ) . "\"\r\n";
			$body .= "Content-Type: application/octet-stream\r\n\r\n";
			$body .= $file['content'] . "\r\n";
		}

		if ( ! empty( $deleted_files ) ) {
			$body .= "--{$boundary}\r\n";
			$body .= "Content-Disposition: form-data; name=\"files\"\r\n\r\n";
			$body .= implode( ',', $deleted_files ) . "\r\n";
		}

		$body .= "--{$boundary}--\r\n";

		$headers                 = $this->get_auth_headers( $config );
		$headers['Content-Type'] = 'multipart/form-data; boundary=' . $boundary;

		$response = $this->http_request( $url, $body, $headers, 'POST' );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		// Re-fetch the branch to obtain the commit the API just created. A
		// synthetic success string here used to be written to `.gitcommit` and
		// the manifest, which made the next diff believe the remote matched a
		// revision that never existed. Bitbucket's contents API can briefly
		// serve the previous tree, so require two identical reads before
		// trusting the head; a single stale read breaks the next push with a
		// divergence conflict and can reinstall a file meant to be deleted.
		$latest_commit = null;
		$prior_sha     = null;

		for ( $attempt = 1; $attempt <= self::READ_BACK_ATTEMPTS; $attempt++ ) {
			if ( $attempt > 1 ) {
				$this->pause_before_retry();
			}

			$candidate = $this->get_branch_commit( $config, $branch );
			if ( is_wp_error( $candidate ) || empty( $candidate['sha'] ) ) {
				continue;
			}

			$stable        = null !== $prior_sha && $candidate['sha'] === $prior_sha;
			$prior_sha     = $candidate['sha'];
			$latest_commit = $candidate;

			if ( $stable ) {
				break;
			}
		}

		if ( null === $latest_commit ) {
			return new WP_Error(
				'puck_bitbucket_push_unverified',
				'The push was accepted but the new branch head could not be read back, so it could not be verified.'
			);
		}

		return array(
			'success'        => true,
			'new_commit_sha' => $latest_commit['sha'],
		);
	}

	/**
	 * Pauses before another branch read-back.
	 *
	 * Isolated so tests can exercise the retry decision without a real delay.
	 *
	 * @return void
	 */
	protected function pause_before_retry() {
		sleep( 1 ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.sleep -- bounded retry for a provider read-back; no async scheduler is available in a synchronous push.
	}
}
