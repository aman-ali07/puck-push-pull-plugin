<?php
/**
 * Scheduled maintenance tests.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Unit;

use Brain\Monkey\Functions;
use Puck\Tests\Support\WpdbStub;
use Puck\Tests\TestCase;

/**
 * Pins the cron wiring that previously existed only as a hook name.
 */
final class CronTest extends TestCase {

	/**
	 * Database double, needed for the audit-log prune path.
	 *
	 * @var WpdbStub
	 */
	private $wpdb;

	/**
	 * Records `wp_schedule_event()` calls.
	 *
	 * @var array<int, array{0: string, 1: string}>
	 */
	private $scheduled = array();

	/**
	 * Records `wp_clear_scheduled_hook()` calls.
	 *
	 * @var array<int, string>
	 */
	private $cleared = array();

	/**
	 * Sets up the doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->wpdb      = new WpdbStub();
		$GLOBALS['wpdb'] = $this->wpdb;

		$this->scheduled = array();
		$this->cleared   = array();

		Functions\when( 'wp_schedule_event' )->alias(
			function ( $timestamp, $recurrence, $hook ) {
				$this->scheduled[] = array( $recurrence, $hook );

				return true;
			}
		);

		Functions\when( 'wp_clear_scheduled_hook' )->alias(
			function ( $hook ) {
				$this->cleared[] = $hook;

				return true;
			}
		);
	}

	/**
	 * Builds the scheduler with doubles.
	 *
	 * @param array $repos Repositories returned by the registry.
	 * @return array{0: Puck_Cron, 1: Puck_Update_Manager, 2: Puck_Push_Manager, 3: Puck_Repository_Registry}
	 */
	private function scheduler( array $repos = array() ) {
		$registry = new class( $repos ) extends \Puck_Repository_Registry {
			/**
			 * Scripted repositories.
			 *
			 * @var array
			 */
			private $repos;

			/**
			 * Status updates recorded by update_status().
			 *
			 * @var array<int, array{0: string, 1: string, 2: string}>
			 */
			public $statuses = array();

			/**
			 * @param array $repos Repositories.
			 */
			public function __construct( $repos ) {
				$this->repos = $repos;
			}

			/**
			 * @return array
			 */
			public function get_all() {
				return $this->repos;
			}

			/**
			 * @param string $id      Repository ID.
			 * @param string $status  Status key.
			 * @param string $message Status message.
			 * @return void
			 */
			public function update_status( $id, $status, $message = '' ) {
				$this->statuses[] = array( $id, $status, $message );
			}
		};

		$manager = new class() extends \Puck_Update_Manager {
			/**
			 * Slugs passed to check_entity_update().
			 *
			 * @var array<int, string>
			 */
			public $checked = array();

			/**
			 * No parent construction needed.
			 */
			public function __construct() {}

			/**
			 * @param array $repo Repository record.
			 * @return null
			 */
			public function check_entity_update( array $repo ) {
				$this->checked[] = $repo['id'];

				return null;
			}
		};

		$pusher = new class() extends \Puck_Push_Manager {
			/**
			 * Result returned by get_diff().
			 *
			 * @var array|\WP_Error
			 */
			public $diff = array();

			/**
			 * Calls made to execute_push().
			 *
			 * @var array<int, array>
			 */
			public $pushed = array();

			/**
			 * Result returned by execute_push().
			 *
			 * @var array|\WP_Error
			 */
			public $push_result = array();

			/**
			 * No parent construction needed.
			 */
			public function __construct() {}

			/**
			 * @param string $repo_id Repository ID.
			 * @return array|\WP_Error
			 */
			public function get_diff( $repo_id ) {
				return $this->diff;
			}

			/**
			 * @param string $repo_id Repository ID.
			 * @param string $message Commit message.
			 * @param string $branch  Target branch.
			 * @param bool   $force      Bypass divergence check.
			 * @param array  $only_paths Optional paths to restrict the push to.
			 * @return array|\WP_Error
			 */
			public function execute_push( $repo_id, $message, $branch = '', $force = false, array $only_paths = array() ) {
				$this->pushed[] = array( $repo_id, $message, $branch, $force, $only_paths );

				return $this->push_result;
			}
		};

		return array( new \Puck_Cron( $registry, $manager, $pusher ), $manager, $pusher, $registry );
	}

	/**
	 * All periodic events must be scheduled, using the configured interval for
	 * the update check and auto-push, and daily for the log prune.
	 */
	public function test_ensure_scheduled_registers_both_events(): void {
		Functions\when( 'get_option' )->justReturn( array( 'auto_sync_interval' => 'twicedaily' ) );
		Functions\when( 'wp_get_schedule' )->justReturn( false );

		list( $cron ) = $this->scheduler();
		$cron->ensure_scheduled();

		$this->assertSame(
			array(
				array( 'twicedaily', \Puck_Cron::HOOK_CHECK_UPDATES ),
				array( 'twicedaily', \Puck_Cron::HOOK_AUTO_PUSH ),
				array( 'daily', \Puck_Cron::HOOK_PRUNE_LOGS ),
			),
			$this->scheduled
		);
	}

	/**
	 * An existing correct schedule must not be churned on every request.
	 */
	public function test_ensure_scheduled_is_idempotent_when_already_scheduled(): void {
		Functions\when( 'get_option' )->justReturn( array( 'auto_sync_interval' => 'hourly' ) );
		Functions\when( 'wp_get_schedule' )->justReturn( 'hourly' );

		list( $cron ) = $this->scheduler();
		$cron->ensure_scheduled();

		$this->assertSame( array(), $this->scheduled, 'Nothing should be scheduled when the schedule is already correct.' );
		$this->assertSame( array(), $this->cleared, 'Nothing should be cleared when the schedule is already correct.' );
	}

	/**
	 * Changing `auto_sync_interval` must take effect without deactivating, which
	 * is the whole point of asserting the schedule on every request.
	 */
	public function test_changed_interval_reschedules_the_update_check(): void {
		Functions\when( 'get_option' )->justReturn( array( 'auto_sync_interval' => 'daily' ) );
		Functions\when( 'wp_get_schedule' )->alias(
			static function ( $hook ) {
				return \Puck_Cron::HOOK_CHECK_UPDATES === $hook ? 'hourly' : 'daily';
			}
		);

		list( $cron ) = $this->scheduler();
		$cron->ensure_scheduled();

		$this->assertSame( array( \Puck_Cron::HOOK_CHECK_UPDATES ), $this->cleared );
		$this->assertSame( array( array( 'daily', \Puck_Cron::HOOK_CHECK_UPDATES ) ), $this->scheduled );
	}

	/**
	 * An unrecognised interval must not be handed to WP-Cron: it would register a
	 * recurrence that never resolves, so the job would silently never run.
	 */
	public function test_unknown_interval_falls_back_to_hourly(): void {
		Functions\when( 'get_option' )->justReturn( array( 'auto_sync_interval' => 'every_second' ) );
		Functions\when( 'wp_get_schedule' )->justReturn( false );

		list( $cron ) = $this->scheduler();
		$cron->ensure_scheduled();

		$this->assertSame( 'hourly', $cron->get_interval() );
		$this->assertSame( 'hourly', $this->scheduled[0][0] );
	}

	/**
	 * The update check must cover every tracked repository and skip malformed
	 * records rather than aborting the whole run.
	 */
	public function test_check_updates_visits_every_repository(): void {
		list( $cron, $manager ) = $this->scheduler(
			array(
				array( 'id' => 'theme-one' ),
				'not-a-repo',
				array( 'slug' => 'missing-id' ),
				array( 'id' => 'plugin-two' ),
			)
		);

		$cron->handle_check_updates();

		$this->assertSame( array( 'theme-one', 'plugin-two' ), $manager->checked );
	}

	/**
	 * Auto-push is opt-in: a repository without the flag must never be pushed.
	 */
	public function test_auto_push_is_never_run_for_a_repository_that_did_not_opt_in(): void {
		Functions\when( 'get_option' )->justReturn( array() );

		list( $cron, , $pusher ) = $this->scheduler( array( array( 'id' => 'theme-one' ) ) );
		$pusher->diff            = array( 'total_changes' => 2 );

		$cron->handle_auto_push();

		$this->assertSame( array(), $pusher->pushed );
	}

	/**
	 * An opted-in repository with local changes is pushed once, with the
	 * auto-sync message, and without forcing or overriding the branch.
	 */
	public function test_auto_push_pushes_an_opted_in_repository_with_changes(): void {
		Functions\when( 'get_option' )->justReturn( array() );

		list( $cron, , $pusher ) = $this->scheduler( array( array( 'id' => 'theme-one', 'auto_push' => true ) ) );
		$pusher->diff            = array( 'total_changes' => 3 );

		$cron->handle_auto_push();

		$this->assertCount( 1, $pusher->pushed );
		$this->assertSame( 'theme-one', $pusher->pushed[0][0] );
		$this->assertStringStartsWith( 'Puck auto-sync:', $pusher->pushed[0][1] );
		$this->assertSame( '', $pusher->pushed[0][2], 'Auto-push must use the repository branch.' );
		$this->assertFalse( $pusher->pushed[0][3], 'Auto-push must never force.' );
	}

	/**
	 * Nothing changed locally means nothing to push.
	 */
	public function test_auto_push_skips_an_opted_in_repository_with_no_changes(): void {
		Functions\when( 'get_option' )->justReturn( array() );

		list( $cron, , $pusher ) = $this->scheduler( array( array( 'id' => 'theme-one', 'auto_push' => true ) ) );
		$pusher->diff            = array( 'total_changes' => 0 );

		$cron->handle_auto_push();

		$this->assertSame( array(), $pusher->pushed );
	}

	/**
	 * A deploy already queued for a repository wins; auto-push must yield to it
	 * rather than racing the same target directory.
	 */
	public function test_auto_push_yields_to_an_in_flight_deploy(): void {
		Functions\when( 'get_option' )->justReturn(
			array(
				'theme-one' => array( 'status' => \Puck_Deploy_Queue::STATUS_PENDING ),
			)
		);

		list( $cron, , $pusher ) = $this->scheduler( array( array( 'id' => 'theme-one', 'auto_push' => true ) ) );
		$pusher->diff            = array( 'total_changes' => 2 );

		$cron->handle_auto_push();

		$this->assertSame( array(), $pusher->pushed );
	}

	/**
	 * A scheduled push that cannot make progress must be visible — but the push
	 * manager is the one that records it.
	 *
	 * Divergence, a missing directory and an empty tree used to return WP_Error
	 * with no audit row, and `handle_auto_push()` patched over that by writing a
	 * status the log never saw (ISSUE-34). The record now happens where the
	 * failure happens, once per distinct reason, so the scheduler must not write a
	 * second, differently-worded status that the dedupe would read as a new one.
	 */
	public function test_auto_push_leaves_failure_recording_to_the_push_manager(): void {
		Functions\when( 'get_option' )->justReturn( array() );

		list( $cron, , $pusher, $registry ) = $this->scheduler( array( array( 'id' => 'theme-one', 'auto_push' => true ) ) );
		$pusher->diff        = array( 'total_changes' => 1 );
		$pusher->push_result = new \WP_Error( 'puck_divergence_conflict', 'Remote branch has newer commits.' );

		$cron->handle_auto_push();

		$this->assertCount( 1, $pusher->pushed, 'The push must still be attempted.' );
		$this->assertSame( array(), $registry->statuses, 'The push manager owns the recorded state.' );
	}

	/**
	 * "Nothing left to push" is a normal race, not a failure worth flagging.
	 */
	public function test_auto_push_does_not_flag_no_changes_as_an_error(): void {
		Functions\when( 'get_option' )->justReturn( array() );

		list( $cron, , $pusher, $registry ) = $this->scheduler( array( array( 'id' => 'theme-one', 'auto_push' => true ) ) );
		$pusher->diff        = array( 'total_changes' => 1 );
		$pusher->push_result = new \WP_Error( 'puck_no_changes', 'No local file changes detected to commit.' );

		$cron->handle_auto_push();

		$this->assertSame( array(), $registry->statuses );
	}

	/**
	 * The prune handler must reach the audit table with the retention window.
	 */
	public function test_prune_handler_trims_the_audit_log(): void {
		list( $cron ) = $this->scheduler();
		$cron->handle_prune_logs();

		$this->assertSame( 30, \Puck_Cron::LOG_RETENTION_DAYS );
		$this->assertCount( 1, $this->wpdb->queries );
		$this->assertStringContainsString( 'DELETE FROM wp_puck_logs', $this->wpdb->queries[0] );
		$this->assertStringContainsString( 'created_at <', $this->wpdb->queries[0] );
	}
}
