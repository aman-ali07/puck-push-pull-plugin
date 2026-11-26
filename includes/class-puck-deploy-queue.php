<?php
/**
 * Background deploy queue for webhook-triggered deployments.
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
 * Queues a webhook-triggered deployment instead of deploying inside the request.
 *
 * A webhook deploy used to run inline: the provider waited for the whole upgrade
 * (backup, extraction, health check, possible rollback), and a provider with a
 * short timeout would retry a delivery that was in fact still succeeding. Worse,
 * two deliveries arriving together meant the second was answered `429` and the
 * provider had to decide when to come back — a scheduling decision that belongs
 * to this plugin, not to GitHub.
 *
 * The queue keeps one job per repository. That is deliberate: the operation lock
 * already serializes per repository, and a repository only ever needs to reach
 * the *newest* head. A second delivery for an already-pending job therefore
 * updates the target revision and reuses the scheduled run instead of adding
 * work, so a burst of five pushes deploys once, at the final commit.
 *
 * @package Puck_Push_Pull
 */
class Puck_Deploy_Queue {

	/**
	 * Option holding the job records, keyed by repository ID.
	 */
	const OPTION_JOBS = 'puck_deploy_jobs';

	/**
	 * Hook that performs a queued deployment.
	 */
	const HOOK_RUN = 'puck_run_deploy_job';

	/** Job has been accepted but not started. */
	const STATUS_PENDING = 'pending';

	/** A worker is running the upgrade. */
	const STATUS_RUNNING = 'running';

	/** The upgrade finished and the site is on the target revision. */
	const STATUS_COMPLETED = 'completed';

	/** The upgrade failed; `error` explains why. */
	const STATUS_FAILED = 'failed';

	/** The target revision was already installed, so nothing was deployed. */
	const STATUS_SKIPPED = 'skipped';

	/**
	 * How long a contended job may keep retrying before it is failed, in seconds.
	 *
	 * Contention is not a failure — another deploy or a push holds the lock — so
	 * it must not consume the job's one chance. The budget is wall-clock, not a
	 * fixed attempt count: a slow network push holds the per-repository lock for
	 * as long as it takes, and an attempt cap turns that into "gave up waiting"
	 * while the operation it was waiting for is still succeeding. The cap is
	 * nonetheless bounded, so a lock that is never released cannot retry forever.
	 */
	const RETRY_BUDGET = 1800;

	/**
	 * Delay before retrying a contended job, in seconds.
	 */
	const RETRY_DELAY = 60;

	/**
	 * Job records kept before the oldest are dropped.
	 *
	 * Status is inspected by an operator after the fact; the audit log is the
	 * durable record, so this only needs to be long enough to be useful.
	 */
	const MAX_JOBS = 50;

	/**
	 * Repository registry.
	 *
	 * @var Puck_Repository_Registry
	 */
	private $registry;

	/**
	 * Deployment executor.
	 *
	 * @var Puck_Silent_Upgrader
	 */
	private $upgrader;

	/**
	 * Constructor.
	 *
	 * @param Puck_Repository_Registry $registry Repository registry.
	 * @param Puck_Silent_Upgrader     $upgrader Deployment executor.
	 */
	public function __construct( Puck_Repository_Registry $registry, Puck_Silent_Upgrader $upgrader ) {
		$this->registry = $registry;
		$this->upgrader = $upgrader;
	}

	/**
	 * Registers the worker hook.
	 *
	 * @return void
	 */
	public function register_hooks() {
		add_action( self::HOOK_RUN, array( $this, 'handle_run' ) );
	}

	/**
	 * Accepts a deployment for background execution.
	 *
	 * @param string $repo_id Repository ID.
	 * @param string $sha     Target revision the provider reported.
	 * @param string $source  Where the request came from ('webhook').
	 * @return array|WP_Error Job record; `puck_repo_not_found` when the repository
	 *                        is unknown, `puck_deploy_already_current` when the
	 *                        revision is already installed.
	 */
	public function enqueue( $repo_id, $sha, $source = 'webhook' ) {
		$repo_id = sanitize_key( $repo_id );
		$repo    = $this->registry->get( $repo_id );

		if ( ! $repo ) {
			return new WP_Error( 'puck_repo_not_found', __( 'Repository not found.', 'puck-push-pull' ) );
		}

		$sha = sanitize_text_field( (string) $sha );

		if ( ! $this->needs_deploy( $repo, $sha ) ) {
			return new WP_Error( 'puck_deploy_already_current', __( 'The repository is already on this revision.', 'puck-push-pull' ) );
		}

		$jobs = $this->all();
		$now  = current_time( 'mysql', true );

		if ( isset( $jobs[ $repo_id ] ) ) {
			if ( self::STATUS_PENDING === $jobs[ $repo_id ]['status'] ) {
				// Coalesce: keep the single scheduled run, move it to the newer head.
				$jobs[ $repo_id ]['target_sha'] = $sha;
				$jobs[ $repo_id ]['next_sha']   = '';
				$jobs[ $repo_id ]['updated_at'] = $now;
				$this->save( $jobs );
				// Re-assert the event: a job can be pending with its one-off event
				// already consumed (or lost), and schedule() is idempotent.
				$this->schedule( $repo_id, 0 );

				return $jobs[ $repo_id ];
			}

			if ( self::STATUS_RUNNING === $jobs[ $repo_id ]['status'] ) {
				// The worker already captured its target. Replacing the job here
				// would make it report the old SHA as completed while the newer
				// head stayed outstanding with no event left to deploy it.
				$running_sha = isset( $jobs[ $repo_id ]['target_sha'] ) ? (string) $jobs[ $repo_id ]['target_sha'] : '';
				if ( $sha !== $running_sha ) {
					$jobs[ $repo_id ]['next_sha']   = $sha;
					$jobs[ $repo_id ]['updated_at'] = $now;
					$this->save( $jobs );
				}

				return $jobs[ $repo_id ];
			}
		}

		$jobs[ $repo_id ] = array(
			'repo_id'    => $repo_id,
			'slug'       => isset( $repo['slug'] ) ? $repo['slug'] : $repo_id,
			'target_sha' => $sha,
			'next_sha'   => '',
			'source'     => sanitize_key( $source ),
			'status'     => self::STATUS_PENDING,
			'attempts'   => 0,
			'error'      => '',
			'queued_at'  => $now,
			'updated_at' => $now,
			'started_at' => '',
			'ended_at'   => '',
		);

		$this->save( $jobs );
		$this->schedule( $repo_id, 0 );

		return $jobs[ $repo_id ];
	}

	/**
	 * Runs a queued deployment.
	 *
	 * @param string $repo_id Repository ID.
	 * @return void
	 */
	public function handle_run( $repo_id ) {
		$repo_id = sanitize_key( $repo_id );
		$jobs    = $this->all();

		if ( ! isset( $jobs[ $repo_id ] ) || self::STATUS_PENDING !== $jobs[ $repo_id ]['status'] ) {
			return;
		}

		$repo = $this->registry->get( $repo_id );
		if ( ! $repo || empty( $repo['type'] ) ) {
			$jobs[ $repo_id ]['status']     = self::STATUS_FAILED;
			$jobs[ $repo_id ]['error']      = 'The repository no longer exists.';
			$jobs[ $repo_id ]['ended_at']   = current_time( 'mysql', true );
			$jobs[ $repo_id ]['updated_at'] = $jobs[ $repo_id ]['ended_at'];
			$this->save( $jobs );
			return;
		}

		if ( ! $this->needs_deploy( $repo, $jobs[ $repo_id ]['target_sha'] ) ) {
			$jobs[ $repo_id ]['status']     = self::STATUS_SKIPPED;
			$jobs[ $repo_id ]['error']      = __( 'The target revision is already installed.', 'puck-push-pull' );
			$jobs[ $repo_id ]['ended_at']   = current_time( 'mysql', true );
			$jobs[ $repo_id ]['updated_at'] = $jobs[ $repo_id ]['ended_at'];
			$this->save( $jobs );
			return;
		}

		$jobs[ $repo_id ]['status']     = self::STATUS_RUNNING;
		$jobs[ $repo_id ]['started_at'] = current_time( 'mysql', true );
		$jobs[ $repo_id ]['updated_at'] = $jobs[ $repo_id ]['started_at'];
		$this->save( $jobs );

		$running_sha = (string) $jobs[ $repo_id ]['target_sha'];

		$result = $this->upgrader->upgrade(
			$repo['slug'],
			$repo['type'],
			isset( $jobs[ $repo_id ]['target_sha'] ) ? (string) $jobs[ $repo_id ]['target_sha'] : ''
		);

		// Re-read: the upgrade may have written other repository records.
		$jobs = $this->all();

		if ( is_wp_error( $result ) && 'puck_operation_locked' === $result->get_error_code() ) {
			$jobs[ $repo_id ]['attempts'] = (int) $jobs[ $repo_id ]['attempts'] + 1;

			if ( ! $this->within_retry_budget( $jobs[ $repo_id ] ) ) {
				$jobs[ $repo_id ]['status'] = self::STATUS_FAILED;
				$jobs[ $repo_id ]['error']  = __( 'Gave up waiting for another operation on this repository to finish.', 'puck-push-pull' );
			} else {
				// Still pending, not failed: the deploy was never attempted.
				$jobs[ $repo_id ]['status'] = self::STATUS_PENDING;
				$this->save( $jobs );
				$this->schedule( $repo_id, self::RETRY_DELAY );
				return;
			}

			$jobs[ $repo_id ]['ended_at']   = current_time( 'mysql', true );
			$jobs[ $repo_id ]['updated_at'] = $jobs[ $repo_id ]['ended_at'];
			$this->save( $jobs );
			return;
		}

		$jobs[ $repo_id ]['ended_at']   = current_time( 'mysql', true );
		$jobs[ $repo_id ]['updated_at'] = $jobs[ $repo_id ]['ended_at'];

		if ( is_wp_error( $result ) ) {
			$jobs[ $repo_id ]['status'] = self::STATUS_FAILED;
			$jobs[ $repo_id ]['error']  = $result->get_error_message();
		} else {
			$jobs[ $repo_id ]['status'] = self::STATUS_COMPLETED;
			$jobs[ $repo_id ]['error']  = '';
		}

		// A delivery that arrived while this deploy was running named a newer
		// head. Turn it into the next run instead of letting this result close
		// the job and leave that revision undeployed.
		$follow_up = isset( $jobs[ $repo_id ]['next_sha'] ) ? (string) $jobs[ $repo_id ]['next_sha'] : '';
		if ( '' !== $follow_up && $follow_up !== $running_sha ) {
			$jobs[ $repo_id ]['status']     = self::STATUS_PENDING;
			$jobs[ $repo_id ]['target_sha'] = $follow_up;
			$jobs[ $repo_id ]['next_sha']   = '';
			$jobs[ $repo_id ]['attempts']   = 0;
			$jobs[ $repo_id ]['error']      = '';
			$jobs[ $repo_id ]['started_at'] = '';
			$this->save( $jobs );
			$this->schedule( $repo_id, 0 );

			return;
		}

		$this->save( $jobs );
	}

	/**
	 * Whether a revision still needs deploying.
	 *
	 * A delivery for the revision already on disk is this install's own push
	 * echoing back through the provider. Deploying it again buys nothing and
	 * rewrites the entity directory.
	 *
	 * @param array  $repo Repository record.
	 * @param string $sha  Revision the delivery targets.
	 * @return bool True when the target differs from what is installed.
	 */
	protected function needs_deploy( array $repo, $sha ) {
		$sha     = (string) $sha;
		$current = ! empty( $repo['last_deployed_sha'] ) ? (string) $repo['last_deployed_sha'] : ( ! empty( $repo['last_commit_sha'] ) ? (string) $repo['last_commit_sha'] : '' );

		// A delivery with no revision, or a record that has never recorded one, is
		// deployed: the suppression can only be proven against a known revision.
		return '' === $sha || '' === $current || $sha !== $current;
	}

	/**
	 * Whether a contended job still has time left to retry.
	 *
	 * @param array $job Job record.
	 * @return bool True while the job is inside its retry budget.
	 */
	protected function within_retry_budget( array $job ) {
		$queued = isset( $job['queued_at'] ) ? strtotime( (string) $job['queued_at'] . ' UTC' ) : false;
		// `current_time( 'mysql', true )` is the same clock the job was stamped with;
		// reading it back keeps the two sides of the comparison in one time zone.
		$now = strtotime( current_time( 'mysql', true ) . ' UTC' );

		if ( false === $queued || false === $now ) {
			// A record without a readable timestamp cannot be reasoned about. Give it
			// one more run instead of failing a deploy that was never attempted.
			return 1 === (int) $job['attempts'];
		}

		return ( $now - $queued ) < self::RETRY_BUDGET;
	}

	/**
	 * Returns a single job record.
	 *
	 * @param string $repo_id Repository ID.
	 * @return array|null
	 */
	public function get( $repo_id ) {
		$jobs = $this->all();

		return isset( $jobs[ sanitize_key( $repo_id ) ] ) ? $jobs[ sanitize_key( $repo_id ) ] : null;
	}

	/**
	 * Returns every job record, newest first.
	 *
	 * @return array<int, array>
	 */
	public function all() {
		return self::jobs();
	}

	/**
	 * Reads the job records without needing a constructed queue.
	 *
	 * The records are a single option, so an inspection surface (REST route,
	 * `wp puck jobs`) should not have to build a registry and an upgrader just to
	 * print them.
	 *
	 * @return array<int, array>
	 */
	public static function jobs() {
		$jobs = get_option( self::OPTION_JOBS, array() );

		return is_array( $jobs ) ? $jobs : array();
	}

	/**
	 * Schedules the worker for a repository.
	 *
	 * A scheduled event is reused rather than duplicated when one already exists,
	 * so coalescing does not leave a second run behind for the same job.
	 *
	 * @param string $repo_id Repository ID.
	 * @param int    $delay   Seconds to wait before running.
	 * @return void
	 */
	protected function schedule( $repo_id, $delay ) {
		$args = array( $repo_id );

		if ( false !== wp_next_scheduled( self::HOOK_RUN, $args ) ) {
			return;
		}

		wp_schedule_single_event( time() + max( 0, (int) $delay ), self::HOOK_RUN, $args );
	}

	/**
	 * Persists job records, dropping the oldest beyond the retention cap.
	 *
	 * @param array $jobs Job records keyed by repository ID.
	 * @return void
	 */
	protected function save( array $jobs ) {
		if ( count( $jobs ) > self::MAX_JOBS ) {
			uasort(
				$jobs,
				static function ( $a, $b ) {
					return strcmp( (string) $a['updated_at'], (string) $b['updated_at'] );
				}
			);

			$jobs = array_slice( $jobs, count( $jobs ) - self::MAX_JOBS, null, true );
		}

		update_option( self::OPTION_JOBS, $jobs, false );
	}
}
