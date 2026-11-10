<?php
/**
 * Fired during plugin deactivation
 *
 * Flushes update transients and unschedules background jobs.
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

		// Clear every scheduled event this plugin owns. A recurring event left
		// behind has no callback while the plugin is inactive and would fire as a
		// no-op forever.
		wp_clear_scheduled_hook( 'puck_cron_check_updates' );
		wp_clear_scheduled_hook( 'puck_cron_auto_push' );
		wp_clear_scheduled_hook( 'puck_cron_prune_logs' );
	}
}
