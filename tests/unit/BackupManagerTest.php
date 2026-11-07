<?php
/**
 * Backup manager restoration tests.
 *
 * These run against the real filesystem and real zip archives rather than
 * mocks, because the property under test is the state of the tree after a
 * restore — something a mock cannot express.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Unit;

use Brain\Monkey\Functions;
use Puck\Tests\TestCase;
use ZipArchive;

/**
 * Pins exact-state restoration.
 */
final class BackupManagerTest extends TestCase {

	/**
	 * Stubs the WordPress helpers the restore path calls.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'untrailingslashit' )->alias(
			static function ( $value ) {
				return rtrim( (string) $value, '/\\' );
			}
		);

		Functions\when( 'wp_mkdir_p' )->alias(
			static function ( $dir ) {
				return is_dir( $dir ) || mkdir( $dir, 0777, true );
			}
		);
	}

	/**
	 * Builds a zip archive from a path => contents map.
	 *
	 * @param string                $path    Archive path.
	 * @param array<string, string> $entries Entry name => contents.
	 * @return void
	 */
	private function make_zip( string $path, array $entries ): void {
		$zip = new ZipArchive();
		$this->assertTrue( $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) );

		foreach ( $entries as $name => $content ) {
			$zip->addFromString( $name, $content );
		}

		$zip->close();
	}

	/**
	 * Recursively removes a directory tree.
	 *
	 * @param string $path Directory.
	 * @return void
	 */
	private function delete_tree( string $path ): void {
		if ( ! is_dir( $path ) ) {
			return;
		}

		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $path, \RecursiveDirectoryIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $items as $item ) {
			$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
		}

		rmdir( $path );
	}

	/**
	 * Restoration must reproduce the snapshot exactly: files the failed deploy
	 * added are removed, overwritten files come back, and no staging or backup
	 * trees are left behind.
	 */
	public function test_restore_replaces_the_target_with_exact_snapshot_state(): void {
		$base   = sys_get_temp_dir() . '/puck-restore-' . uniqid();
		$target = $base . '/demo-theme';

		mkdir( $base, 0777, true );
		mkdir( $target . '/inc', 0777, true );

		file_put_contents( $target . '/style.css', 'BROKEN BY FAILED DEPLOY' );
		file_put_contents( $target . '/inc/extra.php', '<?php // added by the failed deploy' );
		file_put_contents( $target . '/leftover.php', '<?php // never existed in the snapshot' );

		$zip_path = $base . '/snapshot.zip';
		$this->make_zip(
			$zip_path,
			array(
				'style.css'   => 'ORIGINAL',
				'inc/dep.php' => '<?php // original dependency',
			)
		);

		$result = ( new \Puck_Backup_Manager() )->restore_snapshot( $zip_path, $target );

		$this->assertTrue( $result, 'A valid snapshot must restore successfully.' );
		$this->assertSame( 'ORIGINAL', file_get_contents( $target . '/style.css' ) );
		$this->assertFileExists( $target . '/inc/dep.php' );

		$this->assertFileDoesNotExist( $target . '/leftover.php', 'A file absent from the snapshot must not survive the restore.' );
		$this->assertFileDoesNotExist( $target . '/inc/extra.php', 'Files added by the failed deploy must be removed.' );

		$this->assertDirectoryDoesNotExist( $target . '.puck-restore', 'The staging tree must be cleaned up.' );
		$this->assertDirectoryDoesNotExist( $target . '.puck-prev', 'The previous tree must be cleaned up.' );

		$this->delete_tree( $base );
	}

	/**
	 * A destination that does not exist yet must be created, so restoring into a
	 * freshly wiped directory still works.
	 */
	public function test_restore_creates_a_missing_destination(): void {
		$base = sys_get_temp_dir() . '/puck-restore-' . uniqid();
		mkdir( $base, 0777, true );

		$zip_path = $base . '/snapshot.zip';
		$this->make_zip( $zip_path, array( 'style.css' => 'ORIGINAL' ) );

		$target = $base . '/new-theme';

		$result = ( new \Puck_Backup_Manager() )->restore_snapshot( $zip_path, $target );

		$this->assertTrue( $result );
		$this->assertSame( 'ORIGINAL', file_get_contents( $target . '/style.css' ) );

		$this->delete_tree( $base );
	}

	/**
	 * A missing archive must fail before anything on disk is touched.
	 */
	public function test_restore_reports_a_missing_archive(): void {
		$base = sys_get_temp_dir() . '/puck-restore-' . uniqid();
		mkdir( $base, 0777, true );

		$result = ( new \Puck_Backup_Manager() )->restore_snapshot( $base . '/absent.zip', $base . '/demo-theme' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_backup_missing', $result->get_error_code() );
		$this->assertDirectoryDoesNotExist( $base . '/demo-theme' );

		$this->delete_tree( $base );
	}
}
