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
	 * @return array{0: Puck_Cron, 1: Puck_Update_Manager}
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

		return array( new \Puck_Cron( $registry, $manager ), $manager );
	}

	/**
	 * Both events must be scheduled, using the configured interval for the
	 * update check and daily for the log prune.
	 */
	public function test_ensure_scheduled_registers_both_events(): void {
		Functions\when( 'get_option' )->justReturn( array( 'auto_sync_interval' => 'twicedaily' ) );
		Functions\when( 'wp_get_schedule' )->justReturn( false );

		list( $cron ) = $this->scheduler();
		$cron->ensure_scheduled();

		$this->assertSame(
			array(
				array( 'twicedaily', \Puck_Cron::HOOK_CHECK_UPDATES ),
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
