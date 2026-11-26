<?php
/**
 * Silent Upgrader
 *
 * Executes Theme_Upgrader or Plugin_Upgrader headlessly using
 * Automatic_Upgrader_Skin with pre-update snapshot backup and post-upgrade hooks.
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
	 * Entity type of the Puck-initiated upgrade in flight, or '' when none is.
	 *
	 * `upgrader_source_selection` fires for every plugin and theme install on the
	 * site, so the staged-package check has to know whether the upgrade in
	 * progress is the one this class started. Validating other people's installs
	 * would make Puck the reason an unrelated package was rejected.
	 *
	 * @var string
	 */
	protected $staged_type = '';

	/**
	 * Rejection produced by the staged-package check, or null.
	 *
	 * It has to be captured here because `Plugin_Upgrader::upgrade()` returns
	 * `$this->result` rather than the error `WP_Upgrader::run()` produced, and
	 * `$this->result` is never set on that path — so the caller sees `false`, not
	 * the reason. Without this the operator gets "no files were replaced" when the
	 * real answer is "the package's internal structure is wrong".
	 *
	 * @var WP_Error|null
	 */
	protected $staged_error = null;

	/**
	 * Entity-relative paths the staged package contains, or `array()` when unknown.
	 *
	 * The manifest baseline written after a deploy must describe what the
	 * *package* put on disk, not everything that happens to sit in the directory
	 * afterwards: a local-only file that was already there when the deploy landed
	 * would otherwise be adopted as "already synced" and never pushed.
	 *
	 * Paths are captured relative to the staged source directory — the directory
	 * WordPress moves into place — so the keys match the deployed tree exactly,
	 * whether or not the provider wrapped the archive in its own root folder.
	 *
	 * @var array<int, string>
	 */
	protected $staged_tree = array();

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
	 * @param string $slug       Entity directory slug.
	 * @param string $type       'theme' or 'plugin'.
	 * @param string $target_sha Revision this deploy targets, when the caller knows it.
	 * @return true|WP_Error
	 */
	public function upgrade( $slug, $type = 'theme', $target_sha = '' ) {
		$this->validate_downloads = true;
		$this->staged_type        = $type;
		$this->staged_error       = null;
		$this->staged_tree        = array();
		add_filter( 'upgrader_pre_download', array( $this, 'validate_downloaded_package' ), 10, 4 );
		add_filter( 'upgrader_source_selection', array( $this, 'validate_staged_source' ), 10, 4 );

		try {
			return $this->run_upgrade( $slug, $type, sanitize_text_field( (string) $target_sha ) );
		} finally {
			remove_filter( 'upgrader_pre_download', array( $this, 'validate_downloaded_package' ), 10 );
			remove_filter( 'upgrader_source_selection', array( $this, 'validate_staged_source' ), 10 );
			// A fatal error stops execution before this point, so the shutdown
			// guard stays armed exactly when it is needed. Every other outcome
			// must disarm it, or a later crash in the same request rolls back a
			// deploy that already succeeded.
			$this->backup_manager->clear_active_upgrade();
			$this->validate_downloads = false;
			$this->staged_type        = '';
			$this->staged_error       = null;
			$this->staged_tree        = array();
		}
	}

	/**
	 * Validates the package before WordPress extracts it.
	 *
	 * Core applies `upgrader_pre_download` once with `false` and then downloads
	 * the URL itself; there is no second call with the path. For a Puck upgrade
	 * we therefore do the fetch here, validate the file, and hand the path back
	 * so core skips its own download and installs the archive we inspected.
	 * Returning a WP_Error aborts before `unzip_file()` runs.
	 *
	 * @param string|false|WP_Error $reply      Pre-download reply from an earlier filter.
	 * @param string                $package    Package URL or local path.
	 * @param object|null           $upgrader   Upgrader instance (unused).
	 * @param array                 $hook_extra Hook context (unused).
	 * @return string|false|WP_Error
	 */
	public function validate_downloaded_package( $reply, $package = '', $upgrader = null, $hook_extra = array() ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- signature mandated by upgrader_pre_download.
		if ( ! $this->validate_downloads ) {
			return $reply;
		}

		// A provider such as AWS can supply a local package through an earlier
		// filter. Validate that path too, without downloading anything.
		if ( is_string( $reply ) && '' !== $reply ) {
			return $this->validate_package_file( $reply );
		}

		if ( false !== $reply || ! is_string( $package ) || '' === $package ) {
			return $reply;
		}

		// A local archive (an uploaded package, or the fixture path used by the
		// deploy harness) is installable too, so validate it before extraction.
		if ( ! preg_match( '#^https?://#i', $package ) ) {
			return is_file( $package ) ? $this->validate_package_file( $package ) : $reply;
		}

		if ( ! function_exists( 'download_url' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$downloaded = download_url( $package );
		if ( is_wp_error( $downloaded ) ) {
			return $downloaded;
		}

		$validated = $this->validate_package_file( $downloaded );
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}

		return $validated;
	}

	/**
	 * Validates one local archive, deleting it when it is unsafe.
	 *
	 * @param string $path Absolute path to a downloaded archive.
	 * @return string|WP_Error Validated path, or the validation error.
	 */
	private function validate_package_file( $path ) {
		if ( ! is_string( $path ) || '' === $path ) {
			return new WP_Error( 'puck_download_failed', 'The package download did not produce a file.' );
		}

		$validation = Puck_Archive_Sanitizer::validate( $path );
		if ( is_wp_error( $validation ) ) {
			// Do not leave a rejected archive where core could still extract it.
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- deletes a temporary download this method created on failure.
			@unlink( $path );

			return $validation;
		}

		return $path;
	}

	/**
	 * Rejects an unhealthy package while it is still staged.
	 *
	 * WordPress extracts into a temporary directory, applies this filter, and only
	 * then moves the result over the live entity. Checking here means a package
	 * with a nested wrapper directory or no entry file never becomes the live
	 * entity at all — the site keeps running the version that was working, instead
	 * of being restored from a snapshot after a window where it was broken.
	 *
	 * The move itself stays WordPress's: reimplementing `fs_rename()`'s
	 * permissions and filesystem-method handling would trade a core-maintained
	 * path for a local one. What this adds is the decision point WordPress does
	 * not offer.
	 *
	 * @param string|WP_Error $source        Directory the package was extracted to.
	 * @param string          $remote_source Remote source path (unused).
	 * @param object          $upgrader      Upgrader instance (unused).
	 * @param array           $hook_extra    Extra arguments about the install.
	 * @return string|WP_Error Source directory, or an error to abort before the move.
	 */
	public function validate_staged_source( $source, $remote_source = '', $upgrader = null, $hook_extra = array() ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- signature mandated by the upgrader_source_selection filter.
		if ( '' === $this->staged_type || is_wp_error( $source ) || ! is_string( $source ) ) {
			return $source;
		}

		// `$hook_extra['type']` is the install type WordPress is performing. When
		// it disagrees with ours, this is somebody else's upgrade and not ours to
		// judge.
		if ( isset( $hook_extra['type'] ) && $hook_extra['type'] !== $this->staged_type ) {
			return $source;
		}

		$health = $this->check_entity_health( $source, $this->staged_type, 'before installation' );

		if ( is_wp_error( $health ) ) {
			$this->staged_error = $health;

			return $health;
		}

		// Only a package that is about to be installed defines a baseline. A
		// rejected one must leave `staged_tree` empty, so a later deploy cannot
		// filter its baseline through a package that was never installed.
		$this->staged_tree = $this->list_package_files( $source );

		return $source;
	}

	/**
	 * Lists the files inside a staged package, relative to its root.
	 *
	 * Relative to the staged source, not to any provider wrapper inside it: the
	 * source directory is what WordPress moves onto the entity path, so its
	 * children are the deployed entity's children. Ignore rules are deliberately
	 * not applied here — the caller intersects this list with a real scan of the
	 * deployed directory, and a path the scanner skips simply drops out.
	 *
	 * @param string $dir Staged package directory.
	 * @return array<int, string> Normalised relative paths, sorted.
	 */
	protected function list_package_files( $dir ) {
		$root = untrailingslashit( wp_normalize_path( (string) $dir ) );

		if ( '' === $root || ! is_dir( $root ) ) {
			return array();
		}

		$files    = array();
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $root, RecursiveDirectoryIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::SELF_FIRST
		);

		foreach ( $iterator as $item ) {
			if ( ! $item->isFile() ) {
				continue;
			}

			$files[] = ltrim( substr( wp_normalize_path( $item->getPathname() ), strlen( $root ) ), '/' );
		}

		sort( $files );

		return $files;
	}

	/**
	 * Runs the upgrade after download validation has been enabled.
	 *
	 * @param string $slug       Entity directory slug.
	 * @param string $type       'theme' or 'plugin'.
	 * @param string $target_sha Revision this deploy targets, when the caller knows it.
	 * @return true|WP_Error
	 */
	protected function run_upgrade( $slug, $type, $target_sha = '' ) {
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
			return $this->deploy_locked( $repo, $type, $target_sha );
		} finally {
			Puck_Operation_Lock::release( $repo['id'], $lock );
		}
	}

	/**
	 * Runs the deployment while the target lock is held.
	 *
	 * @param array  $repo       Repository record.
	 * @param string $type       'theme' or 'plugin'.
	 * @param string $target_sha Revision this deploy targets, when the caller knows it.
	 * @return true|WP_Error
	 */
	protected function deploy_locked( array $repo, $type, $target_sha = '' ) {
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

		//
		// A staged rejection happens before core moves the package over the live
		// entity, so nothing was replaced and there is nothing to roll back — the
		// site is still running the version that worked. Rolling back anyway would
		// overwrite a healthy tree with a snapshot for no benefit, and would turn a
		// clean refusal into a second filesystem operation that can itself fail.
		//
		if ( is_wp_error( $this->staged_error ) ) {
			Puck_Audit_Logger::log(
				$repo['id'],
				Puck_Audit_Logger::ACTION_PULL,
				Puck_Audit_Logger::STATUS_FAILED,
				'Deployment rejected before installation: ' . $this->staged_error->get_error_message()
			);

			return $this->staged_error;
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

		// 3. Record the revision that is now on disk. A queued deploy knows the
		// revision its delivery named, and that is the fact to write: the registry's
		// `remote_head_sha` can be moved by a delivery arriving while this one is
		// still running, which would leave the record naming a revision that was
		// never installed. A manual deploy has no target of its own and falls back
		// to the remote head; legacy records have no `remote_head_sha` at all, so
		// they keep using the conflated field.
		$deployed_sha = '' !== $target_sha ? $target_sha : ( ! empty( $repo['remote_head_sha'] ) ? $repo['remote_head_sha'] : ( ! empty( $repo['last_commit_sha'] ) ? $repo['last_commit_sha'] : '' ) );

		$dir = $this->registry->get_entity_path( $repo );
		if ( is_dir( $dir ) ) {
			if ( '' !== $deployed_sha ) {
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

			// The tree on disk is now the deployed revision: make it the baseline so
			// the next push does not commit the whole deployed tree back. This is
			// needed even for a legacy record with no revision to stamp — the files
			// were replaced regardless of what the record happens to know.
			$this->registry->refresh_manifest( $repo['id'], $deployed_sha, $this->staged_tree );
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

		return $this->check_entity_health( $dir, $type, 'after installation' );
	}

	/**
	 * Checks that a directory holds a loadable plugin or theme.
	 *
	 * Shared by the staged check (before WordPress moves the package into place)
	 * and the deployed check (afterwards), so both reject the same things for the
	 * same reasons — a package that passes staging and fails installation would
	 * otherwise be a contradiction nobody could debug.
	 *
	 * @param string $dir     Directory to inspect.
	 * @param string $type    'theme' or 'plugin'.
	 * @param string $context Where the directory is, for the message ('before installation', 'after installation').
	 * @return true|WP_Error
	 */
	protected function check_entity_health( $dir, $type, $context ) {
		if ( ! is_dir( $dir ) ) {
			return new WP_Error(
				'puck_deploy_unhealthy',
				sprintf( 'The package was rejected %s: the expected directory is missing.', $context )
			);
		}

		if ( 'theme' === $type ) {
			$stylesheet = trailingslashit( $dir ) . 'style.css';

			if ( ! is_readable( $stylesheet ) ) {
				return new WP_Error(
					'puck_deploy_unhealthy',
					sprintf( 'The package was rejected %s: the theme has no readable style.css.', $context )
				);
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads the header block of a local file just validated as readable inside the package directory.
			$header = (string) file_get_contents( $stylesheet, false, null, 0, 8192 );

			if ( ! preg_match( '/^[ \t\/*#@]*Theme Name:/mi', $header ) ) {
				return new WP_Error(
					'puck_deploy_unhealthy',
					sprintf( 'The package was rejected %s: style.css declares no Theme Name header.', $context )
				);
			}

			return true;
		}

		$php_files = glob( trailingslashit( $dir ) . '*.php' );

		if ( ! is_array( $php_files ) || empty( $php_files ) ) {
			return new WP_Error(
				'puck_deploy_unhealthy',
				sprintf( 'The package was rejected %s: the plugin contains no top-level PHP file.', $context )
			);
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

		// Restoring files is not enough: the manifest still describes the failed
		// revision. Without this, auto-push diffs the restored tree against that
		// stale baseline and commits a revert of the shared branch.
		$this->registry->rebaseline_after_rollback( $repo['id'] );

		Puck_Audit_Logger::log(
			$repo['id'],
			Puck_Audit_Logger::ACTION_PULL,
			Puck_Audit_Logger::STATUS_FAILED,
			sprintf( 'Deployment failed; target rolled back to the pre-deployment snapshot. Cause: %s', $error->get_error_message() )
		);
	}
}
