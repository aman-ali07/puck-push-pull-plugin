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
		self::install_schema();

		// Register default settings if unset.
		if ( false === get_option( 'puck_settings' ) ) {
			add_option(
				'puck_settings',
				array(
					'enable_cli_fallback'    => false,
					'backup_retention_count' => 3,
					'disable_ssl_verify'     => false,
					'auto_sync_interval'     => 'hourly',
				)
			);
		}

		// Register current DB version.
		update_option( 'puck_db_version', PUCK_DB_VERSION );

		// Seed the first tracked repository from the currently active theme.
		self::seed_default_repositories();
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

	/**
	 * Seeds active theme if it was previously configured in legacy updater.
	 *
	 * @return void
	 */
	protected static function seed_default_repositories() {
		$registry = new Puck_Repository_Registry();
		$existing = $registry->get_all();

		if ( empty( $existing ) ) {
			$active_theme = get_template();
			$theme_obj    = wp_get_theme( $active_theme );

			// Check if legacy settings existed in harsh_theme options.
			$legacy_token  = get_option( 'harsh_theme_github_token', '' );
			$legacy_branch = get_option( 'harsh_theme_github_branch', 'main' );

			$registry->save(
				array(
					'id'          => 'theme-' . $active_theme,
					'type'        => 'theme',
					'slug'        => $active_theme,
					'name'        => $theme_obj->exists() ? $theme_obj->get( 'Name' ) : $active_theme,
					'provider'    => 'github',
					'owner'       => 'harsh98trivedi',
					'repo_name'   => 'Harsh-Trivedi-WordPress-Theme',
					'repo_url'    => 'https://github.com/harsh98trivedi/Harsh-Trivedi-WordPress-Theme',
					'branch'      => ! empty( $legacy_branch ) ? $legacy_branch : 'main',
					'channel'     => 'branch',
					'token'       => $legacy_token,
					'auto_deploy' => true,
					'auto_push'   => false,
				)
			);
		}
	}
}
