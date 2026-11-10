<?php
/**
 * GitLab Provider Driver
 *
 * Implements GitLab API v4 integration:
 * - GitLab.com and Self-Hosted CE/EE
 * - URL encoded project paths / IDs
 * - Atomic multi-action commits via POST /repository/commits
 * - Secret token webhook validation via X-Gitlab-Token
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
 * GitLab.com and self-hosted CE/EE driver.
 *
 * @package Puck_Push_Pull
 */
class Puck_Provider_GitLab extends Puck_Abstract_Provider {

	/**
	 * Unique provider identifier.
	 *
	 * @return string
	 */
	public function get_id() {
		return 'gitlab';
	}

	/**
	 * Human-readable provider name.
	 *
	 * @return string
	 */
	public function get_name() {
		return 'GitLab';
	}

	/**
	 * Resolves API base URL.
	 *
	 * @param array $config Repository config.
	 * @return string
	 */
	protected function get_api_base( array $config ) {
		if ( ! empty( $config['metadata']['enterprise_url'] ) ) {
			return untrailingslashit( $config['metadata']['enterprise_url'] ) . '/api/v4';
		}
		return 'https://gitlab.com/api/v4';
	}

	/**
	 * Formats project identifier (URL encoded path or numeric ID).
	 *
	 * @param array $config Repository config.
	 * @return string
	 */
	protected function get_project_id( array $config ) {
		if ( ! empty( $config['metadata']['project_id'] ) ) {
			return rawurlencode( (string) $config['metadata']['project_id'] );
		}
		return rawurlencode( $config['owner'] . '/' . $config['repo_name'] );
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
			$headers['PRIVATE-TOKEN'] = $token;
		}

		return $headers;
	}

	/**
	 * Tests connection to project.
	 *
	 * @param array $config Repository config.
	 * @return array Array with 'success', 'message', and optional 'repo_info'.
	 */
	public function test_connection( array $config ) {
		$base       = $this->get_api_base( $config );
		$project_id = $this->get_project_id( $config );
		$url        = "{$base}/projects/{$project_id}";

		$response = $this->http_get( $url, $this->get_auth_headers( $config ) );
		if ( is_wp_error( $response ) ) {
			return array(
				'success' => false,
				'message' => $response->get_error_message(),
			);
		}

		return array(
			'success'   => true,
			'message'   => sprintf( 'Successfully connected to GitLab project %s.', $response['name'] ),
			'repo_info' => array(
				'default_branch' => isset( $response['default_branch'] ) ? $response['default_branch'] : 'main',
				'private'        => 'private' === ( isset( $response['visibility'] ) ? $response['visibility'] : '' ),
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
		$base       = $this->get_api_base( $config );
		$project_id = $this->get_project_id( $config );
		$url        = "{$base}/projects/{$project_id}/repository/branches/" . rawurlencode( $branch );

		$response = $this->http_get( $url, $this->get_auth_headers( $config ) );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$commit = isset( $response['commit'] ) ? $response['commit'] : array();

		return array(
			'sha'       => isset( $commit['id'] ) ? $commit['id'] : '',
			'message'   => isset( $commit['message'] ) ? $commit['message'] : '',
			'author'    => isset( $commit['author_name'] ) ? $commit['author_name'] : '',
			'timestamp' => isset( $commit['committed_date'] ) ? strtotime( $commit['committed_date'] ) : time(),
		);
	}

	/**
	 * Fetches latest release.
	 *
	 * @param array $config Repository config.
	 * @return array|WP_Error Array with 'tag_name', 'name', 'zipball_url', 'body' or WP_Error.
	 */
	public function get_latest_release( array $config ) {
		$base       = $this->get_api_base( $config );
		$project_id = $this->get_project_id( $config );
		$url        = "{$base}/projects/{$project_id}/releases";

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
			'zipball_url'  => isset( $rel['assets']['sources'][0]['url'] ) ? $rel['assets']['sources'][0]['url'] : '',
			'body'         => isset( $rel['description'] ) ? $rel['description'] : '',
			'published_at' => isset( $rel['released_at'] ) ? strtotime( $rel['released_at'] ) : time(),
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
		$base       = $this->get_api_base( $config );
		$project_id = $this->get_project_id( $config );
		$file_enc   = rawurlencode( ltrim( $file_path, '/' ) );
		$url        = "{$base}/projects/{$project_id}/repository/files/{$file_enc}/raw?ref=" . rawurlencode( $branch );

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
		$base       = $this->get_api_base( $config );
		$project_id = $this->get_project_id( $config );
		$url        = "{$base}/projects/{$project_id}/repository/archive.zip?sha=" . rawurlencode( $ref );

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
		$api_prefix = $this->get_api_base( $config );

		if ( 0 === strpos( $url, $api_prefix ) && $this->url_targets_path( $url, '/projects/' . $this->get_project_id( $config ) ) ) {
			$token = isset( $config['token'] ) ? $config['token'] : '';
			if ( empty( $token ) && ! empty( $config['encrypted_token'] ) ) {
				$token = Puck_Secret_Vault::decrypt( $config['encrypted_token'] );
			}

			if ( ! empty( $token ) ) {
				$args = $this->merge_request_headers( $args, array( 'PRIVATE-TOKEN' => $token ) );
			}
		}

		return $args;
	}

	/**
	 * Verifies incoming GitLab webhook secret.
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

		$token_header = $request->get_header( 'x-gitlab-token' );
		if ( empty( $token_header ) ) {
			return false;
		}

		return hash_equals( $secret, $token_header );
	}

	/**
	 * Normalizes GitLab webhook payload.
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
			'pusher_name' => isset( $payload['user_name'] ) ? $payload['user_name'] : '',
			'commits'     => isset( $payload['commits'] ) ? (array) $payload['commits'] : array(),
		);
	}

	/**
	 * Commits files using GitLab's native multi-action Commits API.
	 *
	 * @param array  $config Repository config.
	 * @param array  $files Array of changes: ['path' => string, 'content' => string, 'action' => 'update'|'create'|'delete'].
	 * @param string $message Commit message.
	 * @param string $branch Target branch.
	 * @return array|WP_Error Array with 'new_commit_sha' or WP_Error.
	 */
	public function push_commit( array $config, array $files, string $message, string $branch = 'main' ) {
		$base       = $this->get_api_base( $config );
		$project_id = $this->get_project_id( $config );
		$url        = "{$base}/projects/{$project_id}/repository/commits";

		$actions = array();
		foreach ( $files as $file ) {
			$action = isset( $file['action'] ) ? $file['action'] : 'update';
			$path   = ltrim( $file['path'], '/' );

			$item = array(
				'action'    => $action,
				'file_path' => $path,
			);

			if ( 'delete' !== $action ) {
				$item['content'] = $file['content'];
			}

			$actions[] = $item;
		}

		$payload = array(
			'branch'         => $branch,
			'commit_message' => $message,
			'actions'        => $actions,
		);

		$response = $this->http_request( $url, $payload, $this->get_auth_headers( $config ), 'POST' );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( empty( $response['id'] ) ) {
			return new WP_Error(
				'puck_gitlab_push_unverified',
				'The commit response contained no commit ID, so the push could not be verified.'
			);
		}

		return array(
			'success'        => true,
			'new_commit_sha' => (string) $response['id'],
		);
	}
}
