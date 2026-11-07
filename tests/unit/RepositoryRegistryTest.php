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
}
