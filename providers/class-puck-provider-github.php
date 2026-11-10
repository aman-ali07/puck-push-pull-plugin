<?php
/**
 * GitHub Provider Driver
 *
 * Implements full GitHub API v3 integration:
 * - Public and Private repository archive downloads
 * - Codeload 302 redirect authorization header stripping
 * - Atomic multi-file commits via Git Data API (Blobs, Trees, Commits, Refs)
 * - HMAC-SHA256 webhook signature verification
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
 * GitHub API driver with atomic Git Data commits and HMAC webhook checks.
 *
 * @package Puck_Push_Pull
 */
class Puck_Provider_GitHub extends Puck_Abstract_Provider {

	/**
	 * Unique provider identifier.
	 *
	 * @return string
	 */
	public function get_id() {
		return 'github';
	}

	/**
	 * Human-readable provider name.
	 *
	 * @return string
	 */
	public function get_name() {
		return 'GitHub';
	}

	/**
	 * Resolves API base URL (GitHub.com or GitHub Enterprise Server).
	 *
	 * @param array $config Repository config.
	 * @return string
	 */
	protected function get_api_base( array $config ) {
		if ( ! empty( $config['metadata']['enterprise_url'] ) ) {
			return untrailingslashit( $config['metadata']['enterprise_url'] ) . '/api/v3';
		}
		return 'https://api.github.com';
	}

	/**
	 * Generates authentication headers.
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
			'Accept' => 'application/vnd.github.v3+json',
		);

		if ( ! empty( $token ) ) {
			$headers['Authorization'] = 'Bearer ' . $token;
		}

		return $headers;
	}

	/**
	 * Tests connection to GitHub repository.
	 *
	 * @param array $config Repository config.
	 * @return array Array with 'success', 'message', and optional 'repo_info'.
	 */
	public function test_connection( array $config ) {
		$base  = $this->get_api_base( $config );
		$owner = $config['owner'];
		$repo  = $config['repo_name'];
		$url   = "{$base}/repos/{$owner}/{$repo}";

		$response = $this->http_get( $url, $this->get_auth_headers( $config ) );

		if ( is_wp_error( $response ) ) {
			return array(
				'success' => false,
				'message' => $response->get_error_message(),
			);
		}

		return array(
			'success'   => true,
			'message'   => sprintf( 'Successfully connected to %s/%s.', $owner, $repo ),
			'repo_info' => array(
				'default_branch' => isset( $response['default_branch'] ) ? $response['default_branch'] : 'main',
				'private'        => ! empty( $response['private'] ),
				'description'    => isset( $response['description'] ) ? $response['description'] : '',
			),
		);
	}

	/**
	 * Fetches latest commit for a branch.
	 *
	 * @param array  $config Repository config.
	 * @param string $branch Branch name.
	 * @return array|WP_Error Array with 'sha', 'message', 'author', 'timestamp' or WP_Error.
	 */
	public function get_branch_commit( array $config, string $branch = 'main' ) {
		$base  = $this->get_api_base( $config );
		$owner = $config['owner'];
		$repo  = $config['repo_name'];
		$url   = "{$base}/repos/{$owner}/{$repo}/commits/" . rawurlencode( $branch );

		$response = $this->http_get( $url, $this->get_auth_headers( $config ) );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return array(
			'sha'       => isset( $response['sha'] ) ? $response['sha'] : '',
			'message'   => isset( $response['commit']['message'] ) ? $response['commit']['message'] : '',
			'author'    => isset( $response['commit']['author']['name'] ) ? $response['commit']['author']['name'] : '',
			'timestamp' => isset( $response['commit']['author']['date'] ) ? strtotime( $response['commit']['author']['date'] ) : time(),
		);
	}

	/**
	 * Fetches latest semantically tagged release.
	 *
	 * @param array $config Repository config.
	 * @return array|WP_Error Array with 'tag_name', 'name', 'zipball_url', 'body' or WP_Error.
	 */
	public function get_latest_release( array $config ) {
		$base  = $this->get_api_base( $config );
		$owner = $config['owner'];
		$repo  = $config['repo_name'];
		$url   = "{$base}/repos/{$owner}/{$repo}/releases/latest";

		$response = $this->http_get( $url, $this->get_auth_headers( $config ) );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return array(
			'tag_name'     => isset( $response['tag_name'] ) ? $response['tag_name'] : '',
			'name'         => isset( $response['name'] ) ? $response['name'] : '',
			'zipball_url'  => isset( $response['zipball_url'] ) ? $response['zipball_url'] : '',
			'body'         => isset( $response['body'] ) ? $response['body'] : '',
			'published_at' => isset( $response['published_at'] ) ? strtotime( $response['published_at'] ) : time(),
		);
	}

	/**
	 * Retrieves raw content of a specific remote file.
	 *
	 * @param array  $config Repository config.
	 * @param string $file_path Path relative to repo root.
	 * @param string $branch Target branch.
	 * @return string|WP_Error
	 */
	public function get_file_content( array $config, string $file_path, string $branch = 'main' ) {
		$base  = $this->get_api_base( $config );
		$owner = $config['owner'];
		$repo  = $config['repo_name'];
		$url   = "{$base}/repos/{$owner}/{$repo}/contents/" . ltrim( $file_path, '/' ) . '?ref=' . rawurlencode( $branch );

		$headers           = $this->get_auth_headers( $config );
		$headers['Accept'] = 'application/vnd.github.v3.raw';

		$response = $this->http_get( $url, $headers );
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
		$base  = $this->get_api_base( $config );
		$owner = $config['owner'];
		$repo  = $config['repo_name'];
		$url   = "{$base}/repos/{$owner}/{$repo}/zipball/" . rawurlencode( $ref );

		return array(
			'url'     => $url,
			'headers' => $this->get_auth_headers( $config ),
		);
	}

	/**
	 * Filters HTTP arguments during WordPress download_url routines.
	 * Strips authorization headers on 302 redirects to codeload.github.com / AWS S3.
	 *
	 * @param array  $args Request arguments.
	 * @param string $url Target download URL.
	 * @param array  $config Repository config.
	 * @return array Filtered args.
	 */
	public function filter_http_args( array $args, string $url, array $config ) {
		$api_prefix = $this->get_api_base( $config );

		// Inject authorization for this repository's API calls only. This hook runs
		// on every HTTP request, so matching the host alone would attach the last
		// registered repository's token to another repository on the same host.
		if ( 0 === strpos( $url, $api_prefix ) && $this->url_targets_path( $url, '/repos/' . $config['owner'] . '/' . $config['repo_name'] ) ) {
			$token = isset( $config['token'] ) ? $config['token'] : '';
			if ( empty( $token ) && ! empty( $config['encrypted_token'] ) ) {
				$token = Puck_Secret_Vault::decrypt( $config['encrypted_token'] );
			}

			if ( ! empty( $token ) ) {
				$args = $this->merge_request_headers(
					$args,
					array(
						'Authorization' => 'Bearer ' . $token,
						'Accept'        => 'application/vnd.github.v3+json',
					)
				);
			}
		}

		// CRITICAL: Strip Authorization header when redirected to codeload CDN or S3.
		if ( false !== strpos( $url, 'codeload.github.com' ) || false !== strpos( $url, 's3.amazonaws.com' ) ) {
			unset( $args['headers']['Authorization'] );
		}

		return $args;
	}

	/**
	 * Cryptographically verifies GitHub Webhook signature.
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

		$signature_header = $request->get_header( 'x-hub-signature-256' );
		if ( empty( $signature_header ) ) {
			return false;
		}

		$raw_payload = $request->get_body();
		$expected    = 'sha256=' . hash_hmac( 'sha256', $raw_payload, $secret );

		return hash_equals( $expected, $signature_header );
	}

	/**
	 * Normalizes webhook payload.
	 *
	 * @param array $payload Raw JSON webhook payload.
	 * @return array Array with 'ref', 'branch', 'after_sha', 'pusher_name', 'commits'.
	 */
	public function parse_webhook_payload( array $payload ) {
		$ref    = isset( $payload['ref'] ) ? $payload['ref'] : '';
		$branch = preg_replace( '#^refs/heads/#', '', $ref );

		return array(
			'ref'         => $ref,
			'branch'      => $branch,
			'after_sha'   => isset( $payload['after'] ) ? $payload['after'] : '',
			'pusher_name' => isset( $payload['pusher']['name'] ) ? $payload['pusher']['name'] : '',
			'commits'     => isset( $payload['commits'] ) ? (array) $payload['commits'] : array(),
		);
	}

	/**
	 * Commits and pushes one or more files via Git Data API.
	 *
	 * @param array  $config Repository config.
	 * @param array  $files Array of changes: ['path' => string, 'content' => string, 'action' => 'update'|'create'|'delete'].
	 * @param string $message Commit message.
	 * @param string $branch Target branch.
	 * @return array|WP_Error Array with 'new_commit_sha' or WP_Error.
	 */
	public function push_commit( array $config, array $files, string $message, string $branch = 'main' ) {
		$base    = $this->get_api_base( $config );
		$owner   = $config['owner'];
		$repo    = $config['repo_name'];
		$headers = $this->get_auth_headers( $config );

		// 1. Get current commit of target branch.
		$ref_url  = "{$base}/repos/{$owner}/{$repo}/git/ref/heads/" . rawurlencode( $branch );
		$ref_data = $this->http_get( $ref_url, $headers );
		if ( is_wp_error( $ref_data ) ) {
			return $ref_data;
		}

		$parent_commit_sha = isset( $ref_data['object']['sha'] ) ? $ref_data['object']['sha'] : '';
		if ( empty( $parent_commit_sha ) ) {
			return new WP_Error( 'puck_ref_error', 'Could not locate HEAD commit for target branch.' );
		}

		// 2. Get base tree SHA.
		$commit_url  = "{$base}/repos/{$owner}/{$repo}/git/commits/{$parent_commit_sha}";
		$commit_data = $this->http_get( $commit_url, $headers );
		if ( is_wp_error( $commit_data ) ) {
			return $commit_data;
		}

		$base_tree_sha = isset( $commit_data['tree']['sha'] ) ? $commit_data['tree']['sha'] : '';

		// 3. Create blobs and tree elements.
		$tree_items = array();
		foreach ( $files as $file ) {
			$action = isset( $file['action'] ) ? $file['action'] : 'update';
			$path   = ltrim( $file['path'], '/' );

			if ( 'delete' === $action ) {
				$tree_items[] = array(
					'path' => $path,
					'mode' => '100644',
					'type' => 'blob',
					'sha'  => null, // In GitHub API, null sha deletes file from tree.
				);
				continue;
			}

			// Create blob.
			$blob_url      = "{$base}/repos/{$owner}/{$repo}/git/blobs";
			$blob_response = $this->http_request(
				$blob_url,
				array(
					// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the GitHub Git Data Blobs API requires content in base64 encoding.
					'content'  => base64_encode( $file['content'] ),
					'encoding' => 'base64',
				),
				$headers,
				'POST'
			);

			if ( is_wp_error( $blob_response ) ) {
				return $blob_response;
			}

			$tree_items[] = array(
				'path' => $path,
				'mode' => '100644',
				'type' => 'blob',
				'sha'  => $blob_response['sha'],
			);
		}

		// 4. Create new tree.
		$create_tree_url      = "{$base}/repos/{$owner}/{$repo}/git/trees";
		$create_tree_response = $this->http_request(
			$create_tree_url,
			array(
				'base_tree' => $base_tree_sha,
				'tree'      => $tree_items,
			),
			$headers,
			'POST'
		);

		if ( is_wp_error( $create_tree_response ) ) {
			return $create_tree_response;
		}

		$new_tree_sha = $create_tree_response['sha'];

		// 5. Create commit.
		$create_commit_url      = "{$base}/repos/{$owner}/{$repo}/git/commits";
		$create_commit_response = $this->http_request(
			$create_commit_url,
			array(
				'message' => $message,
				'tree'    => $new_tree_sha,
				'parents' => array( $parent_commit_sha ),
			),
			$headers,
			'POST'
		);

		if ( is_wp_error( $create_commit_response ) ) {
			return $create_commit_response;
		}

		if ( empty( $create_commit_response['sha'] ) ) {
			return new WP_Error(
				'puck_github_push_unverified',
				'The commit response contained no SHA, so the push could not be verified.'
			);
		}

		$new_commit_sha = (string) $create_commit_response['sha'];

		// 6. Update reference on branch.
		$update_ref_url      = "{$base}/repos/{$owner}/{$repo}/git/refs/heads/" . rawurlencode( $branch );
		$update_ref_response = $this->http_request(
			$update_ref_url,
			array(
				'sha'   => $new_commit_sha,
				'force' => false,
			),
			$headers,
			'PATCH'
		);

		if ( is_wp_error( $update_ref_response ) ) {
			return $update_ref_response;
		}

		return array(
			'success'        => true,
			'new_commit_sha' => $new_commit_sha,
		);
	}
}
