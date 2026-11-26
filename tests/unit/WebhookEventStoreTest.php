<?php
/**
 * Webhook idempotency store tests.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Unit;

use Brain\Monkey\Functions;
use Puck\Tests\Support\WpdbStub;
use Puck\Tests\TestCase;

/**
 * Pins the exactly-once guarantee for webhook deliveries.
 */
final class WebhookEventStoreTest extends TestCase {

	/**
	 * Shared database double.
	 *
	 * @var WpdbStub
	 */
	private $wpdb;

	/**
	 * Sets up the database double and the WordPress functions the store calls.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->wpdb      = new WpdbStub();
		$GLOBALS['wpdb'] = $this->wpdb;

		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'current_time' )->justReturn( '2025-01-01 00:00:00' );
	}

	/**
	 * The table name must be prefixed, or a multisite install would write into
	 * another site's table.
	 */
	public function test_table_name_is_prefixed(): void {
		$this->assertSame( 'wp_puck_webhook_events', \Puck_Webhook_Event_Store::get_table_name() );
	}

	/**
	 * A first delivery is recorded and reported as new.
	 */
	public function test_first_delivery_is_recorded_as_new(): void {
		$this->wpdb->get_var_result = null;

		$is_new = \Puck_Webhook_Event_Store::record( 'plugin-demo', str_repeat( 'a', 64 ), 'delivery-1' );

		$this->assertTrue( $is_new, 'A delivery never seen before must be accepted.' );
		$this->assertCount( 1, $this->wpdb->inserts );

		$insert = $this->wpdb->inserts[0];

		$this->assertSame( 'wp_puck_webhook_events', $insert['table'] );
		$this->assertSame( 'plugin-demo', $insert['data']['repo_id'] );
		$this->assertSame( str_repeat( 'a', 64 ), $insert['data']['payload_hash'] );
		$this->assertSame( 'delivery-1', $insert['data']['provider_event_id'] );
		$this->assertArrayHasKey( 'received_at', $insert['data'] );
	}

	/**
	 * A replay must be reported as already seen and must write nothing, so the
	 * caller can return early without deploying.
	 */
	public function test_repeated_delivery_writes_nothing_and_reports_duplicate(): void {
		$this->wpdb->get_var_result = '17';

		$is_new = \Puck_Webhook_Event_Store::record( 'plugin-demo', str_repeat( 'a', 64 ), 'delivery-1' );

		$this->assertFalse( $is_new, 'A delivery already stored must not be recorded again.' );
		$this->assertCount( 0, $this->wpdb->inserts, 'A duplicate must not attempt an insert.' );
	}

	/**
	 * A missing table or a dropped connection is not a replay. Reporting it as
	 * "duplicate" answers 200, so the provider stops retrying and the deploy is
	 * lost forever.
	 */
	public function test_a_database_failure_is_not_reported_as_a_duplicate(): void {
		$this->wpdb = new class() extends WpdbStub {
			/**
			 * @param string     $table  Table name (unused).
			 * @param array      $data   Row (unused).
			 * @param array|null $format Formats (unused).
			 * @return false
			 */
			public function insert( $table, $data, $format = null ) {
				$this->last_error = 'Table wp_puck_webhook_events does not exist';

				return false;
			}
		};
		$GLOBALS['wpdb'] = $this->wpdb;
		$this->wpdb->get_var_result = null;

		$result = \Puck_Webhook_Event_Store::record( 'plugin-demo', str_repeat( 'a', 64 ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_webhook_event_store_failed', $result->get_error_code() );
	}

	/**
	 * Two simultaneous identical deliveries can both miss the lookup. Losing the
	 * unique-key race is a real duplicate and must stay a clean false.
	 */
	public function test_a_unique_key_race_is_still_reported_as_a_duplicate(): void {
		$this->wpdb = new class() extends WpdbStub {
			/**
			 * @param string     $table  Table name (unused).
			 * @param array      $data   Row (unused).
			 * @param array|null $format Formats (unused).
			 * @return false
			 */
			public function insert( $table, $data, $format = null ) {
				$this->last_error = "Duplicate entry 'plugin-demo' for key 'repo_payload'";

				return false;
			}
		};
		$GLOBALS['wpdb'] = $this->wpdb;
		$this->wpdb->get_var_result = null;

		$this->assertFalse( \Puck_Webhook_Event_Store::record( 'plugin-demo', str_repeat( 'a', 64 ) ) );
	}

	/**
	 * The provider delivery ID is optional metadata, so an absent one must still
	 * produce a record — the hash is what enforces idempotency.
	 */
	public function test_delivery_without_provider_event_id_is_still_recorded(): void {
		$this->wpdb->get_var_result = null;

		$is_new = \Puck_Webhook_Event_Store::record( 'plugin-demo', str_repeat( 'b', 64 ) );

		$this->assertTrue( $is_new );
		$this->assertSame( '', $this->wpdb->inserts[0]['data']['provider_event_id'] );
	}

	/**
	 * A delivery ID longer than the column must be cut, not rejected — an insert
	 * error would surface as a duplicate and silently drop a real deployment.
	 */
	public function test_overlong_event_id_is_truncated_to_column_width(): void {
		$this->wpdb->get_var_result = null;

		\Puck_Webhook_Event_Store::record( 'plugin-demo', str_repeat( 'c', 64 ), str_repeat( 'x', 300 ) );

		$this->assertSame(
			\Puck_Webhook_Event_Store::MAX_EVENT_ID_LENGTH,
			strlen( $this->wpdb->inserts[0]['data']['provider_event_id'] )
		);
	}

	/**
	 * Retention keeps the table bounded without a scheduler.
	 */
	public function test_prune_deletes_rows_older_than_the_retention_window(): void {
		$deleted = \Puck_Webhook_Event_Store::prune();

		$this->assertSame( 1, $deleted );
		$this->assertCount( 1, $this->wpdb->queries );
		$this->assertStringContainsString( 'DELETE FROM wp_puck_webhook_events', $this->wpdb->queries[0] );
		$this->assertStringContainsString( 'received_at <', $this->wpdb->queries[0] );
	}
}
