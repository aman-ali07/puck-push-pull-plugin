<?php
/**
 * Admin REST API
 *
 * Provides internal endpoints for admin AJAX actions: connection testing,
 * differential scanning, push and pull execution, and repository management.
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
 * Exposes authenticated admin AJAX endpoints backed by the plugin's managers.
 *
 * @package Puck_Push_Pull
 */
class Puck_Rest_API {

	/**
	 * Background deploy queue.
	 *
	 * @var Puck_Deploy_Queue
	 */
	protected $deploy_queue;

	/**
	 * Repository registry.
	 *
	 * @var Puck_Repository_Registry
	 */
	protected $registry;

	/**
	 * Push manager.
	 *
	 * @var Puck_Push_Manager
	 */
	protected $push_manager;

	/**
	 * Silent upgrader.
	 *
	 * @var Puck_Silent_Upgrader
	 */
	protected $upgrader;

	/**
	 * Backup manager.
	 *
	 * @var Puck_Backup_Manager
	 */
	protected $backup_manager;

	/**
	 * Constructor.
	 *
	 * @param Puck_Repository_Registry $registry      Repository registry.
	 * @param Puck_Push_Manager        $push_manager  Push manager.
	 * @param Puck_Silent_Upgrader     $upgrader      Silent upgrader.
	 * @param Puck_Backup_Manager      $backup_manager Backup manager.
	 * @param Puck_Deploy_Queue        $deploy_queue   Background deploy queue.
	 */
	public function __construct(
		Puck_Repository_Registry $registry,
		Puck_Push_Manager $push_manager,
		Puck_Silent_Upgrader $upgrader,
		Puck_Backup_Manager $backup_manager,
		Puck_Deploy_Queue $deploy_queue
	) {
		$this->registry       = $registry;
		$this->push_manager   = $push_manager;
		$this->upgrader       = $upgrader;
		$this->backup_manager = $backup_manager;
		$this->deploy_queue   = $deploy_queue;
	}

	/**
	 * Registers admin routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		$namespace = 'puck/v1/admin';

		// Test Connection.
		register_rest_route(
			$namespace,
			'/test-connection',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'api_test_connection' ),
				'permission_callback' => array( $this, 'check_admin_permission' ),
			)
		);

		// Differential Scan.
		register_rest_route(
			$namespace,
			'/diff/(?P<repo_id>[a-zA-Z0-9_\-]+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'api_get_diff' ),
				'permission_callback' => array( $this, 'check_admin_permission' ),
			)
		);

		// Execute Outbound Push.
		register_rest_route(
			$namespace,
			'/push',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'api_execute_push' ),
				'permission_callback' => array( $this, 'check_admin_permission' ),
			)
		);

		// Execute Inbound Pull/Deploy.
		register_rest_route(
			$namespace,
			'/pull',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'api_execute_pull' ),
				'permission_callback' => array( $this, 'check_admin_permission' ),
			)
		);

		// Rollback.
		register_rest_route(
			$namespace,
			'/rollback',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'api_execute_rollback' ),
				'permission_callback' => array( $this, 'check_admin_permission' ),
			)
		);

		// Purge Cache.
		register_rest_route(
			$namespace,
			'/purge-cache',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'api_purge_cache' ),
				'permission_callback' => array( $this, 'check_admin_permission' ),
			)
		);

		// Save Repository.
		register_rest_route(
			$namespace,
			'/save-repo',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'api_save_repo' ),
				'permission_callback' => array( $this, 'check_admin_permission' ),
			)
		);

		// Queued background deployments.
		register_rest_route(
			$namespace,
			'/jobs',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'api_get_jobs' ),
				'permission_callback' => array( $this, 'check_admin_permission' ),
			)
		);

		// Delete Repository.
		register_rest_route(
			$namespace,
			'/delete-repo',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'api_delete_repo' ),
				'permission_callback' => array( $this, 'check_admin_permission' ),
			)
		);

		// Salt-rotation recovery: re-encrypt supplied tokens and re-verify them.
		register_rest_route(
			$namespace,
			'/rotate-tokens',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'api_rotate_tokens' ),
				'permission_callback' => array( $this, 'check_admin_permission' ),
			)
		);

		// Install a theme or plugin straight from a Git repository.
		register_rest_route(
			$namespace,
			'/install',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'api_install_entity' ),
				'permission_callback' => array( $this, 'check_admin_permission' ),
			)
		);

		// Write puck.json into a tracked entity and push only that file.
		register_rest_route(
			$namespace,
			'/push-config',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'api_push_config' ),
				'permission_callback' => array( $this, 'check_admin_permission' ),
			)
		);
	}

	/**
	 * Returns the background deployment queue.
	 *
	 * The queue is the only place a webhook deploy's outcome is visible: the
	 * webhook itself answers 202 before the upgrade runs, so without this the
	 * operator would have no way to see that a queued deploy failed.
	 *
	 * @return WP_REST_Response
	 */
	public function api_get_jobs() {
		$jobs = array_values( $this->deploy_queue->all() );

		usort(
			$jobs,
			static function ( $a, $b ) {
				return strcmp( (string) $b['updated_at'], (string) $a['updated_at'] );
			}
		);

		return new WP_REST_Response(
			array(
				'success' => true,
				'jobs'    => $jobs,
			),
			200
		);
	}

	/**
	 * Enforces capability check for admin API.
	 *
	 * @return bool
	 */
	public function check_admin_permission() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Installs a theme or plugin directly from a Git repository.
	 *
	 * Direct install is deliberately limited to the launch platforms: those are
	 * the providers whose repository layout and download API are known to work
	 * without extra per-install metadata. Everything else stays available
	 * through the regular "connect repository" flow.
	 *
	 * @param WP_REST_Request $request REST request with install fields.
	 * @return WP_REST_Response
	 */
	public function api_install_entity( WP_REST_Request $request ) {
		$params = $request->get_json_params();
		if ( ! is_array( $params ) ) {
			$params = array();
		}

		$type     = isset( $params['type'] ) ? sanitize_key( $params['type'] ) : '';
		$url      = isset( $params['url'] ) ? esc_url_raw( $params['url'] ) : '';
		$provider = isset( $params['provider'] ) ? sanitize_key( $params['provider'] ) : '';

		if ( ! in_array( $type, array( 'theme', 'plugin' ), true ) ) {
			return new WP_REST_Response( array( 'error' => 'Invalid entity type. Choose a theme or a plugin.' ), 400 );
		}

		if ( '' !== $provider && ! in_array( $provider, Puck_Launch_Providers::ids(), true ) ) {
			return new WP_REST_Response( array( 'error' => 'This provider is not supported for direct install.' ), 400 );
		}

		$args = array(
			'type'      => $type,
			'url'       => $url,
			'provider'  => $provider,
			'owner'     => isset( $params['owner'] ) ? sanitize_text_field( $params['owner'] ) : '',
			'repo_name' => isset( $params['repo_name'] ) ? sanitize_text_field( $params['repo_name'] ) : '',
			'branch'    => isset( $params['branch'] ) ? sanitize_text_field( $params['branch'] ) : '',
			'token'     => isset( $params['token'] ) ? trim( $params['token'] ) : '',
			'slug'      => isset( $params['slug'] ) ? sanitize_text_field( $params['slug'] ) : '',
			'name'      => isset( $params['name'] ) ? sanitize_text_field( $params['name'] ) : '',
			'channel'   => isset( $params['channel'] ) ? sanitize_text_field( $params['channel'] ) : '',
		);

		$result = $this->get_installer()->install( $args );

		if ( is_wp_error( $result ) ) {
			$body = array( 'error' => $result->get_error_message() );
			$data = $result->get_error_data();
			if ( null !== $data && '' !== $data ) {
				$body['data'] = $data;
			}

			return new WP_REST_Response( $body, $this->install_error_status( $result->get_error_code() ) );
		}

		if ( ! is_array( $result ) ) {
			return new WP_REST_Response( array( 'error' => 'The install did not complete.' ), 500 );
		}

		// The token is an input-only credential. Never let an installer's
		// return value carry it back to the browser.
		unset( $result['token'] );

		return new WP_REST_Response( array_merge( $result, array( 'success' => true ) ), 200 );
	}

	/**
	 * Writes `puck.json` into a tracked entity and pushes only that file.
	 *
	 * @param WP_REST_Request $request REST request with repo_id and message.
	 * @return WP_REST_Response
	 */
	public function api_push_config( WP_REST_Request $request ) {
		$params = $request->get_json_params();
		if ( ! is_array( $params ) ) {
			$params = array();
		}

		$repo_id = isset( $params['repo_id'] ) ? sanitize_key( $params['repo_id'] ) : '';
		$message = isset( $params['message'] ) ? sanitize_text_field( $params['message'] ) : '';
		if ( '' === $message ) {
			$message = 'Puck: update puck.json';
		}

		$repo = $this->registry->get( $repo_id );
		if ( ! $repo ) {
			return new WP_REST_Response( array( 'error' => 'Repository not found.' ), 404 );
		}

		$written = $this->get_config()->write( $repo );
		if ( is_wp_error( $written ) ) {
			return new WP_REST_Response( array( 'error' => $written->get_error_message() ), 500 );
		}

		// Restrict the push to the config file so uncommitted entity edits are
		// never swept into this administrative commit.
		$result = $this->push_manager->execute_push(
			$repo_id,
			$message,
			'',
			false,
			array( Puck_Entity_Config::FILE_NAME )
		);

		if ( is_wp_error( $result ) ) {
			$code   = $result->get_error_code();
			$status = 400;

			if ( 'puck_divergence_conflict' === $code ) {
				$status = 409;
			} elseif ( 'puck_operation_locked' === $code ) {
				$status = 429;
			}

			return new WP_REST_Response( array( 'error' => $result->get_error_message() ), $status );
		}

		return new WP_REST_Response( $result, 200 );
	}

	/**
	 * Resolves the installer from the plugin container, with a safe fallback
	 * for callers that construct the controller directly.
	 *
	 * @return Puck_Entity_Installer
	 */
	private function get_installer() {
		$container = puck_push_pull();
		if ( $container->installer instanceof Puck_Entity_Installer ) {
			return $container->installer;
		}

		return new Puck_Entity_Installer( $this->registry, new Puck_Entity_Config( $this->registry ), puck_push_pull()->scanner );
	}

	/**
	 * Resolves the per-entity config service from the plugin container.
	 *
	 * @return Puck_Entity_Config
	 */
	private function get_config() {
		$container = puck_push_pull();
		if ( $container->config instanceof Puck_Entity_Config ) {
			return $container->config;
		}

		return new Puck_Entity_Config( $this->registry );
	}

	/**
	 * Maps an installer error code to the HTTP status the client should see.
	 *
	 * Bad input, an unreachable target and an already-existing target are the
	 * request's fault (400). Everything else is an operational failure (500).
	 *
	 * @param string $code Installer error code.
	 * @return int
	 */
	private function install_error_status( $code ) {
		$validation_codes = array(
			'invalid_type',
			'provider_not_supported',
			'invalid_repo',
			'target_exists',
			'connection_failed',
			'invalid_url',
			'no_changes',
		);

		// The installer namespaces its codes (puck_install_*, puck_*), so match
		// both the public contract and the concrete identifiers it emits.
		foreach ( $validation_codes as $validation ) {
			if ( $validation === $code || 'puck_install_' . $validation === $code || 'puck_' . $validation === $code ) {
				return 400;
			}
		}

		return 500;
	}

	/**
	 * Tests connection to a Git provider.
	 *
	 * @param WP_REST_Request $request REST request with provider credentials.
	 * @return WP_REST_Response
	 */
	public function api_test_connection( WP_REST_Request $request ) {
		$params      = $request->get_json_params();
		$provider_id = isset( $params['provider'] ) ? sanitize_key( $params['provider'] ) : 'github';
		$provider    = puck_push_pull()->get_provider( $provider_id );

		if ( ! $provider ) {
			return new WP_REST_Response(
				array(
					'success' => false,
					'message' => 'Provider not recognized.',
				),
				400
			);
		}

		$config = array(
			'owner'     => isset( $params['owner'] ) ? sanitize_text_field( $params['owner'] ) : '',
			'repo_name' => isset( $params['repo_name'] ) ? sanitize_text_field( $params['repo_name'] ) : '',
			'token'     => isset( $params['token'] ) ? trim( $params['token'] ) : '',
			'metadata'  => isset( $params['metadata'] ) ? (array) $params['metadata'] : array(),
		);

		// A blank token means "test the credential already stored for this
		// repository". In that case the destination must be the stored one:
		// otherwise any administrator could point an existing token at a server
		// they control by sending a different provider or `enterprise_url`.
		if ( empty( $config['token'] ) && ! empty( $params['id'] ) ) {
			$existing = $this->registry->get( sanitize_key( $params['id'] ) );
			if ( $existing ) {
				$stored_provider = isset( $existing['provider'] ) ? sanitize_key( $existing['provider'] ) : 'github';
				if ( $stored_provider !== $provider_id ) {
					return new WP_REST_Response(
						array(
							'success' => false,
							'message' => 'The selected provider does not match the stored repository. Re-enter the token to test a different provider.',
						),
						400
					);
				}

				$incoming_url = isset( $config['metadata']['enterprise_url'] ) ? esc_url_raw( (string) $config['metadata']['enterprise_url'] ) : '';
				$stored_url   = isset( $existing['metadata']['enterprise_url'] ) ? esc_url_raw( (string) $existing['metadata']['enterprise_url'] ) : '';
				if ( untrailingslashit( $incoming_url ) !== untrailingslashit( $stored_url ) ) {
					return new WP_REST_Response(
						array(
							'success' => false,
							'message' => 'Re-enter the token to test a different API URL.',
						),
						400
					);
				}

				$config['token'] = $this->registry->get_decrypted_token( $existing );

				// Keep every destination-bearing setting exactly as stored.
				// Owner/repo may be overridden because they cannot redirect the
				// credential to another origin, but metadata can.
				$config['metadata'] = isset( $existing['metadata'] ) && is_array( $existing['metadata'] ) ? $existing['metadata'] : array();
			}
		}

		$result = $provider->test_connection( $config );
		return new WP_REST_Response( $result, 200 );
	}

	/**
	 * Returns differential scan of local files vs baseline manifest.
	 *
	 * @param WP_REST_Request $request REST request with repo_id param.
	 * @return WP_REST_Response
	 */
	public function api_get_diff( WP_REST_Request $request ) {
		$repo_id = $request->get_param( 'repo_id' );
		$delta   = $this->push_manager->get_diff( $repo_id );

		if ( is_wp_error( $delta ) ) {
			return new WP_REST_Response( array( 'error' => $delta->get_error_message() ), 400 );
		}

		return new WP_REST_Response( $delta, 200 );
	}

	/**
	 * Executes an outbound commit and push.
	 *
	 * @param WP_REST_Request $request REST request with repo_id, message, branch, force.
	 * @return WP_REST_Response
	 */
	public function api_execute_push( WP_REST_Request $request ) {
		$params  = $request->get_json_params();
		$repo_id = isset( $params['repo_id'] ) ? sanitize_key( $params['repo_id'] ) : '';
		$message = isset( $params['message'] ) ? sanitize_text_field( $params['message'] ) : '';
		$branch  = isset( $params['branch'] ) ? sanitize_text_field( $params['branch'] ) : '';
		$force   = ! empty( $params['force'] );

		if ( empty( $message ) ) {
			return new WP_REST_Response( array( 'error' => 'Commit message is required.' ), 400 );
		}

		$result = $this->push_manager->execute_push( $repo_id, $message, $branch, $force );
		if ( is_wp_error( $result ) ) {
			return new WP_REST_Response( array( 'error' => $result->get_error_message() ), 400 );
		}

		return new WP_REST_Response( $result, 200 );
	}

	/**
	 * Executes an inbound pull/deploy.
	 *
	 * @param WP_REST_Request $request REST request with repo_id.
	 * @return WP_REST_Response
	 */
	public function api_execute_pull( WP_REST_Request $request ) {
		$params  = $request->get_json_params();
		$repo_id = isset( $params['repo_id'] ) ? sanitize_key( $params['repo_id'] ) : '';
		$repo    = $this->registry->get( $repo_id );

		if ( ! $repo ) {
			return new WP_REST_Response( array( 'error' => 'Repository not found.' ), 404 );
		}

		delete_transient( 'puck_update_' . $repo_id );
		delete_site_transient( 'update_themes' );
		delete_site_transient( 'update_plugins' );

		$result = $this->upgrader->upgrade( $repo['slug'], $repo['type'] );
		if ( is_wp_error( $result ) ) {
			Puck_Audit_Logger::log(
				$repo_id,
				Puck_Audit_Logger::ACTION_PULL,
				Puck_Audit_Logger::STATUS_FAILED,
				'Pull failed: ' . $result->get_error_message()
			);

			// Contention is not a server fault: the request was fine, another run
			// holds the target. 429 tells the client to retry instead of reporting
			// a sync failure that never happened.
			if ( 'puck_operation_locked' === $result->get_error_code() ) {
				return new WP_REST_Response(
					array(
						'error'       => $result->get_error_message(),
						'retry_after' => 60,
					),
					429
				);
			}

			return new WP_REST_Response( array( 'error' => $result->get_error_message() ), 500 );
		}

		$this->registry->update_status( $repo_id, 'in_sync', 'Manually deployed from remote' );

		Puck_Audit_Logger::log(
			$repo_id,
			Puck_Audit_Logger::ACTION_PULL,
			Puck_Audit_Logger::STATUS_SUCCESS,
			sprintf( 'Successfully deployed %s from remote.', $repo['slug'] )
		);

		return new WP_REST_Response(
			array(
				'success' => true,
				'message' => 'Successfully deployed!',
			),
			200
		);
	}

	/**
	 * Restores previous snapshot backup.
	 *
	 * @param WP_REST_Request $request REST request with repo_id.
	 * @return WP_REST_Response
	 */
	public function api_execute_rollback( WP_REST_Request $request ) {
		$params  = $request->get_json_params();
		$repo_id = isset( $params['repo_id'] ) ? sanitize_key( $params['repo_id'] ) : '';
		$repo    = $this->registry->get( $repo_id );

		if ( ! $repo ) {
			return new WP_REST_Response( array( 'error' => 'Repository not found.' ), 404 );
		}

		$backup_dir = $this->backup_manager->get_backup_dir();
		$files      = glob( trailingslashit( $backup_dir ) . $repo['slug'] . '-*.zip' );

		if ( empty( $files ) ) {
			return new WP_REST_Response( array( 'error' => 'No backup snapshots available for this repository.' ), 404 );
		}

		rsort( $files );
		$latest_backup = $files[0];
		$target_dir    = $this->registry->get_entity_path( $repo );

		$res = $this->backup_manager->restore_snapshot( $latest_backup, $target_dir );
		if ( is_wp_error( $res ) ) {
			return new WP_REST_Response( array( 'error' => $res->get_error_message() ), 500 );
		}

		// The restored tree is now what is on disk. Without this the baseline keeps
		// describing the revision that was rolled back, and an install with
		// auto-push on would commit a revert of the shared branch on its next run.
		$rebaselined = $this->registry->rebaseline_after_rollback( $repo_id );

		Puck_Audit_Logger::log(
			$repo_id,
			Puck_Audit_Logger::ACTION_ROLLBACK,
			Puck_Audit_Logger::STATUS_SUCCESS,
			sprintf( 'Restored backup snapshot %s.', basename( $latest_backup ) )
		);

		return new WP_REST_Response(
			array(
				'success'  => true,
				'message'  => 'Rollback completed successfully.',
				'baseline' => $rebaselined ? 'refreshed' : 'unchanged',
			),
			200
		);
	}

	/**
	 * Purges update transients.
	 *
	 * @param WP_REST_Request $request REST request (unused; route has no params).
	 * @return WP_REST_Response
	 */
	public function api_purge_cache( WP_REST_Request $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- signature mandated by the REST callback contract; the route has no parameters.
		$all = $this->registry->get_all();
		foreach ( $all as $repo ) {
			delete_transient( 'puck_update_' . $repo['id'] );
		}
		delete_site_transient( 'update_themes' );
		delete_site_transient( 'update_plugins' );

		return new WP_REST_Response(
			array(
				'success' => true,
				'message' => 'Update transients purged.',
			),
			200
		);
	}

	/**
	 * Saves or updates repository.
	 *
	 * @param WP_REST_Request $request REST request with repository fields.
	 * @return WP_REST_Response
	 */
	public function api_save_repo( WP_REST_Request $request ) {
		$data = $request->get_json_params();
		if ( ! is_array( $data ) ) {
			$data = array();
		}

		if ( empty( $data['slug'] ) || empty( $data['owner'] ) || empty( $data['repo_name'] ) ) {
			return new WP_REST_Response( array( 'error' => 'Required fields missing.' ), 400 );
		}

		$saved = $this->registry->save( $data );

		// save() reports a duplicate target as WP_Error. It is a conflict, not a
		// success, and it is not a server fault either.
		if ( is_wp_error( $saved ) ) {
			return new WP_REST_Response( array( 'error' => $saved->get_error_message() ), 409 );
		}

		if ( ! $saved ) {
			return new WP_REST_Response( array( 'error' => 'Could not save repository.' ), 500 );
		}

		// save() derives the ID from type + slug when the caller does not send one.
		$repo_id = ! empty( $data['id'] )
			? sanitize_key( $data['id'] )
			: sanitize_key( ( ! empty( $data['type'] ) ? $data['type'] : 'theme' ) . '-' . $data['slug'] );

		// Flush transient for this repo.
		delete_transient( 'puck_update_' . $repo_id );

		return new WP_REST_Response(
			array(
				'success' => true,
				'repo'    => $this->registry->get( $repo_id ),
			),
			200
		);
	}

	/**
	 * Deletes repository.
	 *
	 * @param WP_REST_Request $request REST request with repo id.
	 * @return WP_REST_Response
	 */
	public function api_delete_repo( WP_REST_Request $request ) {
		$params  = $request->get_json_params();
		$repo_id = isset( $params['id'] ) ? sanitize_key( $params['id'] ) : '';

		$deleted = $this->registry->delete( $repo_id );
		return new WP_REST_Response( array( 'success' => $deleted ), 200 );
	}

	/**
	 * Re-encrypts supplied tokens and re-verifies each repository, in one pass.
	 *
	 * Rotating the WordPress salts makes every stored token undecryptable — the
	 * ciphertext survives, the key no longer matches it — so recovery needs the
	 * plaintext from the operator. This endpoint accepts one token per repository
	 * ID so a multi-repository install recovers in a single submission instead of
	 * one form per record, then immediately tests each connection: a token that
	 * decrypts but is rejected by the provider is a dead credential, and the
	 * operator should learn that here rather than from a failed push later.
	 *
	 * The plaintext is never echoed back. A token that fails verification is
	 * still stored, because it decrypted: discarding it would send the operator
	 * back to the same "no token" state with no record of what was tried.
	 *
	 * @param WP_REST_Request $request REST request with a tokens map (id => token).
	 * @return WP_REST_Response
	 */
	public function api_rotate_tokens( WP_REST_Request $request ) {
		$params = $request->get_json_params();
		$tokens = isset( $params['tokens'] ) && is_array( $params['tokens'] ) ? $params['tokens'] : array();

		if ( empty( $tokens ) ) {
			return new WP_REST_Response(
				array(
					'success' => false,
					'message' => 'No tokens were submitted.',
				),
				400
			);
		}

		$results = array();

		foreach ( $tokens as $raw_id => $raw_token ) {
			$repo_id = sanitize_key( $raw_id );
			$repo    = $this->registry->get( $repo_id );

			if ( ! $repo ) {
				$results[] = array(
					'id'      => $repo_id,
					'saved'   => false,
					'success' => false,
					'message' => 'Repository not found.',
				);
				continue;
			}

			$token = is_string( $raw_token ) ? trim( $raw_token ) : '';

			if ( '' === $token ) {
				$results[] = array(
					'id'      => $repo_id,
					'slug'    => isset( $repo['slug'] ) ? $repo['slug'] : '',
					'saved'   => false,
					'success' => false,
					'message' => 'No token supplied for this repository.',
				);
				continue;
			}

			$repo['token'] = $token;
			$saved         = $this->registry->save( $repo );

			if ( is_wp_error( $saved ) ) {
				$results[] = array(
					'id'      => $repo_id,
					'slug'    => isset( $repo['slug'] ) ? $repo['slug'] : '',
					'saved'   => false,
					'success' => false,
					'message' => $saved->get_error_message(),
				);
				continue;
			}

			if ( ! $saved ) {
				$results[] = array(
					'id'      => $repo_id,
					'slug'    => isset( $repo['slug'] ) ? $repo['slug'] : '',
					'saved'   => false,
					'success' => false,
					'message' => 'Could not save the token.',
				);
				continue;
			}

			$verification = $this->reverify_repository( $repo, $token );

			$results[] = array(
				'id'      => $repo_id,
				'slug'    => isset( $repo['slug'] ) ? $repo['slug'] : '',
				'saved'   => true,
				'success' => $verification['success'],
				'message' => $verification['message'],
			);

			Puck_Audit_Logger::log(
				$repo_id,
				Puck_Audit_Logger::ACTION_TEST,
				$verification['success'] ? Puck_Audit_Logger::STATUS_SUCCESS : Puck_Audit_Logger::STATUS_FAILED,
				'token re-encrypted after a salt rotation; ' . $verification['message']
			);
		}

		return new WP_REST_Response(
			array(
				'success' => true,
				'results' => $results,
			),
			200
		);
	}

	/**
	 * Tests a stored repository's connection with a freshly supplied token.
	 *
	 * @param array  $repo  Repository record.
	 * @param string $token Plaintext token, not yet read back from the registry.
	 * @return array{success: bool, message: string}
	 */
	private function reverify_repository( array $repo, $token ) {
		$provider = puck_push_pull()->get_provider( isset( $repo['provider'] ) ? $repo['provider'] : 'github' );

		if ( ! $provider ) {
			return array(
				'success' => false,
				'message' => 'Provider not recognized.',
			);
		}

		$result = $provider->test_connection(
			array(
				'owner'     => isset( $repo['owner'] ) ? $repo['owner'] : '',
				'repo_name' => isset( $repo['repo_name'] ) ? $repo['repo_name'] : '',
				'token'     => $token,
				'metadata'  => isset( $repo['metadata'] ) && is_array( $repo['metadata'] ) ? $repo['metadata'] : array(),
			)
		);

		return array(
			'success' => ! empty( $result['success'] ),
			'message' => isset( $result['message'] ) ? (string) $result['message'] : '',
		);
	}
}
