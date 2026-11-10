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

		$this->status_writes = new \ArrayObject();
	}

	protected function tearDown(): void {
		$this->remove_dir( $this->tmp_dir );
		parent::tearDown();
	}

	public function test_execute_push_rejects_files_above_the_large_file_threshold(): void {
		$file = $this->tmp_dir . '/big.bin';
		file_put_contents( $file, str_repeat( 'a', ( 15 * 1024 * 1024 ) + 1 ) );

		\Puck_Plugin::instance();

		$push   = new \Puck_Push_Manager( $this->registry_for( $this->tmp_dir ), new \Puck_Manifest_Scanner() );
		$result = $push->execute_push( 'theme-demo', 'Attempt big push', 'main', true );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_file_too_large', $result->get_error_code() );
		$this->assertContains( 'big.bin', $result->get_error_data()['files'] );

		$this->assertCount( 1, $this->wpdb->inserts );
		$this->assertSame( 'failed', $this->wpdb->inserts[0]['data']['status'] );
	}

	/**
	 * A renamed or removed theme/plugin folder makes the scan return an empty
	 * tree. Without a guard every tracked path becomes a deletion and the commit
	 * empties the remote repository, which no automated path can undo.
	 */
	public function test_execute_push_refuses_a_missing_entity_directory(): void {
		\Puck_Plugin::instance();

		$push   = new \Puck_Push_Manager( $this->registry_for( $this->tmp_dir . '/renamed-away' ), new \Puck_Manifest_Scanner() );
		$result = $push->execute_push( 'theme-demo', 'Push after rename', 'main', true );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_dir_not_found', $result->get_error_code() );
	}

	/**
	 * The same failure with the directory still present: an entity that scans as
	 * no files would delete the whole manifest in one commit.
	 */
	public function test_execute_push_refuses_to_delete_every_tracked_file(): void {
		$wpdb = new class() extends WpdbStub {
			public function get_row( $query, $output = null, $row_offset = 0 ) {
				return array( 'file_tree' => (string) json_encode( array( 'keep.php' => str_repeat( 'a', 64 ) ) ) );
			}
		};

		$GLOBALS['wpdb'] = $wpdb;

		\Puck_Plugin::instance();

		$push   = new \Puck_Push_Manager( $this->registry_for( $this->tmp_dir ), new \Puck_Manifest_Scanner() );
		$result = $push->execute_push( 'theme-demo', 'Push empty tree', 'main', true );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_push_would_empty_repository', $result->get_error_code() );
	}

	/**
	 * A guard that aborts before the provider is called must still be audited.
	 *
	 * It used to return without writing anywhere, so a repository that can never
	 * push looked exactly like one with nothing to push, and `wp puck logs` could
	 * not explain why auto-push never succeeded (ISSUE-34).
	 */
	public function test_a_structural_guard_is_written_to_the_audit_log(): void {
		\Puck_Plugin::instance();

		$registry = $this->registry_for( $this->tmp_dir . '/renamed-away' );
		$push     = new \Puck_Push_Manager( $registry, new \Puck_Manifest_Scanner() );

		$push->execute_push( 'theme-demo', 'Push after rename', 'main', true );

		$this->assertCount( 1, $this->wpdb->inserts );
		$this->assertSame( 'push', $this->wpdb->inserts[0]['data']['action'] );
		$this->assertSame( 'failed', $this->wpdb->inserts[0]['data']['status'] );
		$this->assertStringContainsString( 'Target directory does not exist', $this->wpdb->inserts[0]['data']['message'] );

		$this->assertCount( 1, $this->status_writes );
		$this->assertSame( 'error', $this->status_writes[0][1] );
	}

	/**
	 * The same reason on the next scheduled run must not add a second row.
	 *
	 * The log is read to find when an outage started and when it ended; a row per
	 * interval buries both, which is what the silence was protecting against.
	 */
	public function test_a_repeated_identical_failure_is_audited_once(): void {
		\Puck_Plugin::instance();

		$registry = $this->registry_for( $this->tmp_dir . '/renamed-away' );
		$push     = new \Puck_Push_Manager( $registry, new \Puck_Manifest_Scanner() );

		$push->execute_push( 'theme-demo', 'First scheduled run', 'main', true );
		$push->execute_push( 'theme-demo', 'Second scheduled run', 'main', true );

		$this->assertCount( 1, $this->wpdb->inserts, 'One outage, one row.' );
		$this->assertCount( 1, $this->status_writes, 'And one status write, not one per interval.' );
	}

	/**
	 * A failure that follows a success is a new outage and must be recorded.
	 */
	public function test_a_failure_after_a_success_is_audited_again(): void {
		\Puck_Plugin::instance();

		$registry = $this->registry_for( $this->tmp_dir . '/renamed-away', 'in_sync', 'Pushed 3 changes' );
		$push     = new \Puck_Push_Manager( $registry, new \Puck_Manifest_Scanner() );

		$push->execute_push( 'theme-demo', 'Push after rename', 'main', true );

		$this->assertCount( 1, $this->wpdb->inserts );
	}

	/**
	 * Status writes the registry double recorded.
	 *
	 * Kept here rather than on the anonymous class because the factory's declared
	 * return type is the real registry, so PHPStan (rightly) does not know about a
	 * property the double adds.
	 *
	 * @var \ArrayObject<int, array{0: string, 1: string, 2: string}>
	 */
	private $status_writes;

	/**
	 * Registry double factory.
	 *
	 * @param string $dir     Directory the fake repository is mapped to.
	 * @param string $status  Status the record is already in.
	 * @param string $message Message the record already carries.
	 * @return \Puck_Repository_Registry
	 */
	private function registry_for( string $dir, string $status = '', string $message = '' ): \Puck_Repository_Registry {
		return new class( $dir, $this->status_writes, $status, $message ) extends \Puck_Repository_Registry {
			/** @var string */
			private $dir;

			/** @var \ArrayObject<int, array{0: string, 1: string, 2: string}> */
			private $writes;

			/**
			 * The status the record is already in, as a previous push left it.
			 *
			 * `update_status()` mutates this, so a second call sees the record the
			 * first one wrote — which is how "log a state change, not an interval"
			 * is tested without faking it.
			 *
			 * @var array{status: string, message: string}
			 */
			private $state;

			/**
			 * @param string                                                 $dir     Entity directory.
			 * @param \ArrayObject<int, array{0: string, 1: string, 2: string}> $writes  Status write log.
			 * @param string                                                 $status  Current status.
			 * @param string                                                 $message Current status message.
			 */
			public function __construct( $dir, $writes, $status, $message ) {
				$this->dir    = $dir;
				$this->writes = $writes;
				$this->state  = array(
					'status'  => $status,
					'message' => $message,
				);
			}

			/**
			 * Records the write instead of saving the option.
			 *
			 * @param string $id      Repository ID.
			 * @param string $status  Status key.
			 * @param string $message Status message.
			 * @return void
			 */
			public function update_status( $id, $status, $message = '' ) {
				$this->writes[] = array( $id, (string) $status, (string) $message );
				$this->state    = array(
					'status'  => (string) $status,
					'message' => (string) $message,
				);
			}

			public function get( $id ) {
				return array(
					'id'             => $id,
					'type'           => 'theme',
					'slug'           => 'demo-theme',
					'name'           => 'Demo Theme',
					'provider'       => 'github',
					'branch'         => 'main',
					'last_commit_sha' => 'abc123',
					'status'         => $this->state['status'],
					'status_message' => $this->state['message'],
				);
			}

			public function get_entity_path( $repo ) {
				return $this->dir;
			}
		};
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
