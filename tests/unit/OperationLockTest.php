<?php
/**
 * Unit tests for the per-target operation lock.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Unit;

use Brain\Monkey\Functions;
use Puck\Tests\Support\WpdbStub;
use Puck\Tests\TestCase;

final class OperationLockTest extends TestCase {

	/**
	 * @var WpdbStub
	 */
	private $wpdb;

	protected function setUp(): void {
		parent::setUp();

		$this->wpdb      = new WpdbStub();
		$GLOBALS['wpdb'] = $this->wpdb;

		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_textarea_field' )->returnArg();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'current_time' )->justReturn( '2026-11-09 12:00:00' );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
	}

	public function test_acquire_inserts_ignoring_existing_rows(): void {
		$token = \Puck_Operation_Lock::acquire( 'plugin-demo', 'deploy' );

		$this->assertIsString( $token );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{16}$/', $token );

		$sql = $this->wpdb->queries[0];
		$this->assertStringContainsString( 'INSERT IGNORE', $sql, 'A plain insert would let a loser overwrite the holder.' );
		$this->assertStringContainsString( 'puck_lock_plugin-demo', $sql );
	}

	public function test_a_held_unexpired_lock_blocks_the_second_caller(): void {
		$this->wpdb->query_result   = 0;
		$this->wpdb->get_var_result = json_encode(
			array(
				'operation'  => 'deploy',
				'token'      => 'heldtoken',
				'expires_at' => time() + 300,
			)
		);

		$result = \Puck_Operation_Lock::acquire( 'plugin-demo', 'push' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_operation_locked', $result->get_error_code() );
		$this->assertSame( 'deploy', $result->get_error_data()['operation'], 'The operator needs to know what is blocking them.' );
	}

	public function test_an_expired_lock_is_taken_over(): void {
		$this->wpdb->get_var_result = json_encode(
			array(
				'operation'  => 'deploy',
				'token'      => 'staletoken',
				'expires_at' => time() - 60,
			)
		);
		// First query is the INSERT (loses), second is the compare-and-swap UPDATE (wins).
		$this->wpdb->query_results = array( 0, 1 );

		$token = \Puck_Operation_Lock::acquire( 'plugin-demo', 'deploy' );

		$this->assertIsString( $token, 'A crashed deploy must not block its target forever.' );

		// queries[0] is the INSERT, queries[1] the SELECT that reads the stale row,
		// and queries[2] the compare-and-swap UPDATE.
		$update = $this->wpdb->queries[2];
		$this->assertStringContainsString( 'UPDATE', $update );
		$this->assertStringContainsString( 'AND option_value =', $update, 'The takeover must lose if another caller replaced the row first.' );
	}

	public function test_release_only_deletes_the_callers_own_lock(): void {
		$released = \Puck_Operation_Lock::release( 'plugin-demo', 'mytoken' );

		$this->assertTrue( $released );
		$this->assertStringContainsString( 'DELETE FROM', $this->wpdb->queries[0] );
		$this->assertStringContainsString( 'mytoken', $this->wpdb->queries[0], 'Without a token check an expired holder could delete its successor.' );
	}

	public function test_release_reports_failure_when_the_token_does_not_match(): void {
		$this->wpdb->query_result = 0;

		$this->assertFalse( \Puck_Operation_Lock::release( 'plugin-demo', 'stale-token' ) );
	}

	public function test_release_without_a_token_is_a_noop(): void {
		$this->assertFalse( \Puck_Operation_Lock::release( 'plugin-demo', '' ) );
		$this->assertSame( array(), $this->wpdb->queries );
	}
}
