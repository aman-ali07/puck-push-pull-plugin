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
	 * Constructor.
	 *
	 * @param Puck_Repository_Registry $registry       Repository registry.
	 * @param Puck_Update_Manager      $update_manager Update manager.
	 */
	public function __construct( Puck_Repository_Registry $registry, Puck_Update_Manager $update_manager ) {
		$this->registry       = $registry;
		$this->update_manager = $update_manager;
	}

	/**
	 * Registers the cron hooks and the scheduling check.
	 *
	 * @return void
	 */
	public function register_hooks() {
		add_action( self::HOOK_CHECK_UPDATES, array( $this, 'handle_check_updates' ) );
		add_action( self::HOOK_PRUNE_LOGS, array( $this, 'handle_prune_logs' ) );
		add_action( 'init', array( $this, 'ensure_scheduled' ) );
	}

	/**
	 * Ensures both events are scheduled with the configured recurrence.
	 *
	 * Idempotent, and cheap enough to run on every request: two option reads and
	 * at most one reschedule. Re-runs also apply an `auto_sync_interval` change,
	 * which would otherwise be ignored until deactivation.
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
