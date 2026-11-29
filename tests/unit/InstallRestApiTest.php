<?php
/**
 * Unit tests for the install and push-config REST endpoints.
 *
 * The install shortcut deliberately accepts only the launch platforms and
 * never returns the credential it was given. The config endpoint writes the
 * portable file first, then pushes only that path so unrelated local edits are
 * not swept into an administrative commit.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Unit;

use Brain\Monkey\Functions;
use Puck\Tests\TestCase;

/**
 * Pins the two new admin REST handlers.
 */
final class InstallRestApiTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wp_json_encode' )->alias(
			static function ( $data, $flags = 0 ) {
				return json_encode( $data, $flags );
			}
		);
	}

	/**
	 * Builds a REST controller over real collaborators.
	 *
	 * @param \Puck_Repository_Registry|null $registry     Repository registry.
	 * @param \Puck_Push_Manager|null        $push_manager Optional push manager double.
	 * @return \Puck_Rest_API
	 */
	private function rest_api( $registry = null, $push_manager = null ): \Puck_Rest_API {
		$registry = $registry ? $registry : new \Puck_Repository_Registry();
		$backup   = new \Puck_Backup_Manager();
		$upgrader = new \Puck_Silent_Upgrader( $registry, $backup );
		$push     = $push_manager ? $push_manager : new \Puck_Push_Manager( $registry, new \Puck_Manifest_Scanner() );

		return new \Puck_Rest_API(
			$registry,
			$push,
			$upgrader,
			$backup,
			new \Puck_Deploy_Queue( $registry, $upgrader )
		);
	}

	/**
	 * Installs an installer double into the plugin container.
	 *
	 * @return \Puck_Entity_Installer
	 */
	private function installer_double(): \Puck_Entity_Installer {
		$installer              = $this->createMock( \Puck_Entity_Installer::class );
		puck_push_pull()->installer = $installer;

		return $installer;
	}

	/**
	 * Installs a config double into the plugin container.
	 *
	 * @return \Puck_Entity_Config
	 */
	private function config_double(): \Puck_Entity_Config {
		$config            = $this->createMock( \Puck_Entity_Config::class );
		puck_push_pull()->config = $config;

		return $config;
	}

	/**
	 * JSON request helper: get_json_params() reads the raw body double.
	 *
	 * @param array<string, mixed> $payload Request body.
	 * @return \WP_REST_Request
	 */
	private function request( array $payload ): \WP_REST_Request {
		return new \WP_REST_Request( array(), array(), json_encode( $payload ) );
	}

	/**
	 * A valid install payload.
	 *
	 * @param array<string, mixed> $overrides Fields to replace.
	 * @return array<string, mixed>
	 */
	private function install_payload( array $overrides = array() ): array {
		return array_merge(
			array(
				'type'      => 'theme',
				'url'       => 'https://github.com/acme/demo-theme',
				'provider'  => 'github',
				'owner'     => 'acme',
				'repo_name' => 'demo-theme',
				'branch'    => 'main',
				'token'     => 'ghp_supersecret_token_value',
			),
			$overrides
		);
	}

	/**
	 * A registered repository record.
	 *
	 * @return array<string, mixed>
	 */
	private function repo(): array {
		return array(
			'id'        => 'theme-demo',
			'type'      => 'theme',
			'slug'      => 'demo-theme',
			'name'      => 'Demo Theme',
			'provider'  => 'github',
			'owner'     => 'acme',
			'repo_name' => 'demo-theme',
			'branch'    => 'main',
		);
	}

	public function test_permission_callback_refuses_without_manage_options(): void {
		Functions\when( 'current_user_can' )->justReturn( false );

		$this->assertFalse( $this->rest_api()->check_admin_permission() );
	}

	public function test_install_rejects_unknown_type_without_calling_installer(): void {
		$installer = $this->installer_double();
		$installer->expects( $this->never() )->method( 'install' );

		$response = $this->rest_api()->api_install_entity(
			$this->request( $this->install_payload( array( 'type' => 'widget' ) ) )
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertArrayHasKey( 'error', $response->get_data() );
	}

	public function test_install_rejects_non_launch_provider_without_calling_installer(): void {
		$installer = $this->installer_double();
		$installer->expects( $this->never() )->method( 'install' );

		$response = $this->rest_api()->api_install_entity(
			$this->request( $this->install_payload( array( 'provider' => 'gitea' ) ) )
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertArrayHasKey( 'error', $response->get_data() );
	}

	public function test_install_maps_validation_and_operational_errors(): void {
		$statuses = array(
			'puck_install_invalid_repo'         => 400,
			'puck_install_target_exists'        => 400,
			'puck_install_connection_failed'    => 400,
			'puck_install_invalid_url'          => 400,
			'no_changes'                        => 400,
			'puck_install_failed'               => 500,
			'puck_install_download_failed'      => 500,
		);

		foreach ( $statuses as $code => $expected ) {
			$installer = $this->installer_double();
			$installer->expects( $this->once() )
				->method( 'install' )
				->willReturn( new \WP_Error( $code, 'Failure: ' . $code, array( 'detail' => 'context' ) ) );

			$response = $this->rest_api()->api_install_entity( $this->request( $this->install_payload() ) );

			$this->assertSame( $expected, $response->get_status(), $code );
			$this->assertSame( 'Failure: ' . $code, $response->get_data()['error'] );
			$this->assertSame( array( 'detail' => 'context' ), $response->get_data()['data'] );
		}
	}

	public function test_install_returns_success_payload_without_leaking_the_token(): void {
		$installer = $this->installer_double();
		$installer->expects( $this->once() )
			->method( 'install' )
			->with( $this->callback(
				static function ( $args ) {
					return 'theme' === $args['type']
						&& 'ghp_supersecret_token_value' === $args['token'];
				}
			) )
			->willReturn(
				array(
					'success'     => true,
					'slug'        => 'demo-theme',
					'repo_id'     => 'theme-demo',
					'commit_sha'  => 'abc123def',
					'config_file' => '/wp-content/themes/demo-theme/puck.json',
					'message'     => 'Installed theme demo-theme.',
					'token'       => 'SHOULD_NOT_BE_ECHOED',
				)
			);

		$response = $this->rest_api()->api_install_entity( $this->request( $this->install_payload() ) );
		$data     = $response->get_data();
		$json     = json_encode( $data );

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $data['success'] );
		$this->assertSame( 'theme-demo', $data['repo_id'] );
		$this->assertSame( 'Installed theme demo-theme.', $data['message'] );
		$this->assertStringNotContainsString( 'ghp_supersecret_token_value', $json );
		$this->assertStringNotContainsString( 'SHOULD_NOT_BE_ECHOED', $json );
	}

	public function test_push_config_returns_404_for_an_unknown_repository(): void {
		Functions\when( 'get_option' )->justReturn( array() );
		$config = $this->config_double();
		$config->expects( $this->never() )->method( 'write' );

		$response = $this->rest_api()->api_push_config(
			$this->request( array( 'repo_id' => 'theme-missing' ) )
		);

		$this->assertSame( 404, $response->get_status() );
	}

	public function test_push_config_writes_then_pushes_only_the_config_file(): void {
		$repo = $this->repo();
		Functions\when( 'get_option' )->justReturn( array( $repo['id'] => $repo ) );

		$config = $this->config_double();
		$config->expects( $this->once() )->method( 'write' )->with( $repo )->willReturn( true );

		$push = $this->createMock( \Puck_Push_Manager::class );
		$push->expects( $this->once() )
			->method( 'execute_push' )
			->with( 'theme-demo', 'Puck: update puck.json', '', false, array( 'puck.json' ) )
			->willReturn( array( 'success' => true, 'new_commit_sha' => 'deadbeef' ) );

		$response = $this->rest_api( null, $push )->api_push_config(
			$this->request( array( 'repo_id' => 'theme-demo' ) )
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['success'] );
	}

	public function test_push_config_maps_divergence_and_lock_errors(): void {
		$repo = $this->repo();
		Functions\when( 'get_option' )->justReturn( array( $repo['id'] => $repo ) );

		$this->config_double()->method( 'write' )->willReturn( true );

		foreach ( array( 'puck_divergence_conflict' => 409, 'puck_operation_locked' => 429 ) as $code => $expected ) {
			$push = $this->createMock( \Puck_Push_Manager::class );
			$push->method( 'execute_push' )->willReturn( new \WP_Error( $code, 'Rejected: ' . $code ) );

			$response = $this->rest_api( null, $push )->api_push_config(
				$this->request( array( 'repo_id' => 'theme-demo' ) )
			);

			$this->assertSame( $expected, $response->get_status(), $code );
			$this->assertSame( 'Rejected: ' . $code, $response->get_data()['error'] );
		}
	}

	public function test_push_config_returns_500_when_the_config_cannot_be_written(): void {
		$repo = $this->repo();
		Functions\when( 'get_option' )->justReturn( array( $repo['id'] => $repo ) );

		$config = $this->config_double();
		$config->method( 'write' )->willReturn( new \WP_Error( 'puck_config_write_failed', 'Not writable.' ) );

		$push = $this->createMock( \Puck_Push_Manager::class );
		$push->expects( $this->never() )->method( 'execute_push' );

		$response = $this->rest_api( null, $push )->api_push_config(
			$this->request( array( 'repo_id' => 'theme-demo' ) )
		);

		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'Not writable.', $response->get_data()['error'] );
	}
}
