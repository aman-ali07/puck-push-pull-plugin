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
 * @package Puck_Push_Pull
 */

defined( 'ABSPATH' ) || exit;

class Puck_Provider_GitLab extends Puck_Abstract_Provider {

	public function get_id() {
		return 'gitlab';
	}

	public function get_name() {
		return 'GitLab';
	}

	/**
	 * Resolves API base URL.
	 */
	protected function get_api_base( array $config ) {
		if ( ! empty( $config['metadata']['enterprise_url'] ) ) {
			return untrailingslashit( $config['metadata']['enterprise_url'] ) . '/api/v4';
		}
		return 'https://gitlab.com/api/v4';
	}

	/**
	 * Formats project identifier (URL encoded path or numeric ID).
	 */
	protected function get_project_id( array $config ) {
		if ( ! empty( $config['metadata']['project_id'] ) ) {
			return rawurlencode( (string) $config['metadata']['project_id'] );
		}
		return rawurlencode( $config['owner'] . '/' . $config['repo_name'] );
	}

	/**
	 * Generates auth headers.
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
	 */
	public function filter_http_args( array $args, string $url, array $config ) {
		$api_prefix = $this->get_api_base( $config );

		if ( 0 === strpos( $url, $api_prefix ) ) {
			$token = isset( $config['token'] ) ? $config['token'] : '';
			if ( empty( $token ) && ! empty( $config['encrypted_token'] ) ) {
				$token = Puck_Secret_Vault::decrypt( $config['encrypted_token'] );
			}

			if ( ! empty( $token ) ) {
				$args['headers']['PRIVATE-TOKEN'] = $token;
			}
		}

		return $args;
	}

	/**
	 * Verifies incoming GitLab webhook secret.
	 */
	public function verify_webhook_signature( WP_REST_Request $request, string $secret ) {
		$token_header = $request->get_header( 'x-gitlab-token' );
		if ( empty( $token_header ) ) {
			return false;
		}

		return hash_equals( $secret, $token_header );
	}

	/**
	 * Normalizes GitLab webhook payload.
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

		return array(
			'success'        => true,
			'new_commit_sha' => isset( $response['id'] ) ? $response['id'] : '',
		);
	}
}
