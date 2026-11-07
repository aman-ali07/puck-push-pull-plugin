<?php
/**
 * Fired during plugin deactivation
 *
 * Flushes update transients and unschedules background jobs.
 *
 * @package Puck_Push_Pull
 */

defined( 'ABSPATH' ) || exit;

/**
 * Fired during plugin deactivation; clears scheduled tasks and caches.
 *
 * @package Puck_Push_Pull
 */
class Puck_Deactivator {

	/**
	 * Deactivation cleanup logic.
	 *
	 * @return void
	 */
	public static function deactivate() {
		// Flush update transients so core update states return to default.
		delete_site_transient( 'update_themes' );
		delete_site_transient( 'update_plugins' );

		// Clear any scheduled sync events.
		wp_clear_scheduled_hook( 'puck_cron_check_updates' );
		wp_clear_scheduled_hook( 'puck_cron_prune_logs' );
	}
}
