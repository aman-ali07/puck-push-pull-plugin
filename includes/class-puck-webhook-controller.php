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

		// 1. Cryptographic signature check. The provider owns this decision: a
		// driver keyed to a shared secret accepts when none is configured, while a
		// self-verifying driver (AWS SNS signatures) always validates. Gating the
		// call itself on "a secret exists" failed open for every such driver.
		$secret = ! empty( $repo['webhook_secret'] ) ? $repo['webhook_secret'] : '';
		if ( ! $provider->verify_webhook_signature( $request, $secret ) ) {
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

		// 2. Idempotency. Providers retry deliveries, and an SNS notification can
		// arrive more than once; without this a retry would deploy again. The body
		// hash is the replay key because a retry resends a byte-identical payload.
		$payload_hash = hash( 'sha256', (string) $request->get_body() );

		if ( ! Puck_Webhook_Event_Store::record( $repo_id, $payload_hash, $this->extract_event_id( $request ) ) ) {
			Puck_Audit_Logger::log(
				$repo_id,
				Puck_Audit_Logger::ACTION_WEBHOOK,
				Puck_Audit_Logger::STATUS_SKIPPED,
				'Webhook ignored: duplicate delivery, already processed.'
			);

			return new WP_REST_Response(
				array(
					'success'  => true,
					'repo_id'  => $repo_id,
					'status'   => 'duplicate',
					'deployed' => false,
				),
				200
			);
		}

		// Opportunistic retention: no scheduler exists for this table, and a
		// bounded delete on a new delivery keeps it from growing without one.
		Puck_Webhook_Event_Store::prune();

		// 3. Parse payload and check branch.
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

		// 4. Purge update caches.
		delete_transient( 'puck_update_' . $repo_id );
		delete_site_transient( 'update_themes' );
		delete_site_transient( 'update_plugins' );

		// Record what the webhook actually told us: the remote branch head moved.
		// This is not a deploy, and it is not something this install pushed, so it
		// must not touch the pushed or deployed state.
		if ( ! empty( $parsed['after_sha'] ) ) {
			$this->registry->record_revisions( $repo_id, array( 'remote_head' => $parsed['after_sha'] ) );
			$this->registry->update_status( $repo_id, 'update_available', 'Remote push detected' );
		}

		// 5. Trigger auto-deployment if enabled.
		$deployed = false;
		$busy     = false;
		if ( ! empty( $repo['auto_deploy'] ) ) {
			$upgrade_result = $this->upgrader->upgrade( $repo['slug'], $repo['type'] );
			if ( ! is_wp_error( $upgrade_result ) ) {
				$deployed = true;
				// Only the deploy state changes here; `upgrade()` records it, and the
				// pushed state is untouched because this install did not push.
				$this->registry->update_status( $repo_id, 'in_sync', 'Auto-deployed via Webhook' );

				Puck_Audit_Logger::log(
					$repo_id,
					Puck_Audit_Logger::ACTION_WEBHOOK,
					Puck_Audit_Logger::STATUS_SUCCESS,
					sprintf( 'Webhook triggered auto-deployment to %s for commit %s.', $repo['slug'], $parsed['after_sha'] ),
					$parsed['after_sha']
				);
			} else {
				$busy = 'puck_operation_locked' === $upgrade_result->get_error_code();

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

		// Report contention as contention. A provider that receives 200 will not
		// retry, so answering 200 for a deploy that never ran would silently drop
		// the delivery; 429 tells it to come back after the other run finishes.
		if ( $busy ) {
			return new WP_REST_Response(
				array(
					'success'     => false,
					'repo_id'     => $repo_id,
					'error'       => 'Another sync operation is already running for this repository.',
					'retry_after' => 60,
				),
				429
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

	/**
	 * Extracts the provider's own delivery ID, when it sends one.
	 *
	 * This is recorded for operator visibility only — the idempotency guarantee
	 * rests on the payload hash, so an unknown or absent header degrades the
	 * record rather than the guarantee. That is why the header list can live here
	 * instead of becoming an eight-implementation change to the provider SPI.
	 *
	 * @param WP_REST_Request $request Incoming webhook request.
	 * @return string Delivery ID, or '' when the provider sends none.
	 */
	private function extract_event_id( WP_REST_Request $request ) {
		$headers = array(
			'x-github-delivery',    // GitHub.
			'x-gitlab-event-uuid',  // GitLab.
			'x-gitea-delivery',     // Gitea.
			'x-forgejo-delivery',   // Forgejo / Codeberg.
			'x-request-uuid',       // Bitbucket.
			'x-ms-correlation-id',  // Azure DevOps.
			'x-amz-sns-message-id', // AWS SNS.
		);

		foreach ( $headers as $header ) {
			$value = $request->get_header( $header );

			if ( ! empty( $value ) ) {
				return sanitize_text_field( (string) $value );
			}
		}

		return '';
	}
}
