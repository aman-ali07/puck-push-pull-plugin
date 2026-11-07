<?php
/**
 * Backup Manager
 *
 * Creates pre-update zip snapshots of themes/plugins in wp-content/uploads/puck-backups/
 * and registers a shutdown hook to automatically restore previous backups if a fatal
 * error occurs after an upgrade.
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
	public function get_backup_dir() {
		$upload = wp_upload_dir();
		$dir    = trailingslashit( $upload['basedir'] ) . 'puck-backups';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );

			// Write protective .htaccess and index.php.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- writes two static guard files during one-time directory bootstrap; direct writes keep this dependency-free and fail identically to wp_mkdir_p().
			file_put_contents( $dir . '/.htaccess', "Deny from all\n" );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- same one-time guard-file bootstrap as above.
			file_put_contents( $dir . '/index.php', "<?php // Silence\n" );
		}
		return $dir;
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
				$zip->addEmptyDir( $relative_path );
			} elseif ( $file->isFile() ) {
				$zip->addFile( $file_path, $relative_path );
			}
		}

		$zip->close();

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
		if ( ! empty( $error ) && in_array( $error['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR ), true ) ) {
			// Check if error originated from the upgraded theme or plugin directory.
			$upgrade    = self::$active_upgrade;
			$error_file = wp_normalize_path( $error['file'] );

			if ( false !== strpos( $error_file, $upgrade['slug'] ) ) {
				// Fatal crash detected inside upgraded folder! Trigger automatic rollback.
				$manager = new self();
				$manager->restore_snapshot( $upgrade['backup_path'], $upgrade['source_dir'] );

				Puck_Audit_Logger::log(
					$upgrade['slug'],
					Puck_Audit_Logger::ACTION_ROLLBACK,
					Puck_Audit_Logger::STATUS_SUCCESS,
					sprintf( 'Auto-rollback triggered: Fatal error in upgraded %s: %s on line %d', $upgrade['slug'], $error['message'], $error['line'] )
				);
			}
		}
	}
}
