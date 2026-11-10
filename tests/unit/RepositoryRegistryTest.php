<?php
/**
 * Unit tests for Puck_Repository_Registry.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Unit;

use Brain\Monkey\Functions;
use Puck\Tests\Support\WpdbStub;
use Puck\Tests\TestCase;

final class RepositoryRegistryTest extends TestCase {

	/** @var WpdbStub */
	private $wpdb;

	protected function setUp(): void {
		parent::setUp();

		// Saving can reach the audit logger (an undecryptable token is reported),
		// and deleting can reach the manifest table, so every test here needs its
		// own database double. A nil global made the audit test depend on one
		// leaked by an earlier test class, which is why it failed when run alone.
		$this->wpdb      = new WpdbStub();
		$GLOBALS['wpdb'] = $this->wpdb;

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

		// The webhook secret is a bearer credential for an unauthenticated
		// route, so it must never be stored in plaintext.
		$this->assertStringStartsWith( 'GCM:', $row['webhook_secret'] );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', \Puck_Secret_Vault::decrypt( $row['webhook_secret'] ) );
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

	/**
	 * The admin form never resends the stored token or webhook secret, so a
	 * partial edit must merge with the existing record instead of replacing it.
	 * Before this was pinned, changing a branch blanked the token and rotated the
	 * secret, silently breaking both push and webhook verification.
	 */
	public function test_partial_update_preserves_token_webhook_secret_and_metadata(): void {
		$stored_token = \Puck_Secret_Vault::encrypt( 'ghp_existing_token' );

		Functions\when( 'get_option' )->justReturn(
			array(
				'theme-demo-theme' => array(
					'id'              => 'theme-demo-theme',
					'type'            => 'theme',
					'slug'            => 'demo-theme',
					'provider'        => 'github',
					'owner'           => 'owner',
					'repo_name'       => 'repo',
					'branch'          => 'main',
					'repo_url'        => 'https://github.com/owner/repo',
					'encrypted_token' => $stored_token,
					'webhook_secret'  => str_repeat( 'a', 64 ),
					'metadata'        => array( 'enterprise_url' => 'https://ghe.example.com' ),
					'status'          => 'in_sync',
				),
			)
		);

		$captured = null;
		Functions\expect( 'update_option' )->once()->andReturnUsing(
			static function ( $key, $value ) use ( &$captured ) {
				$captured = $value;
				return true;
			}
		);

		$result = ( new \Puck_Repository_Registry() )->save(
			array(
				'id'          => 'theme-demo-theme',
				'type'        => 'theme',
				'slug'        => 'demo-theme',
				'provider'    => 'github',
				'owner'       => 'owner',
				'repo_name'   => 'repo',
				'branch'      => 'develop',
				'auto_deploy' => true,
			)
		);

		$this->assertTrue( $result );

		$row = $captured['theme-demo-theme'];
		$this->assertSame( $stored_token, $row['encrypted_token'], 'A partial edit must not erase the stored token.' );
		$this->assertSame( 'ghp_existing_token', \Puck_Secret_Vault::decrypt( $row['encrypted_token'] ) );
		$this->assertSame( str_repeat( 'a', 64 ), \Puck_Secret_Vault::decrypt( $row['webhook_secret'] ), 'A partial edit must not rotate the webhook secret.' );
		$this->assertSame( 'develop', $row['branch'] );
		$this->assertSame( 'https://github.com/owner/repo', $row['repo_url'] );
		$this->assertSame( 'https://ghe.example.com', $row['metadata']['enterprise_url'] );
	}

	/**
	 * Supplying a new plaintext token is an explicit replacement, not a merge.
	 */
	public function test_explicit_token_replaces_the_stored_credential(): void {
		Functions\when( 'get_option' )->justReturn(
			array(
				'theme-demo-theme' => array(
					'id'              => 'theme-demo-theme',
					'type'            => 'theme',
					'slug'            => 'demo-theme',
					'provider'        => 'github',
					'owner'           => 'owner',
					'repo_name'       => 'repo',
					'branch'          => 'main',
					'encrypted_token' => \Puck_Secret_Vault::encrypt( 'ghp_old_token' ),
					'webhook_secret'  => str_repeat( 'b', 64 ),
				),
			)
		);

		$captured = null;
		Functions\expect( 'update_option' )->once()->andReturnUsing(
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
				'token'     => 'ghp_new_token',
			)
		);

		$row = $captured['theme-demo-theme'];
		$this->assertSame( 'ghp_new_token', \Puck_Secret_Vault::decrypt( $row['encrypted_token'] ) );
		$this->assertSame( str_repeat( 'b', 64 ), \Puck_Secret_Vault::decrypt( $row['webhook_secret'] ) );
	}

	/**
	 * The manifest is the record of what this install last pushed. Deleting the
	 * repository must delete it too: a later repository with the same ID would
	 * otherwise inherit a baseline that makes its first push a no-op.
	 */
	public function test_delete_purges_the_manifest_baseline(): void {
		Functions\when( 'get_option' )->justReturn(
			array(
				'theme-demo-theme' => array(
					'type' => 'theme',
					'slug' => 'demo-theme',
				),
			)
		);
		Functions\expect( 'update_option' )->once()->andReturn( true );

		$registry = new \Puck_Repository_Registry( new \Puck_Manifest_Scanner() );

		$this->assertTrue( $registry->delete( 'theme-demo-theme' ) );
		$this->assertContains( "DELETE FROM wp_puck_manifests WHERE repo_id = 'theme-demo-theme'", $this->wpdb->queries );
	}

	/**
	 * A manifest row left behind by an earlier delete must be removable even when
	 * the option record is already gone, or the orphan is permanent.
	 */
	public function test_delete_purges_a_baseline_whose_repository_is_already_gone(): void {
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\expect( 'update_option' )->never();

		$registry = new \Puck_Repository_Registry( new \Puck_Manifest_Scanner() );

		$this->assertFalse( $registry->delete( 'theme-demo-theme' ) );
		$this->assertContains( "DELETE FROM wp_puck_manifests WHERE repo_id = 'theme-demo-theme'", $this->wpdb->queries );
	}

	/**
	 * Registering a brand-new repository cannot have a baseline: nothing was ever
	 * pushed from this install for that ID.
	 */
	public function test_registering_a_new_repository_purges_an_orphaned_baseline(): void {
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\expect( 'update_option' )->once()->andReturn( true );

		$registry = new \Puck_Repository_Registry( new \Puck_Manifest_Scanner() );

		$this->assertTrue(
			$registry->save(
				array(
					'id'        => 'theme-demo-theme',
					'type'      => 'theme',
					'slug'      => 'demo-theme',
					'provider'  => 'github',
					'owner'     => 'owner',
					'repo_name' => 'repo',
				)
			)
		);

		$this->assertContains( "DELETE FROM wp_puck_manifests WHERE repo_id = 'theme-demo-theme'", $this->wpdb->queries );
	}

	/**
	 * Re-pointing a repository at a different remote leaves a baseline that
	 * describes the old destination, so the next push compares against the wrong
	 * tree and reports "No local file changes detected" for an empty repository.
	 */
	public function test_repointing_a_repository_to_another_remote_purges_the_baseline(): void {
		Functions\when( 'get_option' )->justReturn(
			array(
				'theme-demo-theme' => array(
					'id'         => 'theme-demo-theme',
					'type'       => 'theme',
					'slug'       => 'demo-theme',
					'provider'   => 'github',
					'owner'      => 'old-owner',
					'repo_name'  => 'repo',
					'branch'     => 'main',
					'webhook_secret' => str_repeat( 'b', 64 ),
				),
			)
		);
		Functions\expect( 'update_option' )->once()->andReturn( true );

		$registry = new \Puck_Repository_Registry( new \Puck_Manifest_Scanner() );

		$this->assertTrue(
			$registry->save(
				array(
					'id'        => 'theme-demo-theme',
					'type'      => 'theme',
					'slug'      => 'demo-theme',
					'provider'  => 'github',
					'owner'     => 'new-owner',
					'repo_name' => 'repo',
					'branch'    => 'main',
				)
			)
		);

		$this->assertContains( "DELETE FROM wp_puck_manifests WHERE repo_id = 'theme-demo-theme'", $this->wpdb->queries );
	}

	/**
	 * Saving an unchanged target — a status update, a revision record, or a
	 * re-submitted form — must keep the baseline, or every edit forces a full
	 * re-upload of the whole entity.
	 */
	public function test_saving_the_same_target_keeps_the_baseline(): void {
		Functions\when( 'get_option' )->justReturn(
			array(
				'theme-demo-theme' => array(
					'id'             => 'theme-demo-theme',
					'type'           => 'theme',
					'slug'           => 'demo-theme',
					'provider'       => 'github',
					'owner'          => 'owner',
					'repo_name'      => 'repo',
					'branch'         => 'main',
					'webhook_secret' => str_repeat( 'b', 64 ),
				),
			)
		);
		Functions\expect( 'update_option' )->once()->andReturn( true );

		$registry = new \Puck_Repository_Registry( new \Puck_Manifest_Scanner() );

		$this->assertTrue(
			$registry->save(
				array(
					'id'        => 'theme-demo-theme',
					'type'      => 'theme',
					'slug'      => 'demo-theme',
					'provider'  => 'github',
					'owner'     => 'owner',
					'repo_name' => 'repo',
					'branch'    => 'main',
				)
			)
		);

		$this->assertNotContains( "DELETE FROM wp_puck_manifests WHERE repo_id = 'theme-demo-theme'", $this->wpdb->queries );
	}

	/**
	 * Provider metadata decides where a stored token is sent. Only the keys the
	 * drivers consume may survive, and each must pass validation.
	 */
	public function test_provider_metadata_is_allowlisted_and_validated(): void {
		Functions\when( 'get_option' )->justReturn( array() );

		$captured = null;
		Functions\expect( 'update_option' )->once()->andReturnUsing(
			static function ( $key, $value ) use ( &$captured ) {
				$captured = $value;
				return true;
			}
		);

		$result = ( new \Puck_Repository_Registry() )->save(
			array(
				'id'        => 'plugin-demo',
				'type'      => 'plugin',
				'slug'      => 'demo',
				'provider'  => 'aws',
				'owner'     => 'AKIAEXAMPLE',
				'repo_name' => 'demo-repo',
				'metadata'  => array(
					'enterprise_url'   => 'https://code.example.com/',
					'project'          => 'demo-project',
					'project_id'       => 'acme/demo-repo',
					'region'           => 'eu-west-1',
					'sns_topic_arn'    => 'arn:aws:sns:eu-west-1:123456789012:puck',
					'callback_url'     => 'https://attacker.example/collect',
					'region_override'  => 'evil',
				),
			)
		);

		$this->assertTrue( $result );

		$metadata = $captured['plugin-demo']['metadata'];
		$this->assertSame( 'https://code.example.com', $metadata['enterprise_url'] );
		$this->assertSame( 'demo-project', $metadata['project'] );
		$this->assertSame( 'acme/demo-repo', $metadata['project_id'] );
		$this->assertSame( 'eu-west-1', $metadata['region'] );
		$this->assertSame( 'arn:aws:sns:eu-west-1:123456789012:puck', $metadata['sns_topic_arn'] );
		$this->assertArrayNotHasKey( 'callback_url', $metadata, 'Unknown metadata must not be persisted.' );
		$this->assertArrayNotHasKey( 'region_override', $metadata, 'Unknown metadata must not be persisted.' );
	}

	/**
	 * Invalid destinations are dropped rather than stored and used later.
	 */
	public function test_invalid_metadata_destinations_are_dropped(): void {
		Functions\when( 'get_option' )->justReturn( array() );

		$captured = null;
		Functions\expect( 'update_option' )->once()->andReturnUsing(
			static function ( $key, $value ) use ( &$captured ) {
				$captured = $value;
				return true;
			}
		);

		( new \Puck_Repository_Registry() )->save(
			array(
				'id'        => 'plugin-demo',
				'type'      => 'plugin',
				'slug'      => 'demo',
				'provider'  => 'github',
				'owner'     => 'owner',
				'repo_name' => 'repo',
				'metadata'  => array(
					'enterprise_url' => 'javascript:alert(1)',
					'region'         => 'not a region',
					'sns_topic_arn'  => 'arn:aws:sns:eu-west-1:123:topic',
				),
			)
		);

		$metadata = $captured['plugin-demo']['metadata'];
		$this->assertArrayNotHasKey( 'enterprise_url', $metadata );
		$this->assertArrayNotHasKey( 'region', $metadata );
		$this->assertArrayNotHasKey( 'sns_topic_arn', $metadata, 'A malformed topic ARN must not be stored.' );
	}

	/**
	 * `update_option()` returns false for a byte-identical value. That is the
	 * normal result of saving an unchanged form, not a storage failure.
	 */
	public function test_unchanged_save_reports_success(): void {
		$stored = array();

		Functions\when( 'get_option' )->alias(
			static function () use ( &$stored ) {
				return $stored;
			}
		);
		Functions\expect( 'update_option' )->once()->andReturnUsing(
			static function ( $key, $value ) use ( &$stored ) {
				$stored = $value;
				return false;
			}
		);

		$result = ( new \Puck_Repository_Registry() )->save(
			array(
				'id'        => 'theme-demo-theme',
				'type'      => 'theme',
				'slug'      => 'demo-theme',
				'provider'  => 'github',
				'owner'     => 'owner',
				'repo_name' => 'repo',
			)
		);

		$this->assertTrue( $result, 'A no-op save must not be reported as a database failure.' );
	}

	/**
	 * Webhook secrets are encrypted at rest but must still be readable by the
	 * controller, which compares them to the provider signature.
	 */
	public function test_webhook_secret_can_be_read_back_for_verification(): void {
		$secret = str_repeat( 'c', 64 );

		Functions\when( 'get_option' )->justReturn(
			array(
				'theme-demo-theme' => array(
					'id'             => 'theme-demo-theme',
					'type'           => 'theme',
					'slug'           => 'demo-theme',
					'webhook_secret' => \Puck_Secret_Vault::encrypt( $secret ),
				),
			)
		);

		$this->assertSame( $secret, ( new \Puck_Repository_Registry() )->get_decrypted_webhook_secret( 'theme-demo-theme' ) );
	}
}
