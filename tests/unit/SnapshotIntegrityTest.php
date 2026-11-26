<?php
/**
 * Pre-deployment snapshot integrity tests.
 *
 * A deployment proceeds only after create_snapshot() returns a path. If a ZIP
 * entry silently fails to write, the "recovery point" is incomplete and a
 * later rollback restores a truncated tree.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Unit;

use Brain\Monkey\Functions;
use Puck\Tests\TestCase;

/**
 * Pins fail-closed behaviour while writing the recovery point.
 */
final class SnapshotIntegrityTest extends TestCase {

	/**
	 * Temporary uploads root.
	 *
	 * @var string
	 */
	private $base;

	/**
	 * In-memory option store for the backup directory token.
	 *
	 * @var array<string, mixed>
	 */
	private $options = array();

	/**
	 * Builds a real theme directory and stubs the WordPress helpers.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->base    = sys_get_temp_dir() . '/puck-snapshot-' . bin2hex( random_bytes( 4 ) );
		$this->options = array();
		mkdir( $this->base . '/themes/demo-theme', 0777, true );
		file_put_contents( $this->base . '/themes/demo-theme/style.css', "/*\nTheme Name: Demo\n*/\n" );

		Functions\when( 'wp_upload_dir' )->justReturn(
			array(
				'basedir' => $this->base,
				'baseurl' => 'https://example.test/uploads',
			)
		);
		Functions\when( 'get_theme_root' )->justReturn( $this->base . '/themes' );
		Functions\when( 'untrailingslashit' )->alias(
			static function ( $value ) {
				return rtrim( (string) $value, '/\\' );
			}
		);
		Functions\when( 'trailingslashit' )->alias(
			static function ( $value ) {
				return rtrim( (string) $value, '/\\' ) . '/';
			}
		);
		Functions\when( 'wp_normalize_path' )->alias(
			static function ( $value ) {
				return str_replace( '\\', '/', (string) $value );
			}
		);
		Functions\when( 'wp_mkdir_p' )->alias(
			static function ( $dir ) {
				return is_dir( $dir ) || mkdir( $dir, 0777, true );
			}
		);
		Functions\when( 'wp_generate_password' )->justReturn( 'abcdef' );
		Functions\when( 'get_option' )->alias(
			function ( $key, $default = false ) {
				return array_key_exists( $key, $this->options ) ? $this->options[ $key ] : $default;
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( $key, $value ) {
				$this->options[ $key ] = $value;

				return true;
			}
		);
	}

	/**
	 * Removes the temporary trees.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		$this->remove_tree( $this->base );

		parent::tearDown();
	}

	/**
	 * A failed entry write must abort the deploy, not leave a partial archive
	 * that appears to be a usable rollback point.
	 */
	public function test_a_failed_zip_entry_aborts_the_snapshot(): void {
		$manager = new class() extends \Puck_Backup_Manager {
			/**
			 * Simulates ZipArchive::addFile() returning false.
			 *
			 * @param object $zip          Archive writer (unused).
			 * @param string $path         Source file (unused).
			 * @param string $relative_path Entry name (unused).
			 * @param bool   $is_dir       Directory entry (unused).
			 * @return bool
			 */
			protected function add_snapshot_entry( $zip, $path, $relative_path, $is_dir ) {
				return false;
			}
		};

		$result = $manager->create_snapshot( 'demo-theme', 'theme' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_snapshot_write_failed', $result->get_error_code() );
		$this->assertSame( array(), glob( $this->base . '/puck-backups-*/*.zip' ), 'A partial snapshot must not be left behind.' );
	}

	/**
	 * The unchanged path still produces a usable archive.
	 */
	public function test_a_healthy_snapshot_returns_a_readable_zip(): void {
		$manager = new \Puck_Backup_Manager();

		$path = $manager->create_snapshot( 'demo-theme', 'theme' );

		$this->assertIsString( $path );
		$this->assertFileExists( $path );

		$zip = new \ZipArchive();
		$this->assertTrue( true === $zip->open( $path ) );
		$this->assertNotFalse( $zip->getFromName( 'style.css' ) );
		$zip->close();
	}

	/**
	 * Recursively removes a directory tree.
	 *
	 * @param string $path Root path.
	 * @return void
	 */
	private function remove_tree( string $path ): void {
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
}
