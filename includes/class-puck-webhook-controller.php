<?php
/**
 * Webhook Controller
 *
 * Exposes the REST API endpoint /wp-json/puck/v1/webhook/{repo_id},
 * verifies cryptographic provider signatures, purges caches, and
 * triggers auto-deployments.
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
	 * Background deploy queue.
	 *
	 * @var Puck_Deploy_Queue
	 */
	protected $deploy_queue;

	/**
	 * Constructor.
	 *
	 * @param Puck_Repository_Registry $registry     Repository registry.
	 * @param Puck_Deploy_Queue        $deploy_queue Background deploy queue.
	 */
	public function __construct( Puck_Repository_Registry $registry, Puck_Deploy_Queue $deploy_queue ) {
		$this->registry     = $registry;
		$this->deploy_queue = $deploy_queue;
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
		// driver keyed to a shared secret fails closed when none is configured,
		// while a self-verifying driver (AWS SNS signatures) always validates.
		// Gating the call itself on "a secret exists" failed open for every such
		// driver.
		//
		// AWS authenticates the SNS topic, not a shared HMAC: its expected value
		// is the topic ARN the operator configured. Using the generated webhook
		// secret here made every SNS delivery fail closed, which is why AWS
		// auto-deploy never worked.
		if ( 'aws' === $repo['provider'] ) {
			$secret = isset( $repo['metadata']['sns_topic_arn'] ) ? (string) $repo['metadata']['sns_topic_arn'] : '';
		} else {
			$secret = $this->registry->get_decrypted_webhook_secret( $repo );
		}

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

		$payload = $request->get_json_params();
		if ( ! is_array( $payload ) ) {
			$payload = array();
		}

		// SNS posts `text/plain`, so WordPress's JSON parameter parser leaves the
		// payload empty even though the body is valid JSON. Decode the raw body
		// as a fallback; the signature check above already read the same bytes.
		if ( empty( $payload ) ) {
			$decoded = json_decode( (string) $request->get_body(), true );
			if ( is_array( $decoded ) ) {
				$payload = $decoded;
			}
		}

		// SNS sends a SubscriptionConfirmation before it will deliver any
		// notification. It is verified like every other SNS message, then the
		// operator's confirmation URL is called so the subscription completes.
		if ( 'aws' === $repo['provider'] && isset( $payload['Type'] ) && 'SubscriptionConfirmation' === $payload['Type'] ) {
			if ( ! method_exists( $provider, 'confirm_subscription' ) ) {
				return new WP_REST_Response( array( 'error' => 'This provider cannot confirm SNS subscriptions.' ), 501 );
			}

			$confirmed = $provider->confirm_subscription( $payload );
			if ( is_wp_error( $confirmed ) ) {
				return new WP_REST_Response( array( 'error' => $confirmed->get_error_message() ), 502 );
			}

			return new WP_REST_Response(
				array(
					'success' => true,
					'repo_id' => $repo_id,
					'status'  => 'subscription_confirmed',
				),
				200
			);
		}

		// 2. Idempotency. Providers retry deliveries, and an SNS notification can
		// arrive more than once; without this a retry would deploy again. The body
		// hash is the replay key because a retry resends a byte-identical payload.
		$payload_hash = hash( 'sha256', (string) $request->get_body() );

		$recorded = Puck_Webhook_Event_Store::record( $repo_id, $payload_hash, $this->extract_event_id( $request ) );

		if ( is_wp_error( $recorded ) ) {
			// A failed idempotency write must not look like a replay: 200 tells
			// the provider the delivery is handled and stops all retries.
			Puck_Audit_Logger::log(
				$repo_id,
				Puck_Audit_Logger::ACTION_WEBHOOK,
				Puck_Audit_Logger::STATUS_FAILED,
				'Webhook could not be recorded: ' . $recorded->get_error_message()
			);

			return new WP_REST_Response(
				array(
					'error' => 'The webhook delivery could not be recorded.',
					'code'  => $recorded->get_error_code(),
				),
				500
			);
		}

		if ( ! $recorded ) {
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

		// 5. Queue auto-deployment if enabled.
		//
		// The provider is answered as soon as the delivery is authenticated and
		// recorded. The upgrade itself — backup, extraction, health check, a
		// possible rollback — can outlast a webhook timeout, and a provider that
		// times out retries a delivery that was in fact succeeding, which is a
		// duplicate deploy rather than a rescue. Queueing moves that decision to
		// this plugin's own scheduler.
		$queued = null;
		if ( ! empty( $repo['auto_deploy'] ) ) {
			$queued = $this->deploy_queue->enqueue( $repo_id, $parsed['after_sha'], 'webhook' );

			// 200 + queued:false: nothing was queued and there is nothing for the
			// provider to retry.
			if ( is_wp_error( $queued ) && 'puck_deploy_already_current' === $queued->get_error_code() ) {
				Puck_Audit_Logger::log(
					$repo_id,
					Puck_Audit_Logger::ACTION_WEBHOOK,
					Puck_Audit_Logger::STATUS_SKIPPED,
					'Auto-deployment skipped: the reported revision is already installed.',
					$parsed['after_sha']
				);

				return new WP_REST_Response(
					array(
						'success'    => true,
						'repo_id'    => $repo_id,
						'queued'     => false,
						'reason'     => 'already_current',
						'commit_sha' => $parsed['after_sha'],
					),
					200
				);
			}

			if ( is_wp_error( $queued ) ) {
				Puck_Audit_Logger::log(
					$repo_id,
					Puck_Audit_Logger::ACTION_WEBHOOK,
					Puck_Audit_Logger::STATUS_FAILED,
					'Auto-deployment could not be queued: ' . $queued->get_error_message(),
					$parsed['after_sha']
				);
			} else {
				// During a running deploy the job keeps its in-flight target and
				// records the newer head in next_sha; report the head the queue
				// will deploy next, not the revision already being installed.
				$queued_sha = ! empty( $queued['next_sha'] ) ? $queued['next_sha'] : $queued['target_sha'];
				Puck_Audit_Logger::log(
					$repo_id,
					Puck_Audit_Logger::ACTION_WEBHOOK,
					Puck_Audit_Logger::STATUS_SUCCESS,
					sprintf( 'Webhook queued auto-deployment of %s to %s.', $repo['slug'], $queued_sha ),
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

		// 202: the delivery is accepted and will be deployed; the result is not
		// known yet by design. Providers treat 2xx as delivered and stop retrying,
		// which is correct here because the job is durable once queued.
		if ( null !== $queued && ! is_wp_error( $queued ) ) {
			return new WP_REST_Response(
				array(
					'success'    => true,
					'repo_id'    => $repo_id,
					'queued'     => true,
					'job_status' => $queued['status'],
					'target_sha' => $queued['target_sha'],
					'commit_sha' => $parsed['after_sha'],
				),
				202
			);
		}

		return new WP_REST_Response(
			array(
				'success'    => true,
				'repo_id'    => $repo_id,
				'queued'     => false,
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
