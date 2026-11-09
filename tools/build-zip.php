<?php
/**
 * Builds the distributable plugin zip.
 *
 * WordPress.org requires the archive to unpack into a single
 * `<slug>/` directory and to contain no development files. Building it by hand
 * is how internal documents end up in a release, so this script reads
 * `.distignore` — the same list the release gate checks — and refuses to
 * produce an archive when the gate is failing.
 *
 * Run `php tools/build-zip.php`. Output: `build/puck-push-pull-<version>.zip`.
 *
 * @package Puck_Push_Pull
 */

$puck_build_root = dirname( __DIR__ );
$puck_build_slug = 'puck-push-pull';

/*
 * Refuse to package an unpublished tree. A zip is the thing that actually
 * reaches users; producing one from a tree the gate rejects is precisely the
 * mistake the gate exists to prevent.
 */
$puck_build_gate = array();
exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $puck_build_root . '/tools/release-gate.php' ) . ' 2>&1', $puck_build_gate, $puck_build_status );

if ( 0 !== $puck_build_status ) {
	fwrite( STDERR, "Release gate failed; not building a zip.\n\n" . implode( "\n", $puck_build_gate ) . "\n" );
	exit( 1 );
}

$puck_build_source = (string) file_get_contents( $puck_build_root . '/puck-push-pull.php' );

if ( ! preg_match( "/define\(\s*'PUCK_VERSION',\s*'([^']+)'\s*\)/", $puck_build_source, $puck_build_version_match ) ) {
	fwrite( STDERR, "Could not read PUCK_VERSION.\n" );
	exit( 1 );
}

$puck_build_version = $puck_build_version_match[1];

/*
 * Patterns from .distignore, plus the build output directory itself so a second
 * run never packages the first run's zip.
 */
$puck_build_ignores = array_filter(
	array_map( 'trim', preg_split( '/\R/', (string) file_get_contents( $puck_build_root . '/.distignore' ) ) ),
	static function ( $line ) {
		return '' !== $line && '#' !== substr( $line, 0, 1 );
	}
);

$puck_build_ignores[] = 'build/';

/**
 * Tests a relative path against the ignore list.
 *
 * Directory entries end in `/` and match any path beneath them; everything else
 * matches by exact name or as a top-level entry, mirroring how the file list is
 * built (recursively, one path at a time).
 *
 * @param string $relative Path relative to the plugin root, no leading slash.
 * @param array  $ignores  Ignore patterns.
 * @return bool
 */
function puck_build_is_ignored( $relative, $ignores ) {
	foreach ( $ignores as $pattern ) {
		$bare = rtrim( $pattern, '/' );

		if ( $relative === $bare ) {
			return true;
		}

		if ( 0 === strpos( $relative, $bare . '/' ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Collects shippable files.
 *
 * @param string $root     Plugin root.
 * @param string $relative Current relative path ('' at the root).
 * @param array  $ignores  Ignore patterns.
 * @return array List of relative file paths.
 */
function puck_build_collect( $root, $relative, $ignores ) {
	$found = array();
	$path  = '' === $relative ? $root : $root . '/' . $relative;

	$entries = scandir( $path );
	if ( false === $entries ) {
		return $found;
	}

	sort( $entries );

	foreach ( $entries as $entry ) {
		if ( '.' === $entry || '..' === $entry ) {
			continue;
		}

		$child = '' === $relative ? $entry : $relative . '/' . $entry;

		if ( puck_build_is_ignored( $child, $ignores ) ) {
			continue;
		}

		if ( is_dir( $root . '/' . $child ) ) {
			$found = array_merge( $found, puck_build_collect( $root, $child, $ignores ) );
			continue;
		}

		$found[] = $child;
	}

	return $found;
}

$puck_build_files = puck_build_collect( $puck_build_root, '', $puck_build_ignores );

if ( empty( $puck_build_files ) ) {
	fwrite( STDERR, "No files to package — .distignore is probably too broad.\n" );
	exit( 1 );
}

$puck_build_dir = $puck_build_root . '/build';

if ( ! is_dir( $puck_build_dir ) && ! mkdir( $puck_build_dir, 0755, true ) && ! is_dir( $puck_build_dir ) ) {
	fwrite( STDERR, "Could not create build/.\n" );
	exit( 1 );
}

$puck_build_zip_path = $puck_build_dir . '/' . $puck_build_slug . '-' . $puck_build_version . '.zip';

if ( file_exists( $puck_build_zip_path ) && ! unlink( $puck_build_zip_path ) ) {
	fwrite( STDERR, "Could not replace an existing zip.\n" );
	exit( 1 );
}

$puck_build_zip = new ZipArchive();

if ( true !== $puck_build_zip->open( $puck_build_zip_path, ZipArchive::CREATE ) ) {
	fwrite( STDERR, "Could not create {$puck_build_zip_path}.\n" );
	exit( 1 );
}

foreach ( $puck_build_files as $puck_build_file ) {
	$puck_build_zip->addFile( $puck_build_root . '/' . $puck_build_file, $puck_build_slug . '/' . $puck_build_file );
}

/*
 * Explicit directory entries are added after the files.
 *
 * `ZipArchive::addFile()` creates no directory records at all — the archive
 * still "works" with `unzip`, which infers parents, but WordPress's
 * `unzip_file()` and WP-CLI's installer walk the entry list and fail on the
 * missing parents with "the plugin could not be found". Adding them last means
 * every directory a file declared already exists, so this cannot create a
 * directory that has no content.
 */
$puck_build_dirs = array();
foreach ( $puck_build_files as $puck_build_file ) {
	$puck_build_parts = explode( '/', $puck_build_file );

	// The final element is the file itself; everything before it is a directory.
	array_pop( $puck_build_parts );

	$puck_build_prefix = $puck_build_slug;
	foreach ( $puck_build_parts as $puck_build_part ) {
		$puck_build_prefix .= '/' . $puck_build_part;
		$puck_build_dirs[ $puck_build_prefix ] = true;
	}
}

$puck_build_dirs[ $puck_build_slug ] = true;
ksort( $puck_build_dirs );

foreach ( array_keys( $puck_build_dirs ) as $puck_build_dir_entry ) {
	$puck_build_zip->addEmptyDir( $puck_build_dir_entry );
}

$puck_build_zip->close();

printf( "Built %s\n", str_replace( $puck_build_root . '/', '', $puck_build_zip_path ) );
printf( "%d files, %.1f KB\n", count( $puck_build_files ), filesize( $puck_build_zip_path ) / 1024 );
