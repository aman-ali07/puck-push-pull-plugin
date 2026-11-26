<?php
/**
 * Unit tests for Puck_Push_Manager.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Unit;

use Brain\Monkey\Functions;
use Puck\Tests\Support\FakeProvider;
use Puck\Tests\Support\WpdbStub;
use Puck\Tests\TestCase;

final class PushManagerTest extends TestCase {

	/** @var string */
	private $tmp_dir;

	/** @var WpdbStub */
	private $wpdb;

	/** @var \Puck_Git_Provider_Interface|null Driver registered before the test replaced it. */
	private $original_provider;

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
		Functions\when( 'trailingslashit' )->alias(
			static function ( $value ) {
				return rtrim( (string) $value, '/\\' ) . '/';
			}
		);
		Functions\when( 'delete_transient' )->justReturn( true );

		$this->tmp_dir = sys_get_temp_dir() . '/puck-push-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->tmp_dir, 0777, true );

		$this->status_writes = new \ArrayObject();
	}

	protected function tearDown(): void {
		if ( null !== $this->original_provider ) {
			$this->register_provider( $this->original_provider );
			$this->original_provider = null;
		}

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
	 * A push whose manifest write fails leaves the baseline describing the old
	 * tree. Reporting success and advancing the revisions would make the next
	 * scheduled push commit the same files again, forever.
	 */
	public function test_a_failed_manifest_write_is_not_reported_as_a_successful_push(): void {
		file_put_contents( $this->tmp_dir . '/style.css', "/* Theme Name: Demo */\n" );

		$provider = new FakeProvider();
		$this->use_provider( $provider );
		$registry = new \ArrayObject();

		\Puck_Plugin::instance();

		$scanner = new class() extends \Puck_Manifest_Scanner {
			/**
			 * Simulates a database failure while saving the baseline.
			 *
			 * @param string $repo_id    Repository ID (unused).
			 * @param string $commit_sha Commit SHA (unused).
			 * @param array  $files_map  File tree (unused).
			 * @return bool
			 */
			public function save_manifest( $repo_id, $commit_sha, array $files_map ) {
				return false;
			}
		};

		$push   = new \Puck_Push_Manager( $this->registry_for( $this->tmp_dir, '', '', $registry ), $scanner );
		$result = $push->execute_push( 'theme-demo', 'Manifest write fails', 'main', true );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_manifest_write_failed', $result->get_error_code() );
		$this->assertCount( 0, $registry, 'No revision state may advance while the baseline is stale.' );

		$audits = $this->wpdb->inserts;
		$this->assertSame( 'failed', $audits[ count( $audits ) - 1 ]['data']['status'] );
	}

	/**
	 * A first push of a large plugin used to put every file in one request.
	 * Providers take the whole change set in a single call, so a tree with many
	 * files could exceed the request body limit or the 35-second HTTP timeout
	 * and fail with an opaque transport error. The change set is now split into
	 * bounded commits, each labelled so the history says which part it is.
	 */
	public function test_a_large_delta_is_pushed_as_bounded_commits(): void {
		$count = \Puck_Push_Manager::MAX_FILES_PER_COMMIT * 2 + 50;

		for ( $i = 1; $i <= $count; $i++ ) {
			file_put_contents( sprintf( '%s/file-%03d.php', $this->tmp_dir, $i ), "<?php // {$i}\n" );
		}

		$provider = new FakeProvider();
		$this->use_provider( $provider );
		$registry = new \ArrayObject();

		\Puck_Plugin::instance();

		$push   = new \Puck_Push_Manager( $this->registry_for( $this->tmp_dir, '', '', $registry ), new \Puck_Manifest_Scanner() );
		$result = $push->execute_push( 'theme-demo', 'Initial import', 'main', true );

		$this->assertIsArray( $result );
		$this->assertCount( 3, $provider->pushes, 'Three calls for 250 files at 100 per commit.' );

		$sent = 0;
		foreach ( $provider->pushes as $index => $call ) {
			$this->assertLessThanOrEqual( \Puck_Push_Manager::MAX_FILES_PER_COMMIT, count( $call['files'] ) );
			$this->assertStringContainsString(
				sprintf( '(part %d/3)', $index + 1 ),
				$call['message'],
				'Each commit must say which part of the push it is, or the history cannot be read in order.'
			);
			$sent += count( $call['files'] );
		}

		$this->assertSame( $count, $sent, 'Every file must be pushed exactly once.' );

		// The recorded revision must be the head of the last commit, not the first.
		$this->assertSame(
			array(
				'remote_head' => 'sha-3',
				'pushed'      => 'sha-3',
				'deployed'    => 'sha-3',
			),
			$registry[0]
		);
		$this->assertSame( 'sha-3', file_get_contents( $this->tmp_dir . '/.gitcommit' ) );
	}

	/**
	 * The file budget alone is not enough: a few large files exceed the byte
	 * budget long before the file count. Two 4 MB files fit in one commit, the
	 * third crosses the 10 MB budget and starts the next one.
	 */
	public function test_a_batch_is_split_by_content_size(): void {
		for ( $i = 1; $i <= 3; $i++ ) {
			file_put_contents( sprintf( '%s/asset-%d.bin', $this->tmp_dir, $i ), str_repeat( 'x', 4 * 1024 * 1024 ) );
		}

		$provider = new FakeProvider();
		$this->use_provider( $provider );

		\Puck_Plugin::instance();

		$push = new \Puck_Push_Manager( $this->registry_for( $this->tmp_dir ), new \Puck_Manifest_Scanner() );
		$push->execute_push( 'theme-demo', 'Assets', 'main', true );

		$this->assertCount( 2, $provider->pushes );
		$this->assertCount( 2, $provider->pushes[0]['files'], '8 MB still fits in one commit.' );
		$this->assertCount( 1, $provider->pushes[1]['files'] );
	}

	/**
	 * A file bigger than the byte budget is pushed alone rather than dropped:
	 * the per-file refusal is 15 MB, so an 11 MB file is legal and must go out
	 * in a single-file commit instead of silently disappearing from the push.
	 */
	public function test_a_file_larger_than_the_batch_budget_is_pushed_alone(): void {
		file_put_contents( $this->tmp_dir . '/video.mp4', str_repeat( 'v', 11 * 1024 * 1024 ) );

		$provider = new FakeProvider();
		$this->use_provider( $provider );

		\Puck_Plugin::instance();

		$push = new \Puck_Push_Manager( $this->registry_for( $this->tmp_dir ), new \Puck_Manifest_Scanner() );
		$push->execute_push( 'theme-demo', 'Media', 'main', true );

		$this->assertCount( 1, $provider->pushes );
		$this->assertSame( 'video.mp4', $provider->pushes[0]['files'][0]['path'] );
		$this->assertSame(
			'Media',
			$provider->pushes[0]['message'],
			'A single commit must keep the exact message, without a part suffix.'
		);
	}

	/**
	 * A push spanning several commits is not atomic. When a later commit is
	 * rejected the earlier ones are already on the branch, so the caller must be
	 * told the push was partial and nothing local may be advanced: leaving the
	 * baseline alone is what makes the next push refuse on divergence instead of
	 * replaying creates for files that now exist remotely.
	 */
	public function test_a_failure_in_a_later_commit_reports_the_push_as_partial(): void {
		$count = \Puck_Push_Manager::MAX_FILES_PER_COMMIT * 2 + 50;

		for ( $i = 1; $i <= $count; $i++ ) {
			file_put_contents( sprintf( '%s/file-%03d.php', $this->tmp_dir, $i ), "<?php // {$i}\n" );
		}

		$provider                = new FakeProvider();
		$provider->fail_on_call  = 2;
		$provider->failure_message = 'File already exists.';
		$this->use_provider( $provider );
		$registry = new \ArrayObject();

		\Puck_Plugin::instance();

		$push   = new \Puck_Push_Manager( $this->registry_for( $this->tmp_dir, '', '', $registry ), new \Puck_Manifest_Scanner() );
		$result = $push->execute_push( 'theme-demo', 'Initial import', 'main', true );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_push_partial', $result->get_error_code() );
		$this->assertSame( 1, $result->get_error_data()['committed'] );
		$this->assertSame( 3, $result->get_error_data()['total'] );
		$this->assertSame( 'puck_provider_rejected', $result->get_error_data()['cause'] );
		$this->assertSame( 'sha-1', $result->get_error_data()['remote_head'] );

		// Nothing local advanced: no revisions recorded, no stamp written.
		$this->assertCount( 0, $registry );
		$this->assertFileDoesNotExist( $this->tmp_dir . '/.gitcommit' );

		// The failure is on record, naming the part that stopped the push.
		$this->assertCount( 1, $this->wpdb->inserts );
		$this->assertSame( 'failed', $this->wpdb->inserts[0]['data']['status'] );
		$this->assertStringContainsString( 'part 2 of 3', $this->wpdb->inserts[0]['data']['message'] );

		$messages = array_column( $this->status_writes->getArrayCopy(), 2 );
		$this->assertNotEmpty( $messages );
		$this->assertStringContainsString( 'part 2 of 3', (string) end( $messages ) );
	}

	/**
	 * A file the scanner can see but cannot read must abort the push.
	 *
	 * The scanner records an unreadable file as `HASH_ERROR`, which differs from
	 * its previous hash and so classifies it as a modification. Step 4 then read
	 * every payload file with `file_get_contents()` and never checked the return
	 * value: `false` was handed to the driver, `base64_encode(false)` produced an
	 * empty string, and the provider committed a zero-byte blob over a file the
	 * user never edited. The scanner cannot be the only guard, because the delta
	 * is what decides which paths are read.
	 */
	public function test_an_unreadable_file_aborts_the_push_instead_of_being_sent_empty(): void {
		$readable   = $this->tmp_dir . '/readable.php';
		$unreadable = $this->tmp_dir . '/unreadable.php';

		file_put_contents( $readable, "<?php // readable\n" );
		file_put_contents( $unreadable, "<?php // unreadable\n" );
		chmod( $unreadable, 0000 );

		// Running as root defeats the permission bit, so the assertion would pass
		// without exercising the guard. Skip rather than report a false green.
		if ( false !== @file_get_contents( $unreadable ) ) {
			chmod( $unreadable, 0644 );
			$this->markTestSkipped( 'Unreadable files cannot be simulated as this user (running as root?).' );
		}

		$provider = new FakeProvider();
		$this->use_provider( $provider );

		\Puck_Plugin::instance();

		$push   = new \Puck_Push_Manager( $this->registry_for( $this->tmp_dir ), new \Puck_Manifest_Scanner() );

		// The scan and the payload read both emit E_WARNING for this file; that is
		// the condition under test, not a defect to assert on.
		set_error_handler( static function () {
			return true;
		}, E_WARNING );

		try {
			$result = $push->execute_push( 'theme-demo', 'Push with an unreadable file', 'main', true );
		} finally {
			restore_error_handler();
			chmod( $unreadable, 0644 );
		}

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_file_unreadable', $result->get_error_code() );
		$this->assertContains( 'unreadable.php', $result->get_error_data()['files'] );

		$this->assertCount( 0, $provider->pushes, 'Nothing may reach the provider when a payload file cannot be read.' );
		$this->assertSame( 'failed', $this->wpdb->inserts[0]['data']['status'] );
	}

	/**
	 * Registry double factory.
	 *
	 * @param string                                                 $dir        Directory the fake repository is mapped to.
	 * @param string                                                 $status     Status the record is already in.
	 * @param string                                                 $message    Message the record already carries.
	 * @param \ArrayObject<int, array<string, string>>|null          $revisions  Optional revision log.
	 * @return \Puck_Repository_Registry
	 */
	private function registry_for( string $dir, string $status = '', string $message = '', ?\ArrayObject $revisions = null ): \Puck_Repository_Registry {
		return new class( $dir, $this->status_writes, $status, $message, $revisions ?? new \ArrayObject() ) extends \Puck_Repository_Registry {
			/** @var string */
			private $dir;

			/** @var \ArrayObject<int, array{0: string, 1: string, 2: string}> */
			private $writes;

			/** @var \ArrayObject<int, array<string, string>> */
			private $revisions;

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
			 * @param string                                                 $dir       Entity directory.
			 * @param \ArrayObject<int, array{0: string, 1: string, 2: string}> $writes    Status write log.
			 * @param string                                                 $status    Current status.
			 * @param string                                                 $message   Current status message.
			 * @param \ArrayObject<int, array<string, string>>                $revisions Revision log.
			 */
			public function __construct( $dir, $writes, $status, $message, $revisions ) {
				$this->dir       = $dir;
				$this->writes    = $writes;
				$this->revisions = $revisions;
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

			/**
			 * Records revisions instead of saving the option.
			 *
			 * @param string $id        Repository ID.
			 * @param array  $revisions Revision map.
			 * @return bool
			 */
			public function record_revisions( $id, array $revisions ) {
				$this->revisions[] = $revisions;
				return true;
			}
		};
	}

	/**
	 * Replaces the registered driver for the duration of one test.
	 *
	 * `execute_push()` resolves the driver through the plugin container, so the
	 * double has to be installed there rather than passed in.
	 *
	 * @param \Puck_Git_Provider_Interface $provider Driver to install.
	 * @return void
	 */
	private function use_provider( \Puck_Git_Provider_Interface $provider ): void {
		if ( null === $this->original_provider ) {
			$this->original_provider = puck_push_pull()->get_provider( 'github' );
		}

		$this->register_provider( $provider );
	}

	/**
	 * Writes a driver into the container's provider map.
	 *
	 * @param \Puck_Git_Provider_Interface $provider Driver to register.
	 * @return void
	 */
	private function register_provider( \Puck_Git_Provider_Interface $provider ): void {
		$container = puck_push_pull();
		$property  = new \ReflectionProperty( \Puck_Plugin::class, 'providers' );
		$property->setAccessible( true );

		$providers              = $property->getValue( $container );
		$providers['github']    = $provider;
		$property->setValue( $container, $providers );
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
