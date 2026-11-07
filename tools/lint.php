<?php
/**
 * Cross-platform PHP syntax linter.
 *
 * Runs `php -l` over every PHP file in the repository without relying on
 * POSIX tools (`find`, `xargs`) or shell quoting, so the same command works
 * on Linux, macOS, and Windows.
 *
 * Usage: composer lint   (or: php tools/lint.php)
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

$root = dirname( __DIR__ );

$skip_directories = array(
	'.git',
	'.idea',
	'.phpunit.cache',
	'.serena',
	'.vscode',
	'build',
	'node_modules',
	'vendor',
);

$directory_iterator = new RecursiveDirectoryIterator(
	$root,
	FilesystemIterator::SKIP_DOTS
);

$filtered_iterator = new RecursiveCallbackFilterIterator(
	$directory_iterator,
	static function ( SplFileInfo $file ) use ( $skip_directories ) {
		if ( ! $file->isDir() ) {
			return true;
		}

		return ! in_array( $file->getFilename(), $skip_directories, true );
	}
);

$iterator = new RecursiveIteratorIterator( $filtered_iterator );

$files = array();
foreach ( $iterator as $file ) {
	if ( $file->isFile() && 'php' === strtolower( $file->getExtension() ) ) {
		$files[] = $file->getPathname();
	}
}

sort( $files );

$failures = 0;

foreach ( $files as $file ) {
	$descriptors = array(
		1 => array( 'pipe', 'w' ),
		2 => array( 'pipe', 'w' ),
	);

	// Array commands bypass the shell, so paths with spaces or backslashes
	// behave the same on every platform.
	$process = proc_open( array( PHP_BINARY, '-l', $file ), $descriptors, $pipes, $root );

	if ( ! is_resource( $process ) ) {
		fwrite( STDERR, sprintf( "Could not start PHP to lint %s\n", $file ) );
		$failures++;
		continue;
	}

	$stdout = stream_get_contents( $pipes[1] );
	$stderr = stream_get_contents( $pipes[2] );

	fclose( $pipes[1] );
	fclose( $pipes[2] );

	$exit_code = proc_close( $process );

	if ( 0 !== $exit_code ) {
		fwrite( STDERR, $stdout . $stderr );
		$failures++;
	}
}

if ( 0 === $failures ) {
	printf( "Linted %d PHP file(s): no syntax errors.\n", count( $files ) );
	exit( 0 );
}

fprintf( STDERR, "Linted %d PHP file(s): %d failed.\n", count( $files ), $failures );
exit( 1 );
