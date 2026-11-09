<?php
/**
 * Unit tests for Puck_Manifest_Scanner.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Unit;

use Brain\Monkey\Functions;
use Puck\Tests\TestCase;

final class ManifestScannerTest extends TestCase {

	/** @var string */
	private $tmp_dir;

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'untrailingslashit' )->alias(
			static function ( $value ) {
				return rtrim( (string) $value, '/\\' );
			}
		);
		// Not returnArg(): the scanner relies on real normalization to produce
		// forward-slash manifest keys, and an identity stub makes the suite pass
		// on Linux while Windows installs emit backslash keys that never match.
		Functions\when( 'wp_normalize_path' )->alias( 'puck_test_normalize_path' );

		$this->tmp_dir = sys_get_temp_dir() . '/puck-scanner-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->tmp_dir, 0777, true );
	}

	protected function tearDown(): void {
		$this->remove_dir( $this->tmp_dir );
		parent::tearDown();
	}

	public function test_calculate_delta_classifies_additions_modifications_and_deletions(): void {
		$scanner  = new \Puck_Manifest_Scanner();
		$current  = array(
			'a.php' => 'hash-a',
			'b.php' => 'hash-new',
		);
		$baseline = array(
			'a.php' => 'hash-a',
			'c.php' => 'hash-c',
		);

		$delta = $scanner->calculate_delta( $current, $baseline );

		$this->assertSame( array( 'b.php' ), $delta['added'] );
		$this->assertSame( array(), $delta['modified'] );
		$this->assertSame( array( 'c.php' ), $delta['deleted'] );
		$this->assertSame( 2, $delta['total_changes'] );
	}

	public function test_calculate_delta_marks_changed_hash_as_modified(): void {
		$scanner = new \Puck_Manifest_Scanner();

		$delta = $scanner->calculate_delta( array( 'a.php' => 'new' ), array( 'a.php' => 'old' ) );

		$this->assertSame( array( 'a.php' ), $delta['modified'] );
		$this->assertSame( 1, $delta['total_changes'] );
	}

	public function test_find_oversized_files_returns_only_large_file_markers(): void {
		$scanner = new \Puck_Manifest_Scanner();
		$tree    = array(
			'normal.php' => str_repeat( 'a', 64 ),
			'big.bin'    => 'LARGE_FILE:20000000',
			'also-big'   => 'LARGE_FILE:16000000',
		);

		$result = $scanner->find_oversized_files( $tree, array( 'normal.php', 'big.bin', 'missing.bin' ) );

		$this->assertSame( array( 'big.bin' ), $result );
	}

	public function test_scan_directory_is_deterministic_and_sorts_paths(): void {
		file_put_contents( $this->tmp_dir . '/b.php', 'bbb' );
		file_put_contents( $this->tmp_dir . '/a.php', 'aaa' );

		$scanner = new \Puck_Manifest_Scanner();
		$first   = $scanner->scan_directory( $this->tmp_dir );
		$second  = $scanner->scan_directory( $this->tmp_dir );

		$this->assertSame( $first, $second );
		$this->assertSame( array( 'a.php', 'b.php' ), array_keys( $first ) );
		$this->assertSame( hash_file( 'sha256', $this->tmp_dir . '/a.php' ), $first['a.php'] );
	}

	public function test_is_ignored_matches_directory_components(): void {
		$scanner = new \Puck_Manifest_Scanner();

		$this->assertTrue( $scanner->is_ignored( 'node_modules/pkg/index.js', array( 'node_modules' ) ) );
		$this->assertFalse( $scanner->is_ignored( 'includes/class-puck-plugin.php', array( 'node_modules' ) ) );
	}

	private function remove_dir( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}

		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \RecursiveDirectoryIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $items as $item ) {
			if ( $item->isDir() ) {
				rmdir( $item->getPathname() );
			} else {
				unlink( $item->getPathname() );
			}
		}

		rmdir( $dir );
	}
}
