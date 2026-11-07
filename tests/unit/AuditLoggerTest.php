<?php
/**
 * Unit tests for Puck_Audit_Logger.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Unit;

use Brain\Monkey\Functions;
use Puck\Tests\Support\WpdbStub;
use Puck\Tests\TestCase;

final class AuditLoggerTest extends TestCase {

	/** @var WpdbStub */
	private $wpdb;

	protected function setUp(): void {
		parent::setUp();

		$this->wpdb       = new WpdbStub();
		$GLOBALS['wpdb']  = $this->wpdb;

		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_textarea_field' )->returnArg();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'current_time' )->justReturn( '2026-11-06 12:00:00' );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
	}

	public function test_new_correlation_id_has_uuid_v4_shape(): void {
		$id = \Puck_Audit_Logger::new_correlation_id();

		$this->assertMatchesRegularExpression(
			'/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
			$id
		);
		$this->assertNotSame( $id, \Puck_Audit_Logger::new_correlation_id() );
	}

	public function test_log_records_operation_metadata_and_masks_secrets(): void {
		$result = \Puck_Audit_Logger::log(
			'theme-demo',
			\Puck_Audit_Logger::ACTION_PUSH,
			\Puck_Audit_Logger::STATUS_SUCCESS,
			'Pushed 1 change',
			'abc123',
			array(
				'token'  => 'ghp_1234567890',
				'nested' => array( 'secret' => 'hunter2' ),
			),
			'',
			1.25
		);

		$this->assertIsInt( $result );
		$this->assertCount( 1, $this->wpdb->inserts );

		$row = $this->wpdb->inserts[0]['data'];

		$this->assertSame( 'theme-demo', $row['repo_id'] );
		$this->assertSame( 7, $row['actor'] );
		$this->assertSame( 1.25, $row['duration'] );
		$this->assertMatchesRegularExpression(
			'/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
			$row['correlation_id']
		);

		$payload = json_decode( $row['payload'], true );
		$this->assertNotSame( 'ghp_1234567890', $payload['token'] );
		$this->assertStringNotContainsString( '1234567890', $payload['token'] );
		$this->assertSame( '*******', $payload['nested']['secret'] );
	}
}
