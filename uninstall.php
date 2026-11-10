<?php
/**
 * Fired when the plugin is uninstalled.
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

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

// Purge database options.
delete_option( 'puck_repositories' );
delete_option( 'puck_settings' );
delete_option( 'puck_db_version' );
delete_option( 'puck_deploy_jobs' );

// Unschedule every event the plugin owns. A scheduled event that outlives the
// plugin has no callback and would repeat forever in the cron option.
wp_clear_scheduled_hook( 'puck_run_deploy_job' );
wp_clear_scheduled_hook( 'puck_cron_check_updates' );
wp_clear_scheduled_hook( 'puck_cron_auto_push' );
wp_clear_scheduled_hook( 'puck_cron_prune_logs' );
// `puck_backup_dir_token` is deliberately kept: the snapshot directory it names
// is left on disk, and deleting the token would orphan those archives under a
// name nothing can reconstruct.

// Purge transients.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall-time cleanup; option_name LIKE is only expressible as direct SQL and caching is irrelevant here.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_puck_%' OR option_name LIKE '_transient_timeout_puck_%'" );

// Purge per-repository operation locks. A lock left behind by an uninstall would
// name a repository that no longer exists, and nothing would ever expire it.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall-time cleanup of rows written outside the options API.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'puck\_lock\_%'" );

// Drop custom tables.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall-time table removal; there is no core API for dropping custom tables.
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}puck_logs" );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall-time table removal; there is no core API for dropping custom tables.
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}puck_manifests" );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall-time table removal; there is no core API for dropping custom tables.
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}puck_webhook_events" );
