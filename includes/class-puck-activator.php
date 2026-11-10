<?php
/**
 * Fired during plugin activation
 *
 * Runs database migrations via dbDelta for custom tables puck_logs and puck_manifests,
 * seeds defaults, and registers capability checks.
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
 * Runs activation and schema-upgrade routines.
 *
 * @package Puck_Push_Pull
 */
class Puck_Activator {

	/**
	 * Runs activation logic.
	 *
	 * @return void
	 */
	public static function activate() {
		// Network activation runs this hook once for the whole network, but the
		// plugin's tables and settings are per site (`$wpdb->prefix`, per-site
		// options). Provision every site instead of leaving the network's other
		// sites without a schema.
		if ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'get_sites' ) ) {
			$site_ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);

			foreach ( $site_ids as $site_id ) {
				if ( ! function_exists( 'switch_to_blog' ) ) {
					break;
				}

				switch_to_blog( (int) $site_id );
				self::activate_site();
				restore_current_blog();
			}

			return;
		}

		self::activate_site();
	}

	/**
	 * Provisions one site's schema, defaults, and version marker.
	 *
	 * @return void
	 */
	private static function activate_site() {
		self::install_schema();
		self::seed_settings();
		update_option( 'puck_db_version', PUCK_DB_VERSION );
	}

	/**
	 * Creates the default settings row when it is missing.
	 *
	 * @return void
	 */
	private static function seed_settings() {
		if ( false !== get_option( 'puck_settings' ) ) {
			return;
		}

		add_option(
			'puck_settings',
			array(
				'backup_retention_count' => 3,
				'disable_ssl_verify'     => false,
				'auto_sync_interval'     => 'hourly',
			)
		);
	}

	/**
	 * Provisions a site created after network activation.
	 *
	 * @param WP_Site $site New site object.
	 * @return void
	 */
	public static function initialize_site( $site ) {
		if ( ! is_object( $site ) || empty( $site->blog_id ) || ! function_exists( 'switch_to_blog' ) ) {
			return;
		}

		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		if ( function_exists( 'is_plugin_active_for_network' ) && ! is_plugin_active_for_network( plugin_basename( PUCK_PLUGIN_FILE ) ) ) {
			return;
		}

		switch_to_blog( (int) $site->blog_id );
		self::activate_site();
		restore_current_blog();
	}

	/**
	 * Applies schema changes to existing installations.
	 *
	 * The dbDelta helper is idempotent: it adds columns present in the CREATE TABLE
	 * definition but missing from the live table, so it doubles as the
	 * migration runner until a dedicated migration system exists.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		// A site created after activation has no settings row even though the
		// network's schema was provisioned. Seeding here covers that site on its
		// first request without re-running dbDelta on every page load.
		self::seed_settings();

		if ( PUCK_DB_VERSION === get_option( 'puck_db_version' ) ) {
			return;
		}

		self::install_schema();
		update_option( 'puck_db_version', PUCK_DB_VERSION );
	}

	/**
	 * Creates or updates the plugin's three tables.
	 *
	 * @return void
	 */
	protected static function install_schema() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();

		// 1. Audit Logs Table.
		$table_logs = $wpdb->prefix . 'puck_logs';
		$sql_logs   = "CREATE TABLE {$table_logs} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			repo_id varchar(64) NOT NULL,
			action varchar(32) NOT NULL,
			status varchar(16) NOT NULL,
			message text NOT NULL,
			commit_sha varchar(64) DEFAULT '',
			payload longtext DEFAULT NULL,
			correlation_id varchar(36) DEFAULT NULL,
			actor bigint(20) unsigned DEFAULT NULL,
			duration decimal(10,3) DEFAULT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY repo_id (repo_id),
			KEY created_at (created_at)
		) {$charset_collate};";

		dbDelta( $sql_logs );

		// 2. Baseline Manifest Cache Table.
		$table_manifests = $wpdb->prefix . 'puck_manifests';
		$sql_manifests   = "CREATE TABLE {$table_manifests} (
			repo_id varchar(64) NOT NULL,
			commit_sha varchar(64) NOT NULL,
			manifest_hash varchar(64) NOT NULL,
			file_tree longtext NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (repo_id)
		) {$charset_collate};";

		dbDelta( $sql_manifests );

		// 3. Webhook Delivery Idempotency Table.
		//
		// The unique key is (repo_id, payload_hash) rather than the provider event
		// ID: the hash is derived from the raw body and is always present, while a
		// delivery ID is provider-optional (SNS sends none) and would leave the
		// guarantee unenforced for those drivers.
		$table_webhook_events = $wpdb->prefix . 'puck_webhook_events';
		$sql_webhook_events   = "CREATE TABLE {$table_webhook_events} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			repo_id varchar(64) NOT NULL,
			provider_event_id varchar(191) NOT NULL DEFAULT '',
			payload_hash char(64) NOT NULL,
			received_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY repo_payload (repo_id,payload_hash),
			KEY received_at (received_at)
		) {$charset_collate};";

		dbDelta( $sql_webhook_events );
	}
}
