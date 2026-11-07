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

	/**
	 * Clears the scripted upgrader result between tests.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['puck_test_upgrade_result'] );

		parent::tearDown();
	}

	/**
	 * Builds a registry double rooted at a real temporary directory.
	 *
	 * `get_entity_path()` is the only registry call the rollback path needs, and a
	 * real directory keeps the test honest about what the restore would touch.
	 *
	 * @param string $dir Entity directory.
	 * @return Puck_Repository_Registry
	 */
	private function registry_at( string $dir ) {
		return new class( $dir ) extends \Puck_Repository_Registry {
			/**
			 * Entity directory.
			 *
			 * @var string
			 */
			private $dir;

			/**
			 * @param string $dir Entity directory.
			 */
			public function __construct( $dir ) {
				$this->dir = $dir;
			}

			/**
			 * @param string      $slug Slug.
			 * @param string|null $type Entity type.
			 * @return array
			 */
			public function get_by_slug( $slug, $type = null ) {
				return array(
					'id'              => 'theme-' . $slug,
					'type'            => null === $type ? 'theme' : $type,
					'slug'            => $slug,
					'last_commit_sha' => 'abc123',
				);
			}

			/**
			 * @param array $repo Repository record.
			 * @return string
			 */
			public function get_entity_path( array $repo ) {
				return $this->dir;
			}
		};
	}

	/**
	 * A failed upgrade must restore the pre-deployment snapshot, not just return
	 * an error — otherwise a partial write is left live on disk.
	 */
	public function test_failed_upgrade_restores_the_pre_deployment_snapshot(): void {
		$dir = sys_get_temp_dir() . '/puck-rollback-' . uniqid();
		mkdir( $dir );

		$backup = new class() extends \Puck_Backup_Manager {
			/**
			 * Recorded restore calls.
			 *
			 * @var array<int, array{0: string, 1: string}>
			 */
			public $restored = array();

			/**
			 * @param string $slug Slug.
			 * @param string $type Entity type.
			 * @return string
			 */
			public function create_snapshot( $slug, $type = 'theme' ) {
				return '/tmp/puck-demo-theme.zip';
			}

			/**
			 * @param string $backup_zip Snapshot path.
			 * @param string $destination Target directory.
			 * @return bool
			 */
			public function restore_snapshot( $backup_zip, $destination ) {
				$this->restored[] = array( $backup_zip, $destination );

				return true;
			}
		};

		$GLOBALS['puck_test_upgrade_result'] = new \WP_Error( 'puck_download_failed', 'Download failed.' );

		$result = ( new \Puck_Silent_Upgrader( $this->registry_at( $dir ), $backup ) )->upgrade( 'demo-theme', 'theme' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_download_failed', $result->get_error_code(), 'The original error must survive the rollback unchanged.' );

		$this->assertCount( 1, $backup->restored, 'A failed deploy must restore the snapshot exactly once.' );
		$this->assertSame( '/tmp/puck-demo-theme.zip', $backup->restored[0][0] );
		$this->assertSame( $dir, $backup->restored[0][1], 'The restore must target the entity directory.' );

		$row = $this->wpdb->inserts[0]['data'];
		$this->assertSame( 'failed', $row['status'] );
		$this->assertStringContainsString( 'rolled back', $row['message'] );

		rmdir( $dir );
	}

	/**
	 * When the rollback itself fails the operator must be told to intervene; a
	 * silent failure here would leave a broken entity with no recovery point.
	 */
	public function test_failed_rollback_is_reported_as_requiring_manual_restore(): void {
		$dir = sys_get_temp_dir() . '/puck-rollback-' . uniqid();
		mkdir( $dir );

		$backup = new class() extends \Puck_Backup_Manager {
			/**
			 * @param string $slug Slug.
			 * @param string $type Entity type.
			 * @return string
			 */
			public function create_snapshot( $slug, $type = 'theme' ) {
				return '/tmp/puck-demo-theme.zip';
			}

			/**
			 * @param string $backup_zip Snapshot path.
			 * @param string $destination Target directory.
			 * @return \WP_Error
			 */
			public function restore_snapshot( $backup_zip, $destination ) {
				return new \WP_Error( 'puck_zip_open_failed', 'Could not open backup archive for restoration.' );
			}
		};

		$GLOBALS['puck_test_upgrade_result'] = new \WP_Error( 'puck_download_failed', 'Download failed.' );

		$result = ( new \Puck_Silent_Upgrader( $this->registry_at( $dir ), $backup ) )->upgrade( 'demo-theme', 'theme' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_download_failed', $result->get_error_code() );

		$row = $this->wpdb->inserts[0]['data'];
		$this->assertSame( 'failed', $row['status'] );
		$this->assertStringContainsString( 'Manual restore required', $row['message'] );
		$this->assertStringContainsString( 'puck-demo-theme.zip', $row['message'], 'The operator needs to know which archive to restore from.' );

		rmdir( $dir );
	}
}
