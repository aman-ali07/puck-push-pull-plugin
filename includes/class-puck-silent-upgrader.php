<?php
/**
 * Silent Upgrader
 *
 * Executes Theme_Upgrader or Plugin_Upgrader headlessly using
 * Automatic_Upgrader_Skin with pre-update snapshot backup and post-upgrade hooks.
 *
 * @package Puck_Push_Pull
 */

defined( 'ABSPATH' ) || exit;

class Puck_Silent_Upgrader {

	/**
	 * Backup manager instance.
	 *
	 * @var Puck_Backup_Manager
	 */
	protected $backup_manager;

	/**
	 * Repository registry instance.
	 *
	 * @var Puck_Repository_Registry
	 */
	protected $registry;

	public function __construct( Puck_Repository_Registry $registry, Puck_Backup_Manager $backup_manager ) {
		$this->registry       = $registry;
		$this->backup_manager = $backup_manager;
	}

	/**
	 * Executes silent headless upgrade of a theme or plugin.
	 *
	 * @param string $slug Entity directory slug.
	 * @param string $type 'theme' or 'plugin'.
	 * @return true|WP_Error
	 */
	public function upgrade( $slug, $type = 'theme' ) {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';

		if ( ! WP_Filesystem() ) {
			return new WP_Error( 'puck_fs_init_failure', 'Could not initialize WP_Filesystem.' );
		}

		$repo = $this->registry->get_by_slug( $slug, $type );
		if ( ! $repo ) {
			return new WP_Error( 'puck_repo_not_found', sprintf( 'Repository entity %s not found in registry.', $slug ) );
		}

		// 1. Create pre-upgrade snapshot backup.
		$backup_res = $this->backup_manager->create_snapshot( $slug, $type );
		if ( is_wp_error( $backup_res ) ) {
			// Log warning but continue if backup fails due to missing ZipArchive.
			Puck_Audit_Logger::log( $slug, Puck_Audit_Logger::ACTION_PULL, Puck_Audit_Logger::STATUS_SKIPPED, 'Backup skipped: ' . $backup_res->get_error_message() );
		}

		// 2. Initialize appropriate WordPress core upgrader with Automatic_Upgrader_Skin.
		$skin = new Automatic_Upgrader_Skin();

		if ( 'theme' === $type ) {
			require_once ABSPATH . 'wp-admin/includes/theme.php';
			$upgrader = new Theme_Upgrader( $skin );
			$result   = $upgrader->upgrade( $slug );
		} else {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
			$upgrader    = new Plugin_Upgrader( $skin );
			$plugin_file = $this->registry->resolve_plugin_file( $repo );
			$result      = $upgrader->upgrade( $plugin_file );
		}

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		// 3. Update stamp file (.gitcommit) and registry state.
		$dir = $this->registry->get_entity_path( $repo );
		if ( ! empty( $repo['last_commit_sha'] ) && is_dir( $dir ) ) {
			@file_put_contents( trailingslashit( $dir ) . '.gitcommit', $repo['last_commit_sha'] );
		}

		// 4. Invalidate caches.
		if ( 'theme' === $type ) {
			wp_clean_themes_cache();
		} else {
			wp_clean_plugins_cache();
		}

		return true;
	}
}
