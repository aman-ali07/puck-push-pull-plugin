<?php
/**
 * Webhook Controller
 *
 * Exposes the REST API endpoint /wp-json/puck/v1/webhook/{repo_id},
 * verifies cryptographic provider signatures, purges caches, and
 * triggers auto-deployments.
 *
 * @package Puck_Push_Pull
 */

defined( 'ABSPATH' ) || exit;

/**
 * Webhook intake: verifies provider signatures and dispatches auto-deploys.
 *
 * @package Puck_Push_Pull
 */
class Puck_Webhook_Controller {

	/**
	 * Repository registry.
	 *
	 * @var Puck_Repository_Registry
	 */
	protected $registry;

	/**
	 * Silent upgrader.
	 *
	 * @var Puck_Silent_Upgrader
	 */
	protected $upgrader;

	/**
	 * Constructor.
	 *
	 * @param Puck_Repository_Registry $registry Repository registry.
	 * @param Puck_Silent_Upgrader     $upgrader Silent upgrader.
	 */
	public function __construct( Puck_Repository_Registry $registry, Puck_Silent_Upgrader $upgrader ) {
		$this->registry = $registry;
		$this->upgrader = $upgrader;
	}

	/**
	 * Registers REST routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			'puck/v1',
			'/webhook/(?P<repo_id>[a-zA-Z0-9_\-]+)',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_incoming_webhook' ),
				'permission_callback' => '__return_true', // Cryptographic verification handled inside callback.
			)
		);
	}

	/**
	 * Webhook dispatch callback.
	 *
	 * @param WP_REST_Request $request Incoming webhook request.
	 * @return WP_REST_Response
	 */
	public function handle_incoming_webhook( WP_REST_Request $request ) {
		$repo_id = $request->get_param( 'repo_id' );
		$repo    = $this->registry->get( $repo_id );

		if ( ! $repo ) {
			return new WP_REST_Response(
				array( 'error' => 'Repository not found.' ),
				404
			);
		}

		$provider = puck_push_pull()->get_provider( $repo['provider'] );
		if ( ! $provider ) {
			return new WP_REST_Response(
				array( 'error' => 'Provider not recognized.' ),
				500
			);
		}

		// 1. Cryptographic signature check.
		$secret = ! empty( $repo['webhook_secret'] ) ? $repo['webhook_secret'] : '';
		if ( ! empty( $secret ) && ! $provider->verify_webhook_signature( $request, $secret ) ) {
			Puck_Audit_Logger::log(
				$repo_id,
				Puck_Audit_Logger::ACTION_WEBHOOK,
				Puck_Audit_Logger::STATUS_FAILED,
				'Webhook rejected: Cryptographic signature mismatch or invalid secret.'
			);

			return new WP_REST_Response(
				array( 'error' => 'Invalid webhook signature.' ),
				403
			);
		}

		// 2. Parse payload and check branch.
		$payload = $request->get_json_params();
		if ( ! is_array( $payload ) ) {
			$payload = array();
		}

		$parsed        = $provider->parse_webhook_payload( $payload );
		$target_branch = ! empty( $repo['branch'] ) ? $repo['branch'] : 'main';

		if ( ! empty( $parsed['branch'] ) && $parsed['branch'] !== $target_branch ) {
			return new WP_REST_Response(
				array(
					'status'  => 'ignored',
					'message' => sprintf( 'Push to %s ignored. Monitored branch is %s.', $parsed['branch'], $target_branch ),
				),
				200
			);
		}

		// 3. Purge update caches.
		delete_transient( 'puck_update_' . $repo_id );
		delete_site_transient( 'update_themes' );
		delete_site_transient( 'update_plugins' );

		// Update repo record with new commit SHA.
		if ( ! empty( $parsed['after_sha'] ) ) {
			$this->registry->update_status( $repo_id, 'update_available', $parsed['after_sha'], 'Remote push detected' );
		}

		// 4. Trigger auto-deployment if enabled.
		$deployed = false;
		if ( ! empty( $repo['auto_deploy'] ) ) {
			$upgrade_result = $this->upgrader->upgrade( $repo['slug'], $repo['type'] );
			if ( ! is_wp_error( $upgrade_result ) ) {
				$deployed = true;
				$this->registry->update_status( $repo_id, 'in_sync', $parsed['after_sha'], 'Auto-deployed via Webhook' );

				Puck_Audit_Logger::log(
					$repo_id,
					Puck_Audit_Logger::ACTION_WEBHOOK,
					Puck_Audit_Logger::STATUS_SUCCESS,
					sprintf( 'Webhook triggered auto-deployment to %s for commit %s.', $repo['slug'], $parsed['after_sha'] ),
					$parsed['after_sha']
				);
			} else {
				Puck_Audit_Logger::log(
					$repo_id,
					Puck_Audit_Logger::ACTION_WEBHOOK,
					Puck_Audit_Logger::STATUS_FAILED,
					'Auto-deployment failed: ' . $upgrade_result->get_error_message(),
					$parsed['after_sha']
				);
			}
		} else {
			Puck_Audit_Logger::log(
				$repo_id,
				Puck_Audit_Logger::ACTION_WEBHOOK,
				Puck_Audit_Logger::STATUS_SUCCESS,
				sprintf( 'Webhook received: Update registered for %s (Auto-deploy disabled).', $repo['slug'] ),
				$parsed['after_sha']
			);
		}

		return new WP_REST_Response(
			array(
				'success'    => true,
				'repo_id'    => $repo_id,
				'deployed'   => $deployed,
				'commit_sha' => $parsed['after_sha'],
			),
			200
		);
	}
}
