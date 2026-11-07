<?php
/**
 * Unit tests for Puck_Silent_Upgrader.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Unit;

use Brain\Monkey\Functions;
use Puck\Tests\Support\WpdbStub;
use Puck\Tests\TestCase;

final class SilentUpgraderTest extends TestCase {

	/** @var WpdbStub */
	private $wpdb;

	protected function setUp(): void {
		parent::setUp();

		$this->wpdb      = new WpdbStub();
		$GLOBALS['wpdb'] = $this->wpdb;

		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_textarea_field' )->returnArg();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'current_time' )->justReturn( '2026-11-06 12:00:00' );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
	}

	public function test_upgrade_aborts_with_error_when_backup_fails(): void {
		$registry = new class() extends \Puck_Repository_Registry {
			public function get_by_slug( $slug, $type = null ) {
				return array(
					'id'              => 'theme-' . $slug,
					'type'            => null === $type ? 'theme' : $type,
					'slug'            => $slug,
					'last_commit_sha' => 'abc123',
				);
			}
		};

		$backup = new class() extends \Puck_Backup_Manager {
			public function create_snapshot( $slug, $type = 'theme' ) {
				return new \WP_Error( 'puck_no_ziparchive', 'ZipArchive extension is missing.' );
			}
		};

		$upgrader = new \Puck_Silent_Upgrader( $registry, $backup );
		$result   = $upgrader->upgrade( 'demo-theme', 'theme' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_backup_failed', $result->get_error_code() );
		$this->assertStringContainsString( 'ZipArchive extension is missing.', $result->get_error_message() );
		$this->assertSame( 'puck_no_ziparchive', $result->get_error_data()['backup_error'] );

		$this->assertCount( 1, $this->wpdb->inserts );
		$row = $this->wpdb->inserts[0]['data'];
		$this->assertSame( 'failed', $row['status'] );
		$this->assertStringContainsString( 'Deployment aborted', $row['message'] );
	}
}
