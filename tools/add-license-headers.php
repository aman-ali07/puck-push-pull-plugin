<?php
/**
 * Adds the GPLv2 per-file license header to every shipped PHP file.
 *
 * One-shot maintenance script, not part of the plugin or its test suite. It
 * exists because release gate item 3 of DEC-004 requires consistent per-file
 * headers across ~40 files, and hand-editing that many files guarantees at
 * least one will be missed or malformed.
 *
 * The header is inserted immediately before the existing `@package` tag inside
 * the file docblock, so the docblock stays a docblock and PHPCS keeps seeing a
 * single file comment.
 *
 * Idempotent: a file already carrying a license header is skipped, so running
 * it twice is harmless.
 *
 * @package Puck_Push_Pull
 */

$puck_license_root = dirname( __DIR__ );

$puck_license_files = array_merge(
	array( 'puck-push-pull.php', 'uninstall.php', 'index.php' ),
	glob( $puck_license_root . '/includes/*.php' ),
	glob( $puck_license_root . '/providers/*.php' )
);

$puck_license_changed = 0;
$puck_license_skipped = 0;

foreach ( $puck_license_files as $puck_license_file ) {
	$path = is_string( $puck_license_file ) && '' !== $puck_license_file && file_exists( $puck_license_file )
		? $puck_license_file
		: $puck_license_root . '/' . $puck_license_file;

	if ( ! file_exists( $path ) ) {
		continue;
	}

	$source = file_get_contents( $path );

	if ( false === $source ) {
		echo "READ FAIL {$path}\n";
		continue;
	}

	if ( preg_match( '/GNU General Public License/i', $source ) ) {
		++$puck_license_skipped;
		continue;
	}

	// The header goes before `@package`, inside the file docblock.
	if ( ! preg_match( '/^ \* @package /m', $source ) ) {
		echo "NO @package {$path}\n";
		continue;
	}

	$license = " *\n"
		. " * This file is part of Puck Push & Pull.\n"
		. " *\n"
		. " * Puck Push & Pull is free software: you can redistribute it and/or modify\n"
		. " * it under the terms of the GNU General Public License as published by\n"
		. " * the Free Software Foundation, either version 2 of the License, or\n"
		. " * (at your option) any later version.\n"
		. " *\n"
		. " * Puck Push & Pull is distributed in the hope that it will be useful,\n"
		. " * but WITHOUT ANY WARRANTY; without even the implied warranty of\n"
		. " * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the\n"
		. " * GNU General Public License for more details.\n"
		. " *\n"
		. " * You should have received a copy of the GNU General Public License\n"
		. " * along with Puck Push & Pull. If not, see <https://www.gnu.org/licenses/>.\n"
		. " *\n";

	$updated = preg_replace( '/^ \* @package /m', $license . ' * @package ', $source, 1, $count );

	if ( 1 !== $count || ! is_string( $updated ) ) {
		echo "PATCH FAIL {$path}\n";
		continue;
	}

	if ( false === file_put_contents( $path, $updated ) ) {
		echo "WRITE FAIL {$path}\n";
		continue;
	}

	++$puck_license_changed;
}

printf( "updated %d, already had a header %d\n", $puck_license_changed, $puck_license_skipped );
