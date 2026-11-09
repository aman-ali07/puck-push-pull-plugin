<?php
/**
 * Archive Sanitizer
 *
 * Validates provider-downloaded ZIP packages before WordPress extracts them.
 * WordPress extracts archives into the target directory; a malicious entry
 * could otherwise escape it via `..`, an absolute path, or a symlink.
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
 * Sanitizes downloaded archives before installation (path traversal and
 * symlink entry rejection).
 *
 * @package Puck_Push_Pull
 */
class Puck_Archive_Sanitizer {

	/**
	 * Maximum number of entries in a package.
	 */
	const MAX_ENTRIES = 10000;

	/**
	 * Maximum total uncompressed size (100 MB).
	 */
	const MAX_UNCOMPRESSED_BYTES = 104857600;

	/**
	 * Validates every entry in a ZIP archive.
	 *
	 * @param string $path Absolute path to the downloaded archive.
	 * @return true|WP_Error
	 */
	public static function validate( $path ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'puck_zip_unavailable', 'ZipArchive is required to validate downloaded packages.' );
		}

		if ( ! is_string( $path ) || ! is_file( $path ) ) {
			return new WP_Error( 'puck_zip_missing', 'Downloaded package could not be found.' );
		}

		$zip = new ZipArchive();
		if ( true !== $zip->open( $path ) ) {
			return new WP_Error( 'puck_zip_invalid', 'Downloaded package is not a readable ZIP archive.' );
		}

		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive exposes $numFiles; the name is fixed by PHP.
		if ( $zip->numFiles > self::MAX_ENTRIES ) {
			$zip->close();
			return new WP_Error(
				'puck_zip_too_many_entries',
				sprintf( 'Package contains more than %d entries.', self::MAX_ENTRIES )
			);
		}

		$uncompressed_total = 0;

		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive exposes $numFiles; the name is fixed by PHP.
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$stat = $zip->statIndex( $i );
			if ( ! is_array( $stat ) || ! isset( $stat['name'] ) ) {
				continue;
			}

			$name = (string) $stat['name'];

			if ( ! self::is_entry_path_safe( $name ) ) {
				$zip->close();
				return new WP_Error(
					'puck_zip_unsafe_entry',
					sprintf( 'Package contains an unsafe path: %s', $name ),
					array( 'entry' => $name )
				);
			}

			if ( self::is_symlink( $zip, $i ) ) {
				$zip->close();
				return new WP_Error(
					'puck_zip_symlink',
					sprintf( 'Package contains a symlink entry: %s', $name ),
					array( 'entry' => $name )
				);
			}

			$uncompressed_total += isset( $stat['size'] ) ? (int) $stat['size'] : 0;

			if ( $uncompressed_total > self::MAX_UNCOMPRESSED_BYTES ) {
				$zip->close();
				return new WP_Error(
					'puck_zip_too_large',
					sprintf( 'Package expands beyond %d bytes.', self::MAX_UNCOMPRESSED_BYTES )
				);
			}
		}

		$zip->close();

		return true;
	}

	/**
	 * Checks a single entry name for traversal, absolute paths, and null bytes.
	 *
	 * @param string $name Entry name from the archive.
	 * @return bool
	 */
	public static function is_entry_path_safe( $name ) {
		$name = (string) $name;

		if ( '' === $name ) {
			return true;
		}

		if ( false !== strpos( $name, "\0" ) ) {
			return false;
		}

		$normalized = str_replace( '\\', '/', $name );

		// Absolute POSIX path.
		if ( '/' === $normalized[0] ) {
			return false;
		}

		// Windows drive path (C:\ or C:/).
		if ( preg_match( '/^[A-Za-z]:\//', $normalized ) ) {
			return false;
		}

		foreach ( explode( '/', $normalized ) as $part ) {
			if ( '..' === $part ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Detects a symlink entry via its external attributes.
	 *
	 * @param ZipArchive $zip   Open archive.
	 * @param int        $index Entry index.
	 * @return bool
	 */
	private static function is_symlink( ZipArchive $zip, $index ) {
		$opsys = 0;
		$attr  = 0;

		if ( ! $zip->getExternalAttributesIndex( $index, $opsys, $attr ) ) {
			return false;
		}

		return 0120000 === ( ( $attr >> 16 ) & 0170000 );
	}
}
