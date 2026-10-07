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
 * @package Puck_Push_Pull
 */

defined( 'ABSPATH' ) || exit;

class Puck_Provider_Gitea extends Puck_Abstract_Provider {

	public function get_id() {
		return 'gitea';
	}

	public function get_name() {
		return 'Gitea / Forgejo';
	}

	protected function get_api_base( array $config ) {
		if ( ! empty( $config['metadata']['enterprise_url'] ) ) {
			return untrailingslashit( $config['metadata']['enterprise_url'] ) . '/api/v1';
		}
		return 'https://gitea.com/api/v1';
	}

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

	public function filter_http_args( array $args, string $url, array $config ) {
		$base = $this->get_api_base( $config );
		if ( 0 === strpos( $url, $base ) ) {
			$headers         = $this->get_auth_headers( $config );
			$args['headers'] = array_merge( $args['headers'], $headers );
		}
		return $args;
	}

	public function verify_webhook_signature( WP_REST_Request $request, string $secret ) {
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

	public function push_commit( array $config, array $files, string $message, string $branch = 'main' ) {
		$base    = $this->get_api_base( $config );
		$owner   = $config['owner'];
		$repo    = $config['repo_name'];
		$headers = $this->get_auth_headers( $config );

		$latest_sha = '';

		// Gitea update/create files via contents API.
		foreach ( $files as $file ) {
			$action = isset( $file['action'] ) ? $file['action'] : 'update';
			$path   = ltrim( $file['path'], '/' );
			$url    = "{$base}/repos/{$owner}/{$repo}/contents/{$path}";

			// Check existing file SHA.
			$existing     = $this->http_get( $url . '?ref=' . rawurlencode( $branch ), $headers );
			$existing_sha = ( ! is_wp_error( $existing ) && isset( $existing['sha'] ) ) ? $existing['sha'] : '';

			if ( 'delete' === $action ) {
				if ( ! empty( $existing_sha ) ) {
					$del_res = $this->http_request( $url, array(
						'branch'  => $branch,
						'message' => $message,
						'sha'     => $existing_sha,
					), $headers, 'DELETE' );
					if ( is_wp_error( $del_res ) ) {
						return $del_res;
					}
				}
				continue;
			}

			$payload = array(
				'branch'  => $branch,
				'message' => $message,
				'content' => base64_encode( $file['content'] ),
			);

			if ( ! empty( $existing_sha ) ) {
				$payload['sha'] = $existing_sha;
				$res = $this->http_request( $url, $payload, $headers, 'PUT' );
			} else {
				$res = $this->http_request( $url, $payload, $headers, 'POST' );
			}

			if ( is_wp_error( $res ) ) {
				return $res;
			}

			if ( isset( $res['commit']['sha'] ) ) {
				$latest_sha = $res['commit']['sha'];
			}
		}

		return array(
			'success'        => true,
			'new_commit_sha' => ! empty( $latest_sha ) ? $latest_sha : 'gitea-push-ok',
		);
	}
}
