<?php
/**
 * Gitea & Forgejo Provider Driver
 *
 * Implements Gitea API v1 integration for self-hosted instances:
 * - Token authentication
 * - Archive download
 * - Content commit API
 * - HMAC-SHA256 signature verification via X-Gitea-Signature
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
 * Gitea and Forgejo driver for self-hosted instances.
 *
 * @package Puck_Push_Pull
 */
class Puck_Provider_Gitea extends Puck_Abstract_Provider {

	/**
	 * Unique provider identifier.
	 *
	 * @return string
	 */
	public function get_id() {
		return 'gitea';
	}

	/**
	 * Human-readable provider name.
	 *
	 * @return string
	 */
	public function get_name() {
		return 'Gitea / Forgejo';
	}

	/**
	 * Resolves API base URL.
	 *
	 * @param array $config Repository config.
	 * @return string
	 */
	protected function get_api_base( array $config ) {
		if ( ! empty( $config['metadata']['enterprise_url'] ) ) {
			return untrailingslashit( $config['metadata']['enterprise_url'] ) . '/api/v1';
		}
		return 'https://gitea.com/api/v1';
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
			$headers['Authorization'] = 'token ' . $token;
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
			'message'   => sprintf( 'Connected to Gitea repo %s/%s.', $owner, $repo ),
			'repo_info' => array(
				'default_branch' => isset( $response['default_branch'] ) ? $response['default_branch'] : 'main',
				'private'        => ! empty( $response['private'] ),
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
		$base  = $this->get_api_base( $config );
		$owner = $config['owner'];
		$repo  = $config['repo_name'];
		$url   = "{$base}/repos/{$owner}/{$repo}/branches/" . rawurlencode( $branch );

		$response = $this->http_get( $url, $this->get_auth_headers( $config ) );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$commit = isset( $response['commit'] ) ? $response['commit'] : array();

		return array(
			'sha'       => isset( $commit['id'] ) ? $commit['id'] : '',
			'message'   => isset( $commit['message'] ) ? $commit['message'] : '',
			'author'    => isset( $commit['author']['name'] ) ? $commit['author']['name'] : '',
			'timestamp' => isset( $commit['timestamp'] ) ? strtotime( $commit['timestamp'] ) : time(),
		);
	}

	/**
	 * Fetches latest release.
	 *
	 * @param array $config Repository config.
	 * @return array|WP_Error Array with 'tag_name', 'name', 'zipball_url', 'body' or WP_Error.
	 */
	public function get_latest_release( array $config ) {
		$base  = $this->get_api_base( $config );
		$owner = $config['owner'];
		$repo  = $config['repo_name'];
		$url   = "{$base}/repos/{$owner}/{$repo}/releases";

		$response = $this->http_get( $url, $this->get_auth_headers( $config ) );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( empty( $response ) || ! isset( $response[0] ) ) {
			return new WP_Error( 'puck_no_releases', 'No releases found for this repository.' );
		}

		$rel = $response[0];
		return array(
			'tag_name'     => isset( $rel['tag_name'] ) ? $rel['tag_name'] : '',
			'name'         => isset( $rel['name'] ) ? $rel['name'] : '',
			'zipball_url'  => isset( $rel['zipball_url'] ) ? $rel['zipball_url'] : '',
			'body'         => isset( $rel['body'] ) ? $rel['body'] : '',
			'published_at' => isset( $rel['published_at'] ) ? strtotime( $rel['published_at'] ) : time(),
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
		$base  = $this->get_api_base( $config );
		$owner = $config['owner'];
		$repo  = $config['repo_name'];
		$url   = "{$base}/repos/{$owner}/{$repo}/raw/" . rawurlencode( $branch ) . '/' . ltrim( $file_path, '/' );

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
		$base  = $this->get_api_base( $config );
		$owner = $config['owner'];
		$repo  = $config['repo_name'];
		$url   = "{$base}/repos/{$owner}/{$repo}/archive/" . rawurlencode( $ref ) . '.zip';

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
		$base = $this->get_api_base( $config );
		if ( 0 === strpos( $url, $base ) && $this->url_targets_path( $url, '/repos/' . $config['owner'] . '/' . $config['repo_name'] ) ) {
			$args = $this->merge_request_headers( $args, $this->get_auth_headers( $config ) );
		}
		return $args;
	}

	/**
	 * Verifies incoming Gitea/Forgejo webhook HMAC signature.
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

		$signature = $request->get_header( 'x-gitea-signature' );
		if ( empty( $signature ) ) {
			$signature = $request->get_header( 'x-forgejo-signature' );
		}
		if ( empty( $signature ) ) {
			return false;
		}

		$payload  = $request->get_body();
		$expected = hash_hmac( 'sha256', $payload, $secret );

		return hash_equals( $expected, $signature );
	}

	/**
	 * Normalizes Gitea webhook payload.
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
			'pusher_name' => isset( $payload['pusher']['username'] ) ? $payload['pusher']['username'] : '',
			'commits'     => isset( $payload['commits'] ) ? (array) $payload['commits'] : array(),
		);
	}

	/**
	 * Commits files one-by-one via Gitea's Contents API.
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

		$latest_sha              = '';
		$last_delete_without_sha = false;

		// Gitea update/create files via contents API.
		foreach ( $files as $file ) {
			$action = isset( $file['action'] ) ? $file['action'] : 'update';
			$path   = ltrim( $file['path'], '/' );
			$url    = "{$base}/repos/{$owner}/{$repo}/contents/{$path}";

			// Check existing file SHA.
			$existing     = $this->http_get( $url . '?ref=' . rawurlencode( $branch ), $headers );
			$existing_sha = ( ! is_wp_error( $existing ) && isset( $existing['sha'] ) ) ? $existing['sha'] : '';

			if ( 'delete' === $action ) {
				if ( empty( $existing_sha ) ) {
					// Without the blob SHA the contents API cannot delete the
					// file. Skipping it silently reported a successful push
					// while the remote copy remained.
					return new WP_Error(
						'puck_gitea_delete_sha_missing',
						sprintf( 'Could not read the current SHA for "%s", so the delete could not be applied.', $path )
					);
				}

				$del_res = $this->http_request(
					$url,
					array(
						'branch'  => $branch,
						'message' => $message,
						'sha'     => $existing_sha,
					),
					$headers,
					'DELETE'
				);
				if ( is_wp_error( $del_res ) ) {
					return $del_res;
				}

				// A delete response may carry the new head SHA. Without one the
				// branch must be read back at the end: the last known SHA still
				// describes the state before this deletion.
				if ( isset( $del_res['commit']['sha'] ) && '' !== $del_res['commit']['sha'] ) {
					$latest_sha              = $del_res['commit']['sha'];
					$last_delete_without_sha = false;
				} else {
					$last_delete_without_sha = true;
				}
				continue;
			}

			$payload = array(
				'branch'  => $branch,
				'message' => $message,
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the Gitea Contents API requires base64-encoded file content.
				'content' => base64_encode( $file['content'] ),
			);

			if ( ! empty( $existing_sha ) ) {
				$payload['sha'] = $existing_sha;
				$res            = $this->http_request( $url, $payload, $headers, 'PUT' );
			} else {
				$res = $this->http_request( $url, $payload, $headers, 'POST' );
			}

			if ( is_wp_error( $res ) ) {
				return $res;
			}

			if ( isset( $res['commit']['sha'] ) ) {
				$latest_sha = $res['commit']['sha'];
			}
			$last_delete_without_sha = false;
		}

		if ( '' === $latest_sha || $last_delete_without_sha ) {
			$branch_commit = $this->get_branch_commit( $config, $branch );
			if ( is_wp_error( $branch_commit ) || empty( $branch_commit['sha'] ) ) {
				return new WP_Error(
					'puck_gitea_push_unverified',
					'The push response contained no commit SHA and the branch head could not be read back, so the push could not be verified.'
				);
			}
			$latest_sha = $branch_commit['sha'];
		}

		return array(
			'success'        => true,
			'new_commit_sha' => $latest_sha,
		);
	}
}
