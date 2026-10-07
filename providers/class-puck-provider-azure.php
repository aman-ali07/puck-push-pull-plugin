<?php
/**
 * Azure DevOps Repos Provider Driver
 *
 * Implements Azure DevOps Git REST API 7.0/7.1:
 * - Basic Auth with empty username and Personal Access Token (PAT)
 * - Pushes API for atomic multi-file commits
 * - Branch and commit metadata fetching
 *
 * @package Puck_Push_Pull
 */

defined( 'ABSPATH' ) || exit;

class Puck_Provider_Azure extends Puck_Abstract_Provider {

	public function get_id() {
		return 'azure';
	}

	public function get_name() {
		return 'Azure DevOps Repos';
	}

	protected function get_api_base( array $config ) {
		$org     = ! empty( $config['owner'] ) ? $config['owner'] : '';
		$project = ! empty( $config['metadata']['project'] ) ? $config['metadata']['project'] : $org;
		$repo    = $config['repo_name'];

		return "https://dev.azure.com/{$org}/{$project}/_apis/git/repositories/{$repo}";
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
			// Azure PAT uses empty username with colon prefix.
			$headers['Authorization'] = 'Basic ' . base64_encode( ':' . $token );
		}

		return $headers;
	}

	public function test_connection( array $config ) {
		$url      = $this->get_api_base( $config ) . '?api-version=7.0';
		$response = $this->http_get( $url, $this->get_auth_headers( $config ) );

		if ( is_wp_error( $response ) ) {
			return array(
				'success' => false,
				'message' => $response->get_error_message(),
			);
		}

		return array(
			'success'   => true,
			'message'   => sprintf( 'Connected to Azure Repo %s.', $response['name'] ),
			'repo_info' => array(
				'default_branch' => isset( $response['defaultBranch'] ) ? preg_replace( '#^refs/heads/#', '', $response['defaultBranch'] ) : 'main',
				'private'        => true,
			),
		);
	}

	public function get_branch_commit( array $config, string $branch = 'main' ) {
		$url      = $this->get_api_base( $config ) . '/refs?filter=heads/' . rawurlencode( $branch ) . '&api-version=7.0';
		$response = $this->http_get( $url, $this->get_auth_headers( $config ) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( empty( $response['value'][0] ) ) {
			return new WP_Error( 'puck_azure_no_branch', 'Branch not found on Azure DevOps.' );
		}

		$ref_obj = $response['value'][0];
		$sha     = isset( $ref_obj['objectId'] ) ? $ref_obj['objectId'] : '';

		return array(
			'sha'       => $sha,
			'message'   => 'Azure DevOps commit on ' . $branch,
			'author'    => 'Azure DevOps',
			'timestamp' => time(),
		);
	}

	public function get_latest_release( array $config ) {
		$url      = $this->get_api_base( $config ) . '/refs?filter=tags&api-version=7.0';
		$response = $this->http_get( $url, $this->get_auth_headers( $config ) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( empty( $response['value'] ) ) {
			return new WP_Error( 'puck_azure_no_tags', 'No release tags found.' );
		}

		$tag = end( $response['value'] );
		$tag_name = preg_replace( '#^refs/tags/#', '', $tag['name'] );

		return array(
			'tag_name'     => $tag_name,
			'name'         => $tag_name,
			'zipball_url'  => $this->get_api_base( $config ) . '/items?scopePath=/&recursionLevel=full&format=zip&versionDescriptor.version=' . rawurlencode( $tag_name ) . '&api-version=7.0',
			'body'         => '',
			'published_at' => time(),
		);
	}

	public function get_file_content( array $config, string $file_path, string $branch = 'main' ) {
		$url      = $this->get_api_base( $config ) . '/items?path=' . rawurlencode( '/' . ltrim( $file_path, '/' ) ) . '&versionDescriptor.version=' . rawurlencode( $branch ) . '&$format=octetStream&api-version=7.0';
		$response = $this->http_get( $url, $this->get_auth_headers( $config ) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return isset( $response['raw'] ) ? $response['raw'] : ( is_string( $response ) ? $response : '' );
	}

	public function get_archive_package( array $config, string $ref = 'main' ) {
		$url = $this->get_api_base( $config ) . '/items?scopePath=/&recursionLevel=full&format=zip&versionDescriptor.version=' . rawurlencode( $ref ) . '&api-version=7.0';

		return array(
			'url'     => $url,
			'headers' => $this->get_auth_headers( $config ),
		);
	}

	public function filter_http_args( array $args, string $url, array $config ) {
		if ( false !== strpos( $url, 'dev.azure.com' ) ) {
			$headers         = $this->get_auth_headers( $config );
			$args['headers'] = array_merge( $args['headers'], $headers );
		}
		return $args;
	}

	public function verify_webhook_signature( WP_REST_Request $request, string $secret ) {
		$auth_header = $request->get_header( 'authorization' );
		if ( ! empty( $auth_header ) ) {
			$token = preg_replace( '#^Basic\s+#i', '', $auth_header );
			if ( hash_equals( base64_encode( ':' . $secret ), $token ) ) {
				return true;
			}
		}

		$sig = $request->get_header( 'x-azure-signature' );
		if ( ! empty( $sig ) && hash_equals( $secret, $sig ) ) {
			return true;
		}

		return false;
	}

	public function parse_webhook_payload( array $payload ) {
		$ref    = isset( $payload['resource']['refUpdates'][0]['name'] ) ? $payload['resource']['refUpdates'][0]['name'] : '';
		$branch = preg_replace( '#^refs/heads/#', '', $ref );
		$sha    = isset( $payload['resource']['refUpdates'][0]['newObjectId'] ) ? $payload['resource']['refUpdates'][0]['newObjectId'] : '';

		return array(
			'ref'         => $ref,
			'branch'      => $branch,
			'after_sha'   => $sha,
			'pusher_name' => isset( $payload['resource']['pushedBy']['displayName'] ) ? $payload['resource']['pushedBy']['displayName'] : '',
			'commits'     => isset( $payload['resource']['commits'] ) ? (array) $payload['resource']['commits'] : array(),
		);
	}

	public function push_commit( array $config, array $files, string $message, string $branch = 'main' ) {
		$url     = $this->get_api_base( $config ) . '/pushes?api-version=7.0';
		$headers = $this->get_auth_headers( $config );

		$current_branch = $this->get_branch_commit( $config, $branch );
		$parent_sha     = ( ! is_wp_error( $current_branch ) && ! empty( $current_branch['sha'] ) ) ? $current_branch['sha'] : '0000000000000000000000000000000000000000';

		$changes = array();
		foreach ( $files as $file ) {
			$action = isset( $file['action'] ) ? $file['action'] : 'update';
			$path   = '/' . ltrim( $file['path'], '/' );

			if ( 'delete' === $action ) {
				$changes[] = array(
					'changeType' => 'delete',
					'item'       => array( 'path' => $path ),
				);
				continue;
			}

			$changes[] = array(
				'changeType' => 'edit',
				'item'       => array( 'path' => $path ),
				'newContent' => array(
					'content'     => $file['content'],
					'contentType' => 'rawtext',
				),
			);
		}

		$payload = array(
			'refUpdates' => array(
				array(
					'name'        => 'refs/heads/' . $branch,
					'oldObjectId' => $parent_sha,
				),
			),
			'commits'    => array(
				array(
					'comment' => $message,
					'changes' => $changes,
				),
			),
		);

		$response = $this->http_request( $url, $payload, $headers, 'POST' );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$new_sha = isset( $response['commits'][0]['commitId'] ) ? $response['commits'][0]['commitId'] : 'azure-push-ok';

		return array(
			'success'        => true,
			'new_commit_sha' => $new_sha,
		);
	}
}
