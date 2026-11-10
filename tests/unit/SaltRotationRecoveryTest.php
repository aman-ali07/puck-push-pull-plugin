<?php
/**
 * Unit tests for salt-rotation recovery.
 *
 * Rotating the WordPress salts makes every stored token undecryptable: the
 * ciphertext is intact, the key no longer matches it. Recovery needs the
 * operator to supply the plaintext again, and a multi-repository install should
 * not have to do that one form at a time. These tests pin the two halves of the
 * "rotate and re-verify" action: which repositories need a new token, and what
 * the endpoint does with the tokens it is given.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Unit;

use Brain\Monkey\Functions;
use Puck\Tests\Support\WpdbStub;
use Puck\Tests\TestCase;

final class SaltRotationRecoveryTest extends TestCase {

	/**
	 * Database double: the audit logger writes one row per re-verified
	 * repository.
	 *
	 * @var WpdbStub
	 */
	private $wpdb;

	protected function setUp(): void {
		parent::setUp();

		$this->wpdb      = new WpdbStub();
		$GLOBALS['wpdb'] = $this->wpdb;

		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'sanitize_file_name' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_textarea_field' )->returnArg();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'current_time' )->justReturn( '2026-11-10 12:00:00' );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'home_url' )->justReturn( 'https://example.test' );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'wp_json_encode' )->alias(
			static function ( $data, $flags = 0 ) {
				return json_encode( $data, $flags );
			}
		);
	}

	/**
	 * A stored record whose token cannot be opened by the current key.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function stored_repository(): array {
		return array(
			'theme-demo-theme' => array(
				'id'              => 'theme-demo-theme',
				'type'            => 'theme',
				'slug'            => 'demo-theme',
				'name'            => 'Demo Theme',
				'provider'        => 'github',
				'owner'           => 'acme',
				'repo_name'       => 'demo-theme',
				'branch'          => 'main',
				'encrypted_token' => 'GCM:bm90LWEtdmFsaWQtcGF5bG9hZC1hdC1hbGw=',
				'webhook_secret'  => str_repeat( 'b', 64 ),
			),
		);
	}

	/**
	 * Builds the REST controller over real collaborators.
	 *
	 * @param \Puck_Repository_Registry $registry Repository registry.
	 * @return \Puck_Rest_API
	 */
	private function rest_api( \Puck_Repository_Registry $registry ): \Puck_Rest_API {
		$backup   = new \Puck_Backup_Manager();
		$upgrader = new \Puck_Silent_Upgrader( $registry, $backup );

		return new \Puck_Rest_API(
			$registry,
			new \Puck_Push_Manager( $registry, new \Puck_Manifest_Scanner() ),
			$upgrader,
			$backup,
			new \Puck_Deploy_Queue( $registry, $upgrader )
		);
	}

	/**
	 * Stubs the provider transport so re-verification is a local operation.
	 *
	 * @param int    $code HTTP status.
	 * @param string $body Response body.
	 * @return void
	 */
	private function stub_transport( int $code, string $body ): void {
		$response = array(
			'response' => array( 'code' => $code ),
			'body'     => $body,
			'headers'  => array(),
		);

		Functions\when( 'wp_remote_get' )->justReturn( $response );
		Functions\when( 'wp_remote_request' )->justReturn( $response );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( $code );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( $body );
		Functions\when( 'wp_remote_retrieve_headers' )->justReturn( array() );
	}

	/**
	 * A request carrying a plaintext token per repository ID.
	 *
	 * @param array<string, mixed> $tokens Tokens keyed by repository ID.
	 * @return \WP_REST_Request
	 */
	private function token_request( array $tokens ): \WP_REST_Request {
		// json_encode is a PHP internal, so it needs no WordPress double.
		return new \WP_REST_Request( array(), array(), json_encode( array( 'tokens' => $tokens ) ) );
	}

	/**
	 * Only a payload that will not decrypt needs the operator to supply the
	 * token again. Listing the decryptable ones would ask for tokens that are
	 * already stored and working.
	 */
	public function test_only_undecryptable_tokens_are_listed_for_recovery(): void {
		$records = $this->stored_repository();
		$records['theme-good-theme'] = array(
			'id'              => 'theme-good-theme',
			'type'            => 'theme',
			'slug'            => 'good-theme',
			'provider'        => 'github',
			'encrypted_token' => \Puck_Secret_Vault::encrypt( 'ghp_still_readable' ),
		);
		// A record with no token at all is "not configured yet", not "broken".
		$records['theme-empty-token'] = array(
			'id'              => 'theme-empty-token',
			'type'            => 'theme',
			'slug'            => 'empty-token',
			'provider'        => 'github',
			'encrypted_token' => '',
		);

		Functions\when( 'get_option' )->justReturn( $records );

		$needing = ( new \Puck_Repository_Registry() )->get_repositories_needing_token();

		$this->assertSame( array( 'theme-demo-theme' ), array_keys( $needing ) );
	}

	/**
	 * The recovery action exists so a salt rotation does not require one form
	 * submission per repository.
	 */
	public function test_recovery_re_encrypts_the_token_and_re_verifies_the_connection(): void {
		$captured = array();

		Functions\when( 'get_option' )->justReturn( $this->stored_repository() );
		Functions\expect( 'update_option' )->once()->andReturnUsing(
			static function ( $key, $value ) use ( &$captured ) {
				$captured = $value;
				return true;
			}
		);
		$this->stub_transport( 200, '{"default_branch":"main","private":true}' );

		$response = $this->rest_api( new \Puck_Repository_Registry() )
			->api_rotate_tokens( $this->token_request( array( 'theme-demo-theme' => 'ghp_recovered' ) ) );

		$this->assertSame( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertTrue( $data['success'] );
		$this->assertCount( 1, $data['results'] );
		$this->assertSame( 'theme-demo-theme', $data['results'][0]['id'] );
		$this->assertTrue( $data['results'][0]['saved'] );
		$this->assertTrue( $data['results'][0]['success'] );

		$this->assertSame(
			'ghp_recovered',
			\Puck_Secret_Vault::decrypt( $captured['theme-demo-theme']['encrypted_token'] ),
			'The supplied token must be stored under the current key.'
		);
	}

	/**
	 * The plaintext must never travel back to the browser or into the audit log;
	 * it is only ever meant to be written into the vault.
	 */
	public function test_recovery_never_echoes_the_plaintext_token(): void {
		Functions\when( 'get_option' )->justReturn( $this->stored_repository() );
		Functions\expect( 'update_option' )->once()->andReturn( true );
		$this->stub_transport( 200, '{"default_branch":"main"}' );

		$response = $this->rest_api( new \Puck_Repository_Registry() )
			->api_rotate_tokens( $this->token_request( array( 'theme-demo-theme' => 'ghp_recovered_secret' ) ) );

		$this->assertStringNotContainsString( 'ghp_recovered_secret', json_encode( $response->get_data() ) );

		$logged = json_encode( $this->wpdb->inserts );
		$this->assertStringNotContainsString( 'ghp_recovered_secret', $logged );
	}

	/**
	 * A token that the provider rejects is still a token that decrypted, so
	 * discarding it would send the operator back to the start. The failure is
	 * reported per repository instead.
	 */
	public function test_recovery_keeps_the_token_when_verification_fails(): void {
		$captured = array();

		Functions\when( 'get_option' )->justReturn( $this->stored_repository() );
		Functions\expect( 'update_option' )->once()->andReturnUsing(
			static function ( $key, $value ) use ( &$captured ) {
				$captured = $value;
				return true;
			}
		);
		$this->stub_transport( 401, '{"message":"Bad credentials"}' );

		$response = $this->rest_api( new \Puck_Repository_Registry() )
			->api_rotate_tokens( $this->token_request( array( 'theme-demo-theme' => 'ghp_stale_at_provider' ) ) );

		$data = $response->get_data();
		$this->assertTrue( $data['results'][0]['saved'] );
		$this->assertFalse( $data['results'][0]['success'] );
		$this->assertSame( 'Bad credentials', $data['results'][0]['message'] );
		$this->assertSame(
			'ghp_stale_at_provider',
			\Puck_Secret_Vault::decrypt( $captured['theme-demo-theme']['encrypted_token'] )
		);
	}

	/**
	 * An empty submission cannot mean "rotate everything"; there is nothing to
	 * encrypt, and silently succeeding would look like a completed recovery.
	 */
	public function test_recovery_rejects_an_empty_submission(): void {
		Functions\when( 'get_option' )->justReturn( $this->stored_repository() );
		Functions\expect( 'update_option' )->never();

		$response = $this->rest_api( new \Puck_Repository_Registry() )
			->api_rotate_tokens( $this->token_request( array() ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertFalse( $response->get_data()['success'] );
	}

	/**
	 * A repository that is not registered cannot be rotated, and must not create
	 * a record as a side effect.
	 */
	public function test_recovery_reports_an_unknown_repository_without_saving(): void {
		Functions\when( 'get_option' )->justReturn( $this->stored_repository() );
		Functions\expect( 'update_option' )->never();

		$response = $this->rest_api( new \Puck_Repository_Registry() )
			->api_rotate_tokens( $this->token_request( array( 'theme-does-not-exist' => 'ghp_whatever' ) ) );

		$data = $response->get_data();
		$this->assertCount( 1, $data['results'] );
		$this->assertSame( 'theme-does-not-exist', $data['results'][0]['id'] );
		$this->assertFalse( $data['results'][0]['saved'] );
		$this->assertFalse( $data['results'][0]['success'] );
	}

	/**
	 * The settings card is where the operator finds out that a recovery is
	 * needed at all, so it must name the affected repositories and ask for their
	 * tokens without exposing whatever ciphertext is stored.
	 */
	public function test_the_settings_card_lists_only_the_affected_repositories(): void {
		$records                     = $this->stored_repository();
		$records['theme-good-theme'] = array(
			'id'              => 'theme-good-theme',
			'type'            => 'theme',
			'slug'            => 'good-theme',
			'provider'        => 'github',
			'encrypted_token' => \Puck_Secret_Vault::encrypt( 'ghp_still_readable' ),
		);

		Functions\when( 'get_option' )->justReturn( $records );

		Functions\when( 'esc_html_e' )->alias(
			static function ( $text ) {
				echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- test double for an escaping function.
			}
		);
		Functions\when( 'esc_html__' )->returnArg( 1 );
		Functions\when( 'esc_attr' )->returnArg( 1 );
		Functions\when( 'esc_attr_e' )->alias(
			static function ( $text ) {
				echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- test double for an escaping function.
			}
		);
		Functions\when( 'esc_html' )->returnArg( 1 );
		Functions\when( '__' )->returnArg( 1 );

		$registry = new \Puck_Repository_Registry();
		$admin    = new \Puck_Admin(
			$registry,
			new \Puck_Push_Manager( $registry, new \Puck_Manifest_Scanner() ),
			new \Puck_Update_Manager( $registry )
		);

		ob_start();
		$admin->render_rotation_card();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'theme-demo-theme', $html );
		$this->assertStringNotContainsString( 'good-theme', $html, 'A token that still decrypts needs no recovery.' );
		$this->assertStringContainsString( 'type="password"', $html );
		$this->assertStringNotContainsString( 'GCM:', $html, 'The stored ciphertext must not be rendered into the page.' );
	}
}
