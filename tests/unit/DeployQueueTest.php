<?php
/**
 * Unit tests for the background deploy queue.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Unit;

use Brain\Monkey\Functions;
use Puck\Tests\TestCase;

final class DeployQueueTest extends TestCase {

	/**
	 * Option store backing get_option()/update_option().
	 *
	 * @var array
	 */
	private $options = array();

	/**
	 * Scheduled events, keyed by "hook|args".
	 *
	 * @var array<string, int>
	 */
	private $scheduled = array();

	/**
	 * Repository returned by the registry double.
	 *
	 * @var array|null
	 */
	private $repo = array(
		'id'   => 'theme-demo-theme',
		'slug' => 'demo-theme',
		'type' => 'theme',
	);

	/**
	 * Result the upgrader double returns.
	 *
	 * @var mixed
	 */
	private $upgrade_result = true;

	/**
	 * How many times the upgrader was called.
	 *
	 * @var int
	 */
	private $upgrade_calls = 0;

	protected function setUp(): void {
		parent::setUp();

		$this->options        = array();
		$this->scheduled      = array();
		$this->repo           = array(
			'id'   => 'theme-demo-theme',
			'slug' => 'demo-theme',
			'type' => 'theme',
		);
		$this->upgrade_result = true;
		$this->upgrade_calls  = 0;

		Functions\when( 'get_option' )->alias(
			function ( $name, $default = false ) {
				return array_key_exists( $name, $this->options ) ? $this->options[ $name ] : $default;
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) {
				$this->options[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'wp_next_scheduled' )->alias(
			function ( $hook, $args = array() ) {
				$key = $hook . '|' . wp_json_encode( $args );
				return isset( $this->scheduled[ $key ] ) ? $this->scheduled[ $key ] : false;
			}
		);
		Functions\when( 'wp_schedule_single_event' )->alias(
			function ( $timestamp, $hook, $args = array() ) {
				$this->scheduled[ $hook . '|' . wp_json_encode( $args ) ] = $timestamp;
				return true;
			}
		);
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_textarea_field' )->returnArg();
		Functions\when( 'current_time' )->justReturn( '2026-11-09 12:00:00' );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
	}

	/**
	 * Builds a queue whose collaborators are doubles.
	 *
	 * @return \Puck_Deploy_Queue
	 */
	private function queue(): \Puck_Deploy_Queue {
		$registry = new class( $this ) extends \Puck_Repository_Registry {
			/** @var DeployQueueTest */
			private $test;

			public function __construct( $test ) {
				$this->test = $test;
			}

			public function get( $id ) {
				$repo = $this->test->repo();
				return ( $repo && $repo['id'] === $id ) ? $repo : null;
			}
		};

		$upgrader = new class( $this ) extends \Puck_Silent_Upgrader {
			/** @var DeployQueueTest */
			private $test;

			public function __construct( $test ) {
				$this->test = $test;
			}

			public function upgrade( $slug, $type = 'plugin' ) {
				return $this->test->record_upgrade( $slug, $type );
			}
		};

		return new \Puck_Deploy_Queue( $registry, $upgrader );
	}

	/**
	 * Exposes the repository double.
	 *
	 * @return array|null
	 */
	public function repo() {
		return $this->repo;
	}

	/**
	 * Exposes the upgrader double.
	 *
	 * @param string $slug Slug.
	 * @param string $type Entity type.
	 * @return mixed
	 */
	public function record_upgrade( $slug, $type ) {
		++$this->upgrade_calls;
		return $this->upgrade_result;
	}

	public function test_an_accepted_delivery_is_queued_and_scheduled(): void {
		$job = $this->queue()->enqueue( 'theme-demo-theme', 'sha111', 'webhook' );

		$this->assertSame( \Puck_Deploy_Queue::STATUS_PENDING, $job['status'] );
		$this->assertSame( 'sha111', $job['target_sha'] );
		$this->assertCount( 1, $this->scheduled, 'The job must be scheduled, or it would never run.' );
		$this->assertSame( 0, $this->upgrade_calls, 'Queueing must not deploy inside the request.' );
	}

	public function test_a_second_delivery_coalesces_onto_the_pending_job(): void {
		$queue = $this->queue();
		$queue->enqueue( 'theme-demo-theme', 'sha111', 'webhook' );
		$job = $queue->enqueue( 'theme-demo-theme', 'sha222', 'webhook' );

		$this->assertSame( 'sha222', $job['target_sha'], 'The newest reported head is the one worth deploying.' );
		$this->assertCount( 1, $this->scheduled, 'A burst of pushes must not queue a run per push.' );
	}

	public function test_the_worker_deploys_and_records_completion(): void {
		$queue = $this->queue();
		$queue->enqueue( 'theme-demo-theme', 'sha111', 'webhook' );
		$queue->handle_run( 'theme-demo-theme' );

		$job = $queue->get( 'theme-demo-theme' );

		$this->assertSame( 1, $this->upgrade_calls );
		$this->assertSame( \Puck_Deploy_Queue::STATUS_COMPLETED, $job['status'] );
		$this->assertSame( '', $job['error'] );
	}

	public function test_a_failed_upgrade_records_the_reason(): void {
		$this->upgrade_result = new \WP_Error( 'puck_deploy_unhealthy', 'The package has no top-level PHP file.' );

		$queue = $this->queue();
		$queue->enqueue( 'theme-demo-theme', 'sha111', 'webhook' );
		$queue->handle_run( 'theme-demo-theme' );

		$job = $queue->get( 'theme-demo-theme' );

		$this->assertSame( \Puck_Deploy_Queue::STATUS_FAILED, $job['status'] );
		$this->assertStringContainsString( 'no top-level PHP file', $job['error'] );
	}

	public function test_contention_requeues_the_job_instead_of_failing_it(): void {
		$this->upgrade_result = new \WP_Error( 'puck_operation_locked', 'Another sync operation is already running.' );

		$queue = $this->queue();
		$queue->enqueue( 'theme-demo-theme', 'sha111', 'webhook' );
		$queue->handle_run( 'theme-demo-theme' );

		$job = $queue->get( 'theme-demo-theme' );

		$this->assertSame( \Puck_Deploy_Queue::STATUS_PENDING, $job['status'], 'A deploy that never ran is not a failed deploy.' );
		$this->assertSame( 1, $job['attempts'] );
		$this->assertSame( '', $job['error'] );
	}

	public function test_a_lock_that_never_releases_eventually_fails_the_job(): void {
		$this->upgrade_result = new \WP_Error( 'puck_operation_locked', 'Another sync operation is already running.' );

		$queue = $this->queue();
		$queue->enqueue( 'theme-demo-theme', 'sha111', 'webhook' );

		for ( $i = 0; $i < \Puck_Deploy_Queue::MAX_ATTEMPTS; $i++ ) {
			$queue->handle_run( 'theme-demo-theme' );
		}

		$job = $queue->get( 'theme-demo-theme' );

		$this->assertSame( \Puck_Deploy_Queue::STATUS_FAILED, $job['status'], 'Retrying forever would hide a stuck lock.' );
		$this->assertStringContainsString( 'Gave up', $job['error'] );
	}

	public function test_enqueue_refuses_a_revision_already_on_disk(): void {
		$this->repo['last_deployed_sha'] = 'sha111';

		$result = $this->queue()->enqueue( 'theme-demo-theme', 'sha111', 'webhook' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_deploy_already_current', $result->get_error_code() );
		$this->assertCount( 0, $this->scheduled, 'An already-current delivery must not schedule a deploy.' );
	}

	public function test_the_worker_skips_a_job_whose_revision_is_now_on_disk(): void {
		$queue = $this->queue();
		$queue->enqueue( 'theme-demo-theme', 'sha111', 'webhook' );

		$this->repo['last_deployed_sha'] = 'sha111';

		$queue->handle_run( 'theme-demo-theme' );

		$job = $queue->get( 'theme-demo-theme' );

		$this->assertSame( 0, $this->upgrade_calls, 'There is nothing to deploy.' );
		$this->assertSame( \Puck_Deploy_Queue::STATUS_SKIPPED, $job['status'] );
		$this->assertNotSame( \Puck_Deploy_Queue::STATUS_COMPLETED, $job['status'] );
		$this->assertStringContainsString( 'already installed', $job['error'] );
	}

	public function test_queueing_for_an_unknown_repository_is_refused(): void {
		$this->repo = null;

		$result = $this->queue()->enqueue( 'theme-demo-theme', 'sha111', 'webhook' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_repo_not_found', $result->get_error_code() );
	}
}
