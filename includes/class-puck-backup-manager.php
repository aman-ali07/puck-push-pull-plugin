<?php
/**
 * Backup Manager
 *
 * Creates pre-update zip snapshots of themes/plugins in wp-content/uploads/,
 * under a randomly named subdirectory.
 * and registers a shutdown hook to automatically restore previous backups if a fatal
 * error occurs after an upgrade.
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
 * Creates and prunes pre-deployment backup snapshots.
 *
 * @package Puck_Push_Pull
 */
class Puck_Backup_Manager {

	/**
	 * Active backup metadata for shutdown recovery hook.
	 *
	 * @var array|null
	 */
	protected static $active_upgrade = null;

	/**
	 * Returns upload directory path for backups.
	 *
	 * @return string
	 */
	/**
	 * Option holding the per-installation directory token.
	 */
	const DIR_TOKEN_OPTION = 'puck_backup_dir_token';

	/**
	 * Returns the backup directory, creating and protecting it when needed.
	 *
	 * The directory name carries a random per-installation token. Server-level
	 * guards are the primary defence but are only honoured by Apache with
	 * `AllowOverride` enabled — nginx and IIS ignore `.htaccess` outright, so
	 * a guessable path such as `uploads/puck-backups/` stays fetchable on those
	 * hosts no matter what the file contains. An unguessable name is the part of
	 * the protection that does not depend on the web server.
	 *
	 * @return string
	 */
	public function get_backup_dir() {
		$upload = wp_upload_dir();
		$dir    = trailingslashit( $upload['basedir'] ) . 'puck-backups-' . $this->get_dir_token();

		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}

		$this->write_guard_files( $dir );

		return $dir;
	}

	/**
	 * Returns the stored directory token, generating it once per installation.
	 *
	 * A malformed or missing value is regenerated rather than trusted, so a
	 * corrupted option cannot collapse the path back to a guessable one.
	 *
	 * @return string 12 hex characters.
	 */
	private function get_dir_token() {
		$token = get_option( self::DIR_TOKEN_OPTION );

		if ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9]{12}$/', $token ) ) {
			$token = bin2hex( random_bytes( 6 ) );
			update_option( self::DIR_TOKEN_OPTION, $token, false );
		}

		return $token;
	}

	/**
	 * Ensures every server guard file exists.
	 *
	 * Written on each call rather than only at creation: a directory left by an
	 * earlier version holds the Apache 2.2-only `Deny from all`, which a 2.4
	 * server without `mod_access_compat` rejects. Existing files are never
	 * overwritten, so operators can tighten the rules without them coming back.
	 *
	 * @param string $dir Backup directory.
	 * @return void
	 */
	private function write_guard_files( $dir ) {
		$guards = array(
			'.htaccess'  => "# Deny direct access to backup archives.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n\t<system.webServer>\n\t\t<authorization>\n\t\t\t<deny users=\"*\" />\n\t\t</authorization>\n\t</system.webServer>\n</configuration>\n",
			'index.php'  => "<?php\n// Silence is golden.\n",
		);

		foreach ( $guards as $name => $contents ) {
			$path = $dir . '/' . $name;

			if ( file_exists( $path ) ) {
				continue;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- writing static guard files for the plugin's own directory; direct writes keep this dependency-free and fail identically to wp_mkdir_p().
			file_put_contents( $path, $contents );
		}
	}

	/**
	 * Creates a zip snapshot of an existing theme or plugin folder.
	 *
	 * @param string $slug Entity directory slug.
	 * @param string $type 'theme' or 'plugin'.
	 * @return string|WP_Error Absolute path to backup zip or WP_Error.
	 */
	public function create_snapshot( $slug, $type = 'theme' ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'puck_no_ziparchive', 'PHP ZipArchive extension is required for backups.' );
		}

		$source_dir = ( 'theme' === $type ) ? trailingslashit( get_theme_root() ) . $slug : trailingslashit( WP_PLUGIN_DIR ) . $slug;
		if ( ! is_dir( $source_dir ) ) {
			return new WP_Error( 'puck_dir_not_found', 'Target directory does not exist for backup.' );
		}

		$backup_dir = $this->get_backup_dir();
		$filename   = sprintf( '%s-%s-%s.zip', $slug, gmdate( 'Ymd-His' ), wp_generate_password( 6, false ) );
		$zip_path   = trailingslashit( $backup_dir ) . $filename;

		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			return new WP_Error( 'puck_zip_create_failed', 'Could not create backup zip archive.' );
		}

		$source_dir = untrailingslashit( wp_normalize_path( $source_dir ) );
		$files      = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $source_dir, RecursiveDirectoryIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::SELF_FIRST
		);

		foreach ( $files as $file ) {
			$file_path     = wp_normalize_path( $file->getPathname() );
			$relative_path = substr( $file_path, strlen( $source_dir ) + 1 );

			if ( $file->isDir() ) {
				$added = $this->add_snapshot_entry( $zip, $file_path, $relative_path, true );
			} elseif ( $file->isFile() ) {
				$added = $this->add_snapshot_entry( $zip, $file_path, $relative_path, false );
			} else {
				continue;
			}

			// ZipArchive reports a failed entry as false. Ignoring it produces a
			// "successful" snapshot that cannot restore the tree it was meant
			// to protect — the deploy then overwrites production without a
			// usable recovery point.
			if ( true !== $added ) {
				$zip->close();
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- deletes the incomplete archive this method just created.
				@unlink( $zip_path );

				return new WP_Error(
					'puck_snapshot_write_failed',
					sprintf( 'Could not add "%s" to the pre-deployment snapshot; deployment aborted.', $relative_path )
				);
			}
		}

		if ( true !== $zip->close() ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- deletes the incomplete archive this method just created.
			@unlink( $zip_path );

			return new WP_Error( 'puck_snapshot_close_failed', 'Could not finalise the pre-deployment snapshot; deployment aborted.' );
		}

		// Record active upgrade for rollback guard.
		self::$active_upgrade = array(
			'slug'        => $slug,
			'type'        => $type,
			'source_dir'  => $source_dir,
			'backup_path' => $zip_path,
		);

		// Prune older backups for this slug (keep last 3).
		$this->prune_backups( $slug );

		return $zip_path;
	}

	/**
	 * Adds one file or directory to a snapshot archive.
	 *
	 * Kept separate so the failure of a single entry can be handled by the
	 * caller, which is the difference between a verified recovery point and a
	 * truncated archive discovered only during a rollback.
	 *
	 * @param ZipArchive $zip           Archive being built.
	 * @param string     $path          Source path on disk.
	 * @param string     $relative_path Entry name inside the archive.
	 * @param bool       $is_dir        Whether this is a directory entry.
	 * @return bool True when the entry was accepted.
	 */
	protected function add_snapshot_entry( ZipArchive $zip, $path, $relative_path, $is_dir ) {
		return $is_dir ? $zip->addEmptyDir( $relative_path ) : $zip->addFile( $path, $relative_path );
	}

	/**
	 * Restores a snapshot zip so the destination matches the archive exactly.
	 *
	 * Extracting over a live directory cannot remove files the failed deployment
	 * added, so the archive is unpacked into a staging tree first and then
	 * promoted into place. The current tree is moved aside rather than deleted,
	 * so a failed promotion can be rolled back instead of losing the entity.
	 *
	 * @param string $backup_zip Path to zip.
	 * @param string $destination Target folder.
	 * @return bool|WP_Error
	 */
	public function restore_snapshot( $backup_zip, $destination ) {
		if ( ! file_exists( $backup_zip ) ) {
			return new WP_Error( 'puck_backup_missing', 'Backup zip archive not found.' );
		}

		$zip = new ZipArchive();
		if ( true !== $zip->open( $backup_zip ) ) {
			return new WP_Error( 'puck_zip_open_failed', 'Could not open backup archive for restoration.' );
		}

		$destination = untrailingslashit( $destination );
		$staging     = $destination . '.puck-restore';
		$previous    = $destination . '.puck-prev';

		// Leftovers from an interrupted restore must never be reused: a stale
		// staging tree would silently resurrect files from an older snapshot.
		$this->delete_directory( $staging );
		$this->delete_directory( $previous );

		if ( ! wp_mkdir_p( $staging ) ) {
			$zip->close();

			return new WP_Error( 'puck_restore_staging_failed', 'Could not create a staging directory for restoration.' );
		}

		$extracted = $zip->extractTo( $staging );
		$zip->close();

		if ( ! $extracted ) {
			$this->delete_directory( $staging );

			return new WP_Error( 'puck_restore_extract_failed', 'Could not extract the backup archive.' );
		}

		$had_target = is_dir( $destination );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- same-filesystem rename is the point; WP_Filesystem::move() adds no atomicity.
		if ( $had_target && ! rename( $destination, $previous ) ) {
			$this->delete_directory( $staging );

			return new WP_Error( 'puck_restore_replace_failed', 'Could not move the current directory aside for restoration.' );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- this is the promotion step itself.
		if ( ! rename( $staging, $destination ) ) {
			if ( $had_target ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- puts the original tree back after a failed promotion.
				rename( $previous, $destination );
			}

			$this->delete_directory( $staging );

			return new WP_Error( 'puck_restore_replace_failed', 'Could not promote the restored directory into place.' );
		}

		$this->delete_directory( $previous );

		return true;
	}

	/**
	 * Recursively deletes a directory tree.
	 *
	 * @param string $path Directory path.
	 * @return bool True when the path no longer exists.
	 */
	private function delete_directory( $path ) {
		if ( ! is_dir( $path ) ) {
			return true;
		}

		$items = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $path, RecursiveDirectoryIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $items as $item ) {
			$item_path = $item->getPathname();

			// Split rather than a ternary: a single statement mixing rmdir() and
			// unlink() cannot be annotated for both sniffs reliably.
			if ( $item->isDir() ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- removing a staging tree the plugin created; WP_Filesystem adds no capability handling for plugin-owned paths.
				$removed = rmdir( $item_path );
			} else {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- same as above; wp_delete_file() runs the same call plus hooks this cleanup does not need.
				$removed = unlink( $item_path );
			}

			if ( ! $removed ) {
				return false;
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- see above.
		return rmdir( $path );
	}

	/**
	 * Keeps only the N most recent backups per entity.
	 *
	 * @param string $slug Entity slug.
	 * @param int    $keep Count to preserve.
	 * @return void
	 */
	public function prune_backups( $slug, $keep = 3 ) {
		$backup_dir = $this->get_backup_dir();
		$files      = glob( trailingslashit( $backup_dir ) . $slug . '-*.zip' );

		if ( is_array( $files ) && count( $files ) > $keep ) {
			rsort( $files );
			$to_delete = array_slice( $files, $keep );
			foreach ( $to_delete as $old_file ) {
				wp_delete_file( $old_file );
			}
		}
	}

	/**
	 * Fatal error shutdown hook detecting post-upgrade crashes.
	 *
	 * @return void
	 */
	public static function shutdown_rollback_guard() {
		if ( empty( self::$active_upgrade ) ) {
			return;
		}

		$error = error_get_last();

		if ( is_array( $error ) ) {
			self::handle_fatal( $error );
		}
	}

	/**
	 * Disarms the fatal-error rollback guard.
	 *
	 * The guard is armed when a snapshot is taken. Once the deploy has finished
	 * — successfully or with a handled failure — a later fatal in the same
	 * request must not restore the snapshot over the new version.
	 *
	 * @return void
	 */
	public static function clear_active_upgrade() {
		self::$active_upgrade = array();
	}

	/**
	 * Rolls back an armed upgrade when a fatal error came from its directory.
	 *
	 * Split from the shutdown hook so the decision can be exercised directly: a
	 * test cannot install a real fatal error without ending the process, which
	 * left this the only untested path in the deploy chain.
	 *
	 * The outcome is recorded as it happened. It used to log `success` whenever a
	 * restore was *attempted*, so a failed rollback — the site still broken —
	 * read as a recovery in the audit log, exactly when the log is the only
	 * evidence an operator has.
	 *
	 * @param array{type: int, message: string, file: string, line: int} $error Fatal error from error_get_last().
	 * @return void
	 */
	public static function handle_fatal( array $error ) {
		if ( empty( self::$active_upgrade ) ) {
			return;
		}

		$fatal_types = array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR );

		if ( ! isset( $error['type'] ) || ! in_array( (int) $error['type'], $fatal_types, true ) ) {
			return;
		}

		$error_file = isset( $error['file'] ) ? wp_normalize_path( (string) $error['file'] ) : '';
		if ( '' === $error_file ) {
			return;
		}

		// Check if the error originated inside the upgraded theme or plugin
		// directory. Matching on `/slug/` rather than a bare `slug` substring
		// stops `my-plugin` from claiming a crash in `my-plugin-extra` and
		// rolling back an entity that was never running.
		$upgrade = self::$active_upgrade;

		if ( false === strpos( $error_file, '/' . $upgrade['slug'] . '/' ) ) {
			return;
		}

		$cause = sprintf(
			'%s on line %d',
			isset( $error['message'] ) ? (string) $error['message'] : 'unknown fatal error',
			isset( $error['line'] ) ? (int) $error['line'] : 0
		);

		$manager  = new self();
		$restored = $manager->restore_snapshot( $upgrade['backup_path'], $upgrade['source_dir'] );

		if ( true === $restored ) {
			// The restored snapshot is what is on disk now. Re-baseline it, or
			// the next scheduled push will commit the revert of a deploy that
			// just crashed. The registry is resolved by slug because the fatal
			// guard has no repository ID to work from.
			if ( function_exists( 'puck_push_pull' ) ) {
				$plugin = puck_push_pull();
				$repo   = $plugin->registry->get_by_slug( $upgrade['slug'], $upgrade['type'] );
				if ( is_array( $repo ) && isset( $repo['id'] ) ) {
					$plugin->registry->rebaseline_after_rollback( $repo['id'] );
				}
			}

			Puck_Audit_Logger::log(
				$upgrade['slug'],
				Puck_Audit_Logger::ACTION_ROLLBACK,
				Puck_Audit_Logger::STATUS_SUCCESS,
				sprintf( 'Auto-rollback completed: fatal error in upgraded %s (%s); the pre-deployment snapshot was restored.', $upgrade['slug'], $cause )
			);

			return;
		}

		$reason = is_wp_error( $restored ) ? $restored->get_error_message() : 'archive extraction failed';

		Puck_Audit_Logger::log(
			$upgrade['slug'],
			Puck_Audit_Logger::ACTION_ROLLBACK,
			Puck_Audit_Logger::STATUS_FAILED,
			sprintf(
				'Auto-rollback FAILED (%s): fatal error in upgraded %s (%s) left the broken version live. Manual restore required from %s.',
				$reason,
				$upgrade['slug'],
				$cause,
				$upgrade['backup_path']
			)
		);
	}
}
