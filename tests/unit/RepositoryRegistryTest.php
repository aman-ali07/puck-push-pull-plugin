<?php
/**
 * Unit tests for Puck_Repository_Registry.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Unit;

use Brain\Monkey\Functions;
use Puck\Tests\TestCase;

final class RepositoryRegistryTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'sanitize_file_name' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_textarea_field' )->returnArg();
		Functions\when( 'current_time' )->justReturn( '2026-11-09 12:00:00' );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'esc_url_raw' )->returnArg();
	}

	public function test_save_rejects_a_second_repository_for_the_same_target(): void {
		Functions\when( 'get_option' )->justReturn(
			array(
				'theme-existing' => array(
					'type' => 'theme',
					'slug' => 'demo-theme',
				),
			)
		);
		Functions\expect( 'update_option' )->never();

		$registry = new \Puck_Repository_Registry();
		$result   = $registry->save(
			array(
				'id'        => 'theme-different',
				'type'      => 'theme',
				'slug'      => 'demo-theme',
				'provider'  => 'github',
				'owner'     => 'owner',
				'repo_name' => 'repo',
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_duplicate_target', $result->get_error_code() );
	}

	public function test_save_allows_updating_the_same_repository_id(): void {
		Functions\when( 'get_option' )->justReturn(
			array(
				'theme-demo-theme' => array(
					'type' => 'theme',
					'slug' => 'demo-theme',
				),
			)
		);
		Functions\expect( 'update_option' )->once()->andReturn( true );

		$registry = new \Puck_Repository_Registry();
		$result   = $registry->save(
			array(
				'id'        => 'theme-demo-theme',
				'type'      => 'theme',
				'slug'      => 'demo-theme',
				'provider'  => 'github',
				'owner'     => 'owner',
				'repo_name' => 'repo',
			)
		);

		$this->assertTrue( $result );
	}

	public function test_save_encrypts_token_and_generates_webhook_secret(): void {
		Functions\when( 'get_option' )->justReturn( array() );

		$captured = null;
		Functions\expect( 'update_option' )->once()->andReturnUsing(
			static function ( $key, $value ) use ( &$captured ) {
				$captured = $value;
				return true;
			}
		);

		$registry = new \Puck_Repository_Registry();
		$result   = $registry->save(
			array(
				'id'        => 'theme-demo-theme',
				'type'      => 'theme',
				'slug'      => 'demo-theme',
				'provider'  => 'github',
				'owner'     => 'owner',
				'repo_name' => 'repo',
				'token'     => 'ghp_plain_token_123',
			)
		);

		$this->assertTrue( $result );
		$this->assertIsArray( $captured );

		$row = $captured['theme-demo-theme'];
		$this->assertArrayNotHasKey( 'token', $row );
		$this->assertStringStartsWith( 'GCM:', $row['encrypted_token'] );
		$this->assertSame( 'ghp_plain_token_123', \Puck_Secret_Vault::decrypt( $row['encrypted_token'] ) );
		$this->assertSame( 64, strlen( $row['webhook_secret'] ) );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $row['webhook_secret'] );
	}

	/**
	 * Legacy records only carry one SHA, so it seeds all three split fields. After
	 * that each state records only its own fact: a webhook that moves the remote
	 * head must not claim this install pushed or deployed anything.
	 */
	public function test_legacy_sha_seeds_the_split_fields_once(): void {
		$captured = array();

		Functions\when( 'get_option' )->justReturn(
			array(
				'theme-demo-theme' => array(
					'type'            => 'theme',
					'slug'            => 'demo-theme',
					'last_commit_sha' => 'legacy111',
				),
			)
		);
		Functions\when( 'update_option' )->alias(
			static function ( $key, $value ) use ( &$captured ) {
				$captured = $value;
				return true;
			}
		);

		( new \Puck_Repository_Registry() )->save(
			array(
				'id'        => 'theme-demo-theme',
				'type'      => 'theme',
				'slug'      => 'demo-theme',
				'provider'  => 'github',
				'owner'     => 'owner',
				'repo_name' => 'repo',
			)
		);

		$row = $captured['theme-demo-theme'];

		$this->assertSame( 'legacy111', $row['remote_head_sha'] );
		$this->assertSame( 'legacy111', $row['last_pushed_sha'] );
		$this->assertSame( 'legacy111', $row['last_deployed_sha'] );
	}

	public function test_record_revisions_updates_only_the_named_state(): void {
		$captured = array();

		Functions\when( 'get_option' )->justReturn(
			array(
				'theme-demo-theme' => array(
					'type'             => 'theme',
					'slug'             => 'demo-theme',
					'remote_head_sha'  => 'remote111',
					'last_pushed_sha'  => 'pushed111',
					'last_deployed_sha' => 'deployed111',
				),
			)
		);
		Functions\when( 'update_option' )->alias(
			static function ( $key, $value ) use ( &$captured ) {
				$captured = $value;
				return true;
			}
		);

		$saved = ( new \Puck_Repository_Registry() )->record_revisions( 'theme-demo-theme', array( 'remote_head' => 'remote222' ) );

		$this->assertTrue( $saved );

		$row = $captured['theme-demo-theme'];
		$this->assertSame( 'remote222', $row['remote_head_sha'] );
		$this->assertSame( 'pushed111', $row['last_pushed_sha'], 'A webhook must not rewrite what this install pushed.' );
		$this->assertSame( 'deployed111', $row['last_deployed_sha'], 'A webhook must not claim a deploy.' );
	}

	public function test_update_status_no_longer_records_a_revision(): void {
		$captured = array();

		Functions\when( 'get_option' )->justReturn(
			array(
				'theme-demo-theme' => array(
					'type'            => 'theme',
					'slug'            => 'demo-theme',
					'last_commit_sha' => 'legacy111',
				),
			)
		);
		Functions\when( 'update_option' )->alias(
			static function ( $key, $value ) use ( &$captured ) {
				$captured = $value;
				return true;
			}
		);

		( new \Puck_Repository_Registry() )->update_status( 'theme-demo-theme', 'in_sync', 'Deployed' );

		$row = $captured['theme-demo-theme'];
		$this->assertSame( 'in_sync', $row['status'] );
		$this->assertSame( 'Deployed', $row['status_message'] );
		$this->assertSame( 'legacy111', $row['last_deployed_sha'], 'Status updates must leave revision state alone.' );
	}

	/**
	 * Salt rotation makes a stored token undecryptable, which is indistinguishable
	 * from "no token" unless it is reported: the provider answers with a bare 401
	 * and the operator has no reason to suspect wp-config.php.
	 */
	public function test_an_undecryptable_token_is_reported_once_per_hour(): void {
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\expect( 'set_transient' )->once()->with( 'puck_decrypt_warning_theme-demo-theme', 1, HOUR_IN_SECONDS )->andReturn( true );

		$registry = new \Puck_Repository_Registry();
		$token    = $registry->get_decrypted_token(
			array(
				'id'              => 'theme-demo-theme',
				'encrypted_token' => 'GCM:notavalidpayload',
			)
		);

		$this->assertSame( '', $token );
	}
}
