<?php
/**
 * Azure DevOps Repos Provider Driver
 *
 * Implements Azure DevOps Git REST API 7.0/7.1:
 * - Basic Auth with empty username and Personal Access Token (PAT)
 * - Pushes API for atomic multi-file commits
 * - Branch and commit metadata fetching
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
 * Azure DevOps Repos driver using PAT Basic authentication.
 *
 * @package Puck_Push_Pull
 */
class Puck_Provider_Azure extends Puck_Abstract_Provider {

	/**
	 * Unique provider identifier.
	 *
	 * @return string
	 */
	public function get_id() {
		return 'azure';
	}

	/**
	 * Human-readable provider name.
	 *
	 * @return string
	 */
	public function get_name() {
		return 'Azure DevOps Repos';
	}

	/**
	 * Resolves API base URL.
	 *
	 * @param array $config Repository config.
	 * @return string
	 */
	protected function get_api_base( array $config ) {
		$org     = ! empty( $config['owner'] ) ? $config['owner'] : '';
		$project = ! empty( $config['metadata']['project'] ) ? $config['metadata']['project'] : $org;
		$repo    = $config['repo_name'];

		return "https://dev.azure.com/{$org}/{$project}/_apis/git/repositories/{$repo}";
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
			// Azure PAT uses empty username with colon prefix.
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Azure DevOps Basic auth requires base64(":PAT").
			$headers['Authorization'] = 'Basic ' . base64_encode( ':' . $token );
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

	/**
	 * Fetches latest commit on branch.
	 *
	 * @param array  $config Repository config.
	 * @param string $branch Branch name.
	 * @return array|WP_Error Array with 'sha', 'message', 'author', 'timestamp' or WP_Error.
	 */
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

	/**
	 * Fetches latest tag.
	 *
	 * @param array $config Repository config.
	 * @return array|WP_Error Array with 'tag_name', 'name', 'zipball_url', 'body' or WP_Error.
	 */
	public function get_latest_release( array $config ) {
		$url      = $this->get_api_base( $config ) . '/refs?filter=tags&api-version=7.0';
		$response = $this->http_get( $url, $this->get_auth_headers( $config ) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( empty( $response['value'] ) ) {
			return new WP_Error( 'puck_azure_no_tags', 'No release tags found.' );
		}

		$names = array();
		foreach ( $response['value'] as $ref ) {
			if ( ! empty( $ref['name'] ) && is_string( $ref['name'] ) ) {
				$names[] = preg_replace( '#^refs/tags/#', '', $ref['name'] );
			}
		}

		if ( empty( $names ) ) {
			return new WP_Error( 'puck_azure_no_tags', 'No release tags found.' );
		}

		$tag_name = $this->newest_tag( $names );

		return array(
			'tag_name'     => $tag_name,
			'name'         => $tag_name,
			'zipball_url'  => $this->get_api_base( $config ) . '/items?scopePath=/&recursionLevel=full&format=zip&versionDescriptor.version=' . rawurlencode( $tag_name ) . '&api-version=7.0',
			'body'         => '',
			'published_at' => time(),
		);
	}

	/**
	 * Picks the newest tag by version, not by the API's name ordering.
	 *
	 * Azure returns refs sorted by name, where v10.0.0 sorts before v2.0.0.
	 * When none of the tags are versions there is no meaningful comparison, so
	 * the previous deterministic choice is kept.
	 *
	 * @param array<int, string> $tags Tag names without the refs/tags/ prefix.
	 * @return string
	 */
	private function newest_tag( array $tags ) {
		$versions = array();

		foreach ( $tags as $tag ) {
			$candidate = ltrim( $tag, 'v' );
			if ( preg_match( '/^\d+(?:\.\d+){0,3}(?:[-+][0-9A-Za-z.-]+)?$/', $candidate ) ) {
				$versions[] = array(
					'tag'     => $tag,
					'version' => $candidate,
				);
			}
		}

		if ( empty( $versions ) ) {
			return (string) end( $tags );
		}

		$newest = $versions[0];
		foreach ( array_slice( $versions, 1 ) as $candidate ) {
			if ( version_compare( $candidate['version'], $newest['version'], '>' ) ) {
				$newest = $candidate;
			}
		}

		return (string) $newest['tag'];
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
		$url      = $this->get_api_base( $config ) . '/items?path=' . rawurlencode( '/' . ltrim( $file_path, '/' ) ) . '&versionDescriptor.version=' . rawurlencode( $branch ) . '&$format=octetStream&api-version=7.0';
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
		$url = $this->get_api_base( $config ) . '/items?scopePath=/&recursionLevel=full&format=zip&versionDescriptor.version=' . rawurlencode( $ref ) . '&api-version=7.0';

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
		// get_api_base() already contains the organisation, project and repository,
		// so this scopes the credentials to one repository even though the archive
		// URL is project-wide. Compare whole path segments so a repository named
		// `demo` cannot inherit the token for `demo-extra`.
		$base = $this->get_api_base( $config );
		if ( 0 === strpos( $url, $base ) && $this->url_targets_path( $url, (string) wp_parse_url( $base, PHP_URL_PATH ) ) ) {
			$args = $this->merge_request_headers( $args, $this->get_auth_headers( $config ) );
		}
		return $args;
	}

	/**
	 * Verifies incoming Azure DevOps webhook (Basic auth token or shared secret).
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

		$auth_header = $request->get_header( 'authorization' );
		if ( ! empty( $auth_header ) ) {
			$token = preg_replace( '#^Basic\s+#i', '', $auth_header );
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Azure signs webhooks with Basic base64(":secret"); comparing in the same encoding.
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

	/**
	 * Normalizes Azure DevOps webhook payload.
	 *
	 * @param array $payload Raw JSON webhook payload.
	 * @return array Array with 'ref', 'branch', 'after_sha', 'pusher_name', 'commits'.
	 */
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

	/**
	 * Commits files atomically via the Azure DevOps Pushes API.
	 *
	 * @param array  $config Repository config.
	 * @param array  $files Array of changes: ['path' => string, 'content' => string, 'action' => 'update'|'create'|'delete'].
	 * @param string $message Commit message.
	 * @param string $branch Target branch.
	 * @return array|WP_Error Array with 'new_commit_sha' or WP_Error.
	 */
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

		$new_sha = isset( $response['commits'][0]['commitId'] ) ? (string) $response['commits'][0]['commitId'] : '';
		if ( '' === $new_sha ) {
			$branch_commit = $this->get_branch_commit( $config, $branch );
			if ( is_wp_error( $branch_commit ) || empty( $branch_commit['sha'] ) ) {
				return new WP_Error(
					'puck_azure_push_unverified',
					'The push response contained no commit ID and the branch head could not be read back, so the push could not be verified.'
				);
			}
			$new_sha = $branch_commit['sha'];
		}

		return array(
			'success'        => true,
			'new_commit_sha' => $new_sha,
		);
	}
}
