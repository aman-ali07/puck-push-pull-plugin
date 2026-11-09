<?php
/**
 * Unit tests for Puck_Push_Manager.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Unit;

use Brain\Monkey\Functions;
use Puck\Tests\Support\WpdbStub;
use Puck\Tests\TestCase;

final class PushManagerTest extends TestCase {

	/** @var string */
	private $tmp_dir;

	/** @var WpdbStub */
	private $wpdb;

	protected function setUp(): void {
		parent::setUp();

		$this->wpdb      = new WpdbStub();
		$GLOBALS['wpdb'] = $this->wpdb;

		Functions\when( 'untrailingslashit' )->alias(
			static function ( $value ) {
				return rtrim( (string) $value, '/\\' );
			}
		);
		// Real normalization, not an identity stub: the scanner builds manifest
		// keys from this, and returnArg() hid a Windows-only defect where keys
		// kept a backslash separator and never matched the remote.
		Functions\when( 'wp_normalize_path' )->alias( 'puck_test_normalize_path' );
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_textarea_field' )->returnArg();
		// The per-target operation lock calls wp_cache_delete() around its direct SQL.
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'current_time' )->justReturn( '2026-11-06 12:00:00' );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );

		$this->tmp_dir = sys_get_temp_dir() . '/puck-push-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->tmp_dir, 0777, true );
	}

	protected function tearDown(): void {
		$this->remove_dir( $this->tmp_dir );
		parent::tearDown();
	}

	public function test_execute_push_rejects_files_above_the_large_file_threshold(): void {
		$file = $this->tmp_dir . '/big.bin';
		file_put_contents( $file, str_repeat( 'a', ( 15 * 1024 * 1024 ) + 1 ) );

		$registry = new class( $this->tmp_dir ) extends \Puck_Repository_Registry {
			/** @var string */
			private $dir;

			public function __construct( $dir ) {
				$this->dir = $dir;
			}

			public function get( $id ) {
				return array(
					'id'              => $id,
					'type'            => 'theme',
					'slug'            => 'demo-theme',
					'name'            => 'Demo Theme',
					'provider'        => 'github',
					'branch'          => 'main',
					'last_commit_sha' => 'abc123',
				);
			}

			public function get_entity_path( $repo ) {
				return $this->dir;
			}
		};

		\Puck_Plugin::instance();

		$push = new \Puck_Push_Manager( $registry, new \Puck_Manifest_Scanner() );
		$result = $push->execute_push( 'theme-demo', 'Attempt big push', 'main', true );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_file_too_large', $result->get_error_code() );
		$this->assertContains( 'big.bin', $result->get_error_data()['files'] );

		$this->assertCount( 1, $this->wpdb->inserts );
		$this->assertSame( 'failed', $this->wpdb->inserts[0]['data']['status'] );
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
