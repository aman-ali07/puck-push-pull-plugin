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
 * @package Puck_Push_Pull
 */

defined( 'ABSPATH' ) || exit;

class Puck_Provider_Bitbucket extends Puck_Abstract_Provider {

	public function get_id() {
		return 'bitbucket';
	}

	public function get_name() {
		return 'Bitbucket';
	}

	protected function get_api_base( array $config ) {
		return 'https://api.bitbucket.org/2.0';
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
			// In Bitbucket, App Passwords are used as Basic Auth (username:app_password).
			$username = ! empty( $config['owner'] ) ? $config['owner'] : '';
			if ( false !== strpos( $token, ':' ) ) {
				$headers['Authorization'] = 'Basic ' . base64_encode( $token );
			} else {
				$headers['Authorization'] = 'Basic ' . base64_encode( $username . ':' . $token );
			}
		}

		return $headers;
	}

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

	public function get_archive_package( array $config, string $ref = 'main' ) {
		$workspace = $config['owner'];
		$repo_slug = $config['repo_name'];
		$url       = "https://bitbucket.org/{$workspace}/{$repo_slug}/get/" . rawurlencode( $ref ) . '.zip';

		return array(
			'url'     => $url,
			'headers' => $this->get_auth_headers( $config ),
		);
	}

	public function filter_http_args( array $args, string $url, array $config ) {
		if ( false !== strpos( $url, 'bitbucket.org' ) ) {
			$headers           = $this->get_auth_headers( $config );
			$args['headers']   = array_merge( $args['headers'], $headers );
		}
		return $args;
	}

	public function verify_webhook_signature( WP_REST_Request $request, string $secret ) {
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

		$headers                   = $this->get_auth_headers( $config );
		$headers['Content-Type']   = 'multipart/form-data; boundary=' . $boundary;

		$response = $this->http_request( $url, $body, $headers, 'POST' );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		// Re-fetch branch commit to get newly created commit hash.
		$latest_commit = $this->get_branch_commit( $config, $branch );
		$new_sha       = ( ! is_wp_error( $latest_commit ) && ! empty( $latest_commit['sha'] ) ) ? $latest_commit['sha'] : 'bitbucket-commit-ok';

		return array(
			'success'        => true,
			'new_commit_sha' => $new_sha,
		);
	}
}
