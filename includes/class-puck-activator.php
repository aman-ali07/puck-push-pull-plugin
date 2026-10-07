<?php
/**
 * Fired during plugin activation
 *
 * Runs database migrations via dbDelta for custom tables puck_logs and puck_manifests,
 * seeds defaults, and registers capability checks.
 *
 * @package Puck_Push_Pull
 */

defined( 'ABSPATH' ) || exit;

class Puck_Activator {

	/**
	 * Runs activation logic.
	 */
	public static function activate() {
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

		// 3. Register default settings if unset.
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

		// 4. Register current DB version.
		update_option( 'puck_db_version', PUCK_DB_VERSION );

		// 5. Seed initial tracked repository if theme harsh-trivedi exists.
		self::seed_default_repositories();
	}

	/**
	 * Seeds active theme if it was previously configured in legacy updater.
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

			$registry->save( array(
				'id'         => 'theme-' . $active_theme,
				'type'       => 'theme',
				'slug'       => $active_theme,
				'name'       => $theme_obj->exists() ? $theme_obj->get( 'Name' ) : $active_theme,
				'provider'   => 'github',
				'owner'      => 'harsh98trivedi',
				'repo_name'  => 'Harsh-Trivedi-WordPress-Theme',
				'repo_url'   => 'https://github.com/harsh98trivedi/Harsh-Trivedi-WordPress-Theme',
				'branch'     => ! empty( $legacy_branch ) ? $legacy_branch : 'main',
				'channel'    => 'branch',
				'token'      => $legacy_token,
				'auto_deploy'=> true,
				'auto_push'  => false,
			) );
		}
	}
}
