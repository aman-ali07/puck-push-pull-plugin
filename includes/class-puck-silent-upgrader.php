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

/**
 * Installs or upgrades entities from a pinned remote revision without
 * surfacing the WordPress upgrader UI.
 *
 * @package Puck_Push_Pull
 */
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

	/**
	 * Whether the current upgrade should validate downloaded packages.
	 *
	 * The `upgrader_pre_download` filter must not be active for unrelated
	 * updates or manual installs, so the hook is only registered while a
	 * Puck-initiated upgrade is running.
	 *
	 * @var bool
	 */
	protected $validate_downloads = false;

	/**
	 * Constructor.
	 *
	 * @param Puck_Repository_Registry $registry       Repository registry.
	 * @param Puck_Backup_Manager      $backup_manager Backup manager.
	 */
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
		$this->validate_downloads = true;
		add_filter( 'upgrader_pre_download', array( $this, 'validate_downloaded_package' ), 10, 1 );

		try {
			return $this->run_upgrade( $slug, $type );
		} finally {
			remove_filter( 'upgrader_pre_download', array( $this, 'validate_downloaded_package' ), 10 );
			$this->validate_downloads = false;
		}
	}

	/**
	 * Validates the package returned by the upgrader before extraction.
	 *
	 * WordPress applies `upgrader_pre_download` once before the download
	 * (`false`) and again with the local file path afterwards. Only the
	 * second call carries a path to inspect; returning a WP_Error aborts
	 * the upgrade before `unzip_file()` runs.
	 *
	 * @param string|false|WP_Error $reply Downloaded package path or pre-download reply.
	 * @return string|false|WP_Error
	 */
	public function validate_downloaded_package( $reply ) {
		if ( ! $this->validate_downloads || ! is_string( $reply ) || '' === $reply ) {
			return $reply;
		}

		$validation = Puck_Archive_Sanitizer::validate( $reply );
		if ( is_wp_error( $validation ) ) {
			return $validation;
		}

		return $reply;
	}

	/**
	 * Runs the upgrade after download validation has been enabled.
	 *
	 * @param string $slug Entity directory slug.
	 * @param string $type 'theme' or 'plugin'.
	 * @return true|WP_Error
	 */
	protected function run_upgrade( $slug, $type ) {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';

		if ( ! WP_Filesystem() ) {
			//
			// This is a permanent configuration fault, not a transient one: when the
			// filesystem method is not `direct`, WordPress has to ask for FTP/SSH
			// credentials, and nothing on a REST or webhook request can render that
			// form. The deploy would therefore fail identically on every retry, so
			// the message names the actual fix instead of echoing the generic
			// "could not initialise" text an operator cannot act on.
			//
			return new WP_Error(
				'puck_fs_init_failure',
				sprintf(
					'WordPress could not initialise the filesystem API (detected method: %s), so no theme or plugin files can be written. Automated deploys cannot prompt for FTP/SSH credentials. Fix this by defining FS_METHOD as "direct" in wp-config.php and making the web server user the owner of the theme and plugin directories, then retry.',
					function_exists( 'get_filesystem_method' ) ? get_filesystem_method() : 'unknown'
				)
			);
		}

		$repo = $this->registry->get_by_slug( $slug, $type );
		if ( ! $repo ) {
			return new WP_Error( 'puck_repo_not_found', sprintf( 'Repository entity %s not found in registry.', $slug ) );
		}

		//
		// Serialize this target before touching a single file. A webhook deploy and
		// a manual deploy of the same slug would otherwise both snapshot, both
		// extract, and one would restore over the other's work mid-flight. The lock
		// spans backup, upgrade, health check, and rollback because a rollback is
		// just as mutating as the deploy that failed.
		//
		$lock = Puck_Operation_Lock::acquire( $repo['id'], 'deploy' );
		if ( is_wp_error( $lock ) ) {
			Puck_Audit_Logger::log(
				$repo['id'],
				Puck_Audit_Logger::ACTION_PULL,
				Puck_Audit_Logger::STATUS_SKIPPED,
				'Deployment skipped: ' . $lock->get_error_message()
			);

			return $lock;
		}

		try {
			return $this->deploy_locked( $repo, $type );
		} finally {
			Puck_Operation_Lock::release( $repo['id'], $lock );
		}
	}

	/**
	 * Runs the deployment while the target lock is held.
	 *
	 * @param array  $repo Repository record.
	 * @param string $type 'theme' or 'plugin'.
	 * @return true|WP_Error
	 */
	protected function deploy_locked( array $repo, $type ) {
		$slug = $repo['slug'];

		// 1. Create pre-upgrade snapshot backup. Deployments fail closed: without
		// a verified recovery point, overwriting production files is unsafe.
		$backup_res = $this->backup_manager->create_snapshot( $slug, $type );
		if ( is_wp_error( $backup_res ) ) {
			Puck_Audit_Logger::log( $slug, Puck_Audit_Logger::ACTION_PULL, Puck_Audit_Logger::STATUS_FAILED, 'Deployment aborted: backup failed: ' . $backup_res->get_error_message() );

			return new WP_Error(
				'puck_backup_failed',
				sprintf( 'Deployment aborted because the pre-deployment backup failed: %s', $backup_res->get_error_message() ),
				array( 'backup_error' => $backup_res->get_error_code() )
			);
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
			$this->rollback_failed_deploy( $repo, $backup_res, $result );

			return $result;
		}

		//
		// WordPress only documents `true` as success, but `WP_Upgrader::run()` can
		// also return `false` (a silent no-op such as a package URL that resolved
		// to nothing) and `Plugin_Upgrader::upgrade()` passes that straight
		// through. Treating anything other than `true` as success would stamp
		// `.gitcommit` with a revision that was never written to disk and report a
		// deploy that changed nothing, so the check is explicit.
		//
		if ( true !== $result ) {
			$incomplete = new WP_Error(
				'puck_deploy_incomplete',
				'WordPress reported neither success nor an error for the package, so no files were replaced. The deploy was not applied.'
			);

			$this->rollback_failed_deploy( $repo, $backup_res, $incomplete );

			return $incomplete;
		}

		// 2b. Post-deployment health check. WordPress decides success purely on
		// extraction, so a package with the wrong internal structure (a nested
		// wrapper directory, a missing entry file) installs "successfully" and
		// leaves a broken entity live. The snapshot is still warm, so a failed
		// check is recoverable here.
		$health = $this->check_deployed_entity( $repo, $type );
		if ( is_wp_error( $health ) ) {
			$this->rollback_failed_deploy( $repo, $backup_res, $health );

			return $health;
		}

		// 3. Record the revision that is now on disk. A deploy installs whatever the
		// update transient offered, which is the remote branch head — not the SHA
		// this install last pushed. Legacy records have no `remote_head_sha`, so
		// they fall back to the conflated field to keep behaviour unchanged.
		$deployed_sha = ! empty( $repo['remote_head_sha'] ) ? $repo['remote_head_sha'] : ( ! empty( $repo['last_commit_sha'] ) ? $repo['last_commit_sha'] : '' );

		$dir = $this->registry->get_entity_path( $repo );
		if ( '' !== $deployed_sha && is_dir( $dir ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- writes a plain stamp file next to the deployed entity; WP_Filesystem adds no capability handling for plugin-owned paths.
			$stamp_written = file_put_contents( trailingslashit( $dir ) . '.gitcommit', $deployed_sha );
			if ( false === $stamp_written ) {
				Puck_Audit_Logger::log(
					$repo['id'],
					Puck_Audit_Logger::ACTION_PULL,
					Puck_Audit_Logger::STATUS_SKIPPED,
					'Deploy succeeded but the local .gitcommit stamp could not be written; next remote check may re-offer the same version.'
				);
			}

			$this->registry->record_revisions( $repo['id'], array( 'deployed' => $deployed_sha ) );
		}

		// 4. Invalidate caches.
		if ( 'theme' === $type ) {
			wp_clean_themes_cache();
		} else {
			wp_clean_plugins_cache();
		}

		return true;
	}

	/**
	 * Verifies the deployed entity is structurally usable.
	 *
	 * Only the checks WordPress itself requires are enforced — a theme without a
	 * `style.css` carrying a `Theme Name` header cannot be loaded at all, and a
	 * plugin with no top-level PHP file is not a plugin. Anything stricter would
	 * reject valid packages, and a false positive here rolls back a good deploy.
	 *
	 * @param array  $repo Repository record.
	 * @param string $type 'theme' or 'plugin'.
	 * @return true|WP_Error
	 */
	protected function check_deployed_entity( array $repo, $type ) {
		$dir = $this->registry->get_entity_path( $repo );

		if ( ! is_string( $dir ) || ! is_dir( $dir ) ) {
			return new WP_Error( 'puck_deploy_unhealthy', 'Deployment reported success but the target directory does not exist.' );
		}

		if ( 'theme' === $type ) {
			$stylesheet = trailingslashit( $dir ) . 'style.css';

			if ( ! is_readable( $stylesheet ) ) {
				return new WP_Error( 'puck_deploy_unhealthy', 'Deployment reported success but the theme has no readable style.css.' );
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads the header block of a local file just validated as readable inside the deployed entity.
			$header = (string) file_get_contents( $stylesheet, false, null, 0, 8192 );

			if ( ! preg_match( '/^[ \t\/*#@]*Theme Name:/mi', $header ) ) {
				return new WP_Error( 'puck_deploy_unhealthy', 'Deployment reported success but style.css declares no Theme Name header.' );
			}

			return true;
		}

		$php_files = glob( trailingslashit( $dir ) . '*.php' );

		if ( ! is_array( $php_files ) || empty( $php_files ) ) {
			return new WP_Error( 'puck_deploy_unhealthy', 'Deployment reported success but the plugin contains no top-level PHP file.' );
		}

		return true;
	}

	/**
	 * Restores the pre-deployment snapshot after a failed upgrade.
	 *
	 * WordPress's upgrader writes into the live target, so a failed upgrade can
	 * leave a partially updated entity on disk. Returning the error alone would
	 * report the failure while leaving the site broken; the snapshot taken moments
	 * earlier is the only known-good state, so it is restored first.
	 *
	 * The original error is returned unchanged, so callers that match on its code
	 * keep working. Because the restore promotes a staged tree over the target,
	 * files the failed deploy added are gone afterwards too, so the target matches
	 * the snapshot exactly (TASK-12).
	 *
	 * @param array    $repo       Repository record.
	 * @param string   $backup_zip Snapshot path returned by create_snapshot().
	 * @param WP_Error $error      Original upgrade error.
	 * @return void
	 */
	protected function rollback_failed_deploy( array $repo, $backup_zip, WP_Error $error ) {
		$dir = $this->registry->get_entity_path( $repo );

		if ( ! is_string( $backup_zip ) || '' === $backup_zip || ! is_dir( $dir ) ) {
			Puck_Audit_Logger::log(
				$repo['id'],
				Puck_Audit_Logger::ACTION_PULL,
				Puck_Audit_Logger::STATUS_FAILED,
				sprintf( 'Deployment failed and could not be rolled back automatically: %s', $error->get_error_message() )
			);

			return;
		}

		$restored = $this->backup_manager->restore_snapshot( $backup_zip, $dir );

		if ( is_wp_error( $restored ) || true !== $restored ) {
			$reason = is_wp_error( $restored ) ? $restored->get_error_message() : 'archive extraction failed';

			Puck_Audit_Logger::log(
				$repo['id'],
				Puck_Audit_Logger::ACTION_PULL,
				Puck_Audit_Logger::STATUS_FAILED,
				sprintf( 'Deployment failed AND the automatic rollback failed (%s). Manual restore required from %s. Cause: %s', $reason, $backup_zip, $error->get_error_message() )
			);

			return;
		}

		Puck_Audit_Logger::log(
			$repo['id'],
			Puck_Audit_Logger::ACTION_PULL,
			Puck_Audit_Logger::STATUS_FAILED,
			sprintf( 'Deployment failed; target rolled back to the pre-deployment snapshot. Cause: %s', $error->get_error_message() )
		);
	}
}
