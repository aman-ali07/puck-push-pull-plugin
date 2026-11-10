<?php
/**
 * Scheduled maintenance events.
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
 * Wires the plugin's periodic work to WP-Cron.
 *
 * Both hooks this class owns existed only as *strings* before: `Deactivator`
 * cleared `puck_cron_check_updates` and nothing ever scheduled it, so the
 * documented automatic update check never ran and the `auto_sync_interval`
 * setting had no effect. Scheduling therefore does not live in `activate()` —
 * an install that is already active never calls it again — but is asserted on
 * every request at `init` time, which is idempotent and covers upgrades too.
 *
 * Both periodic hooks are asserted the same way, so changing the interval applies
 * to the update check and the auto-push together.
 *
 * @package Puck_Push_Pull
 */
class Puck_Cron {

	/**
	 * Hook that refreshes cached remote versions.
	 */
	const HOOK_CHECK_UPDATES = 'puck_cron_check_updates';

	/**
	 * Hook that trims the audit log.
	 */
	const HOOK_PRUNE_LOGS = 'puck_cron_prune_logs';

	/**
	 * Hook that pushes opt-in repositories automatically.
	 */
	const HOOK_AUTO_PUSH = 'puck_cron_auto_push';

	/**
	 * Schedules `auto_sync_interval` is allowed to contain.
	 *
	 * Anything else falls back to hourly rather than registering a recurrence
	 * WP-Cron cannot resolve, which would silently never run.
	 */
	const ALLOWED_INTERVALS = array( 'hourly', 'twicedaily', 'daily' );

	/**
	 * Audit log retention window, in days.
	 */
	const LOG_RETENTION_DAYS = 30;

	/**
	 * Repository registry.
	 *
	 * @var Puck_Repository_Registry
	 */
	protected $registry;

	/**
	 * Update manager.
	 *
	 * @var Puck_Update_Manager
	 */
	protected $update_manager;

	/**
	 * Push manager.
	 *
	 * @var Puck_Push_Manager
	 */
	protected $push_manager;

	/**
	 * Constructor.
	 *
	 * @param Puck_Repository_Registry $registry       Repository registry.
	 * @param Puck_Update_Manager      $update_manager Update manager.
	 * @param Puck_Push_Manager        $push_manager   Push manager.
	 */
	public function __construct( Puck_Repository_Registry $registry, Puck_Update_Manager $update_manager, Puck_Push_Manager $push_manager ) {
		$this->registry       = $registry;
		$this->update_manager = $update_manager;
		$this->push_manager   = $push_manager;
	}

	/**
	 * Registers the cron hooks and the scheduling check.
	 *
	 * @return void
	 */
	public function register_hooks() {
		add_action( self::HOOK_CHECK_UPDATES, array( $this, 'handle_check_updates' ) );
		add_action( self::HOOK_AUTO_PUSH, array( $this, 'handle_auto_push' ) );
		add_action( self::HOOK_PRUNE_LOGS, array( $this, 'handle_prune_logs' ) );
		add_action( 'init', array( $this, 'ensure_scheduled' ) );
	}

	/**
	 * Ensures the periodic events are scheduled with the configured recurrence.
	 *
	 * Idempotent, and cheap enough to run on every request: a scheduling lookup per
	 * hook and at most one reschedule. Re-runs also apply an `auto_sync_interval`
	 * change, which would otherwise be ignored until deactivation.
	 *
	 * @return void
	 */
	public function ensure_scheduled() {
		$recurrence = $this->get_interval();

		if ( '' === (string) wp_get_schedule( self::HOOK_CHECK_UPDATES ) ) {
			wp_schedule_event( time(), $recurrence, self::HOOK_CHECK_UPDATES );
		} elseif ( wp_get_schedule( self::HOOK_CHECK_UPDATES ) !== $recurrence ) {
			wp_clear_scheduled_hook( self::HOOK_CHECK_UPDATES );
			wp_schedule_event( time(), $recurrence, self::HOOK_CHECK_UPDATES );
		}

		if ( '' === (string) wp_get_schedule( self::HOOK_AUTO_PUSH ) ) {
			wp_schedule_event( time(), $recurrence, self::HOOK_AUTO_PUSH );
		} elseif ( wp_get_schedule( self::HOOK_AUTO_PUSH ) !== $recurrence ) {
			wp_clear_scheduled_hook( self::HOOK_AUTO_PUSH );
			wp_schedule_event( time(), $recurrence, self::HOOK_AUTO_PUSH );
		}

		if ( '' === (string) wp_get_schedule( self::HOOK_PRUNE_LOGS ) ) {
			wp_schedule_event( time(), 'daily', self::HOOK_PRUNE_LOGS );
		}
	}

	/**
	 * Refreshes the cached remote version of every tracked repository.
	 *
	 * Failures are intentionally not collected: `check_entity_update()` records
	 * its own result in the registry and transient cache, so one unreachable
	 * repository must not stop the rest of the run.
	 *
	 * @return void
	 */
	public function handle_check_updates() {
		foreach ( $this->registry->get_all() as $repo ) {
			if ( ! is_array( $repo ) || empty( $repo['id'] ) ) {
				continue;
			}

			$this->update_manager->check_entity_update( $repo );
		}
	}

	/**
	 * Pushes repositories that opted into automatic sync.
	 *
	 * Opt-in only; runs on the existing `auto_sync_interval`, never force-pushes,
	 * and yields to an in-flight deploy. Successful no-ops are not audited because
	 * this runs on a schedule and would otherwise spam the log. A push that
	 * returns an error is different: it is recorded on the repository status so
	 * "enabled but unable to push" is visible instead of looking like "nothing
	 * changed".
	 *
	 * @return void
	 */
	public function handle_auto_push() {
		$jobs = Puck_Deploy_Queue::jobs();

		foreach ( $this->registry->get_all() as $repo ) {
			if ( ! is_array( $repo ) || empty( $repo['id'] ) || empty( $repo['auto_push'] ) ) {
				continue;
			}

			$job = isset( $jobs[ $repo['id'] ] ) && is_array( $jobs[ $repo['id'] ] ) ? $jobs[ $repo['id'] ] : null;

			if ( null !== $job && ! empty( $job['status'] ) && in_array( (string) $job['status'], array( Puck_Deploy_Queue::STATUS_PENDING, Puck_Deploy_Queue::STATUS_RUNNING ), true ) ) {
				continue;
			}

			$diff = $this->push_manager->get_diff( $repo['id'] );

			if ( is_wp_error( $diff ) || empty( $diff['total_changes'] ) ) {
				continue;
			}

			// execute_push guards the missing directory, empty tree, oversized files
			// and divergence. Divergence and the structural guards return without
			// writing an audit row, so surface the failure on the status instead of
			// discarding it: otherwise a repository that can never push is
			// indistinguishable from one with nothing to push.
			$result = $this->push_manager->execute_push(
				$repo['id'],
				sprintf( 'Puck auto-sync: %d file change(s)', (int) $diff['total_changes'] )
			);

			if ( is_wp_error( $result ) && 'puck_no_changes' !== $result->get_error_code() ) {
				$this->registry->update_status(
					$repo['id'],
					'error',
					'Auto-push failed: ' . $result->get_error_message()
				);
			}
		}
	}

	/**
	 * Trims audit log rows older than the retention window.
	 *
	 * @return void
	 */
	public function handle_prune_logs() {
		Puck_Audit_Logger::prune( self::LOG_RETENTION_DAYS );
	}

	/**
	 * Returns the configured recurrence, falling back to hourly.
	 *
	 * @return string
	 */
	public function get_interval() {
		$settings = get_option( 'puck_settings', array() );
		$interval = is_array( $settings ) && ! empty( $settings['auto_sync_interval'] )
			? (string) $settings['auto_sync_interval']
			: 'hourly';

		return in_array( $interval, self::ALLOWED_INTERVALS, true ) ? $interval : 'hourly';
	}
}
