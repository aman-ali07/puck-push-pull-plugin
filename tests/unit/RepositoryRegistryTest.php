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
		Functions\when( 'untrailingslashit' )->alias(
			static function ( $value ) {
				return rtrim( (string) $value, '/\\' );
			}
		);
		Functions\when( 'wp_normalize_path' )->alias( 'puck_test_normalize_path' );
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

	/**
	 * A successful deploy must re-baseline the manifest to the tree on disk.
	 *
	 * Only a push used to write a baseline, so the first push after an inbound
	 * deploy reported the entire deployed tree as local changes and committed it
	 * straight back to the branch it had just come from (TASK-67).
	 */
	public function test_refresh_manifest_records_the_deployed_tree(): void {
		$dir = sys_get_temp_dir() . '/puck-refresh-' . bin2hex( random_bytes( 4 ) );
		mkdir( $dir );

		$scanner = new class() extends \Puck_Manifest_Scanner {
			/**
			 * Recorded save_manifest() calls.
			 *
			 * @var array<int, array>
			 */
			public $saved = array();

			/**
			 * @param string $root_dir Entity directory.
			 * @return array<string, string>
			 */
			public function scan_directory( $root_dir ) {
				return array( 'style.css' => 'hash-1' );
			}

			/**
			 * @param string $repo_id    Repository ID.
			 * @param string $commit_sha Revision.
			 * @param array  $files_map  Scanned tree.
			 * @return bool
			 */
			public function save_manifest( $repo_id, $commit_sha, array $files_map ) {
				$this->saved[] = array( $repo_id, $commit_sha, $files_map );

				return true;
			}
		};

		Functions\when( 'get_option' )->justReturn(
			array(
				'theme-demo' => array(
					'id'   => 'theme-demo',
					'type' => 'theme',
					'slug' => 'demo',
				),
			)
		);

		$registry = $this->registry_in( $dir, $scanner );
		$registry->refresh_manifest( 'theme-demo', 'sha999' );

		rmdir( $dir );

		$this->assertSame(
			array( array( 'theme-demo', 'sha999', array( 'style.css' => 'hash-1' ) ) ),
			$scanner->saved,
			'The deployed tree must become the baseline, stamped with the deployed revision.'
		);
	}

	/**
	 * An entity that scans as no files is the "renamed folder" accident, not a
	 * baseline: saving it would make the next push empty the remote.
	 */
	public function test_refresh_manifest_refuses_an_empty_tree(): void {
		$dir = sys_get_temp_dir() . '/puck-refresh-' . bin2hex( random_bytes( 4 ) );
		mkdir( $dir );

		$scanner = new class() extends \Puck_Manifest_Scanner {
			/**
			 * Recorded save_manifest() calls.
			 *
			 * @var array<int, array>
			 */
			public $saved = array();

			/**
			 * How many times the directory was scanned.
			 *
			 * @var int
			 */
			public $scans = 0;

			/**
			 * @param string $root_dir Entity directory.
			 * @return array<string, string>
			 */
			public function scan_directory( $root_dir ) {
				++$this->scans;

				return array();
			}

			/**
			 * @param string $repo_id    Repository ID.
			 * @param string $commit_sha Revision.
			 * @param array  $files_map  Scanned tree.
			 * @return bool
			 */
			public function save_manifest( $repo_id, $commit_sha, array $files_map ) {
				$this->saved[] = array( $repo_id, $commit_sha, $files_map );

				return true;
			}
		};

		Functions\when( 'get_option' )->justReturn(
			array(
				'theme-demo' => array(
					'id'   => 'theme-demo',
					'type' => 'theme',
					'slug' => 'demo',
				),
			)
		);

		$registry = $this->registry_in( $dir, $scanner );
		$registry->refresh_manifest( 'theme-demo', 'sha999' );

		rmdir( $dir );

		$this->assertSame( 1, $scanner->scans, 'The refusal must come from the empty scan, not from an earlier early return.' );
		$this->assertSame( array(), $scanner->saved, 'An empty scan must never replace the baseline.' );
	}

	/**
	 * The baseline must describe what the *package* installed, not everything that
	 * happens to be in the directory. A local-only file present when the deploy
	 * landed would otherwise be adopted as "already synced" and never pushed.
	 */
	public function test_refresh_manifest_records_only_the_paths_the_package_contained(): void {
		$dir = sys_get_temp_dir() . '/puck-refresh-' . bin2hex( random_bytes( 4 ) );
		mkdir( $dir );
		file_put_contents( $dir . '/demo.php', '<?php // shipped in the package' );
		file_put_contents( $dir . '/local-debug.php', '<?php // only ever on this site' );

		$scanner = new class() extends \Puck_Manifest_Scanner {
			/**
			 * Recorded save_manifest() calls.
			 *
			 * @var array<int, array>
			 */
			public $saved = array();

			/**
			 * @param string $repo_id    Repository ID.
			 * @param string $commit_sha Revision.
			 * @param array  $files_map  Baseline to store.
			 * @return bool
			 */
			public function save_manifest( $repo_id, $commit_sha, array $files_map ) {
				$this->saved[] = array( $repo_id, $commit_sha, $files_map );

				return true;
			}
		};

		Functions\when( 'get_option' )->justReturn(
			array(
				'theme-demo' => array(
					'id'   => 'theme-demo',
					'type' => 'theme',
					'slug' => 'demo',
				),
			)
		);

		$this->registry_in( $dir, $scanner )->refresh_manifest( 'theme-demo', 'sha999', array( 'demo.php' ) );

		$expected = array( 'demo.php' => hash_file( 'sha256', $dir . '/demo.php' ) );

		unlink( $dir . '/demo.php' );
		unlink( $dir . '/local-debug.php' );
		rmdir( $dir );

		$this->assertSame( array( array( 'theme-demo', 'sha999', $expected ) ), $scanner->saved );
		$this->assertArrayNotHasKey( 'local-debug.php', $scanner->saved[0][2], 'A local-only file must stay visible as a change, not be adopted.' );
	}

	/**
	 * A package list that matches nothing on disk described a different layout than
	 * the one installed. Falling back to the full scan is the previous, looser
	 * behaviour — better than a stale baseline — but it must not be silent.
	 */
	public function test_refresh_manifest_falls_back_to_the_full_scan_and_audits_it(): void {
		$dir = sys_get_temp_dir() . '/puck-refresh-' . bin2hex( random_bytes( 4 ) );
		mkdir( $dir );
		file_put_contents( $dir . '/demo.php', '<?php // shipped in the package' );

		$scanner = new class() extends \Puck_Manifest_Scanner {
			/**
			 * Recorded save_manifest() calls.
			 *
			 * @var array<int, array>
			 */
			public $saved = array();

			/**
			 * @param string $repo_id    Repository ID.
			 * @param string $commit_sha Revision.
			 * @param array  $files_map  Baseline to store.
			 * @return bool
			 */
			public function save_manifest( $repo_id, $commit_sha, array $files_map ) {
				$this->saved[] = array( $repo_id, $commit_sha, $files_map );

				return true;
			}
		};

		Functions\when( 'get_option' )->justReturn(
			array(
				'theme-demo' => array(
					'id'   => 'theme-demo',
					'type' => 'theme',
					'slug' => 'demo',
				),
			)
		);

		$this->registry_in( $dir, $scanner )->refresh_manifest( 'theme-demo', 'sha999', array( 'not-in-the-tree.php' ) );

		$expected = array( 'demo.php' => hash_file( 'sha256', $dir . '/demo.php' ) );

		unlink( $dir . '/demo.php' );
		rmdir( $dir );

		$this->assertSame( array( array( 'theme-demo', 'sha999', $expected ) ), $scanner->saved, 'A mismatch must not leave a stale baseline behind.' );

		$messages = array_column( array_column( $this->wpdb->inserts, 'data' ), 'message' );
		$this->assertNotEmpty( $messages );
		$this->assertStringContainsString( 'fell back to the deployed directory', (string) end( $messages ) );
	}

	/**
	 * A rollback must leave the baseline describing the tree it restored.
	 *
	 * Otherwise the next scheduled push sees the restored files as local changes
	 * and commits a revert of the branch the operator just rolled back from
	 * (ISSUE-31).
	 */
	public function test_rollback_rebaselines_the_restored_tree(): void {
		$dir = sys_get_temp_dir() . '/puck-rollback-' . bin2hex( random_bytes( 4 ) );
		mkdir( $dir );
		file_put_contents( $dir . '/.gitcommit', "snapsha\n" );

		$scanner = new class() extends \Puck_Manifest_Scanner {
			/**
			 * Recorded save_manifest() calls.
			 *
			 * @var array<int, array>
			 */
			public $saved = array();

			/**
			 * @param string $root_dir Entity directory.
			 * @return array<string, string>
			 */
			public function scan_directory( $root_dir ) {
				return array( 'style.css' => 'hash-1' );
			}

			/**
			 * @param string $repo_id    Repository ID.
			 * @param string $commit_sha Revision.
			 * @param array  $files_map  Scanned tree.
			 * @return bool
			 */
			public function save_manifest( $repo_id, $commit_sha, array $files_map ) {
				$this->saved[] = array( $repo_id, $commit_sha, $files_map );

				return true;
			}
		};

		Functions\when( 'get_option' )->justReturn(
			array(
				'theme-demo' => array(
					'id'                => 'theme-demo',
					'type'              => 'theme',
					'slug'              => 'demo',
					'last_deployed_sha' => 'rolledbackfrom',
				),
			)
		);

		$saved_options = array();
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) use ( &$saved_options ) {
				$saved_options[ $name ] = $value;

				return true;
			}
		);

		$written = $this->registry_in( $dir, $scanner )->rebaseline_after_rollback( 'theme-demo' );

		unlink( $dir . '/.gitcommit' );
		rmdir( $dir );

		$this->assertTrue( $written );
		$this->assertSame(
			array( array( 'theme-demo', 'snapsha', array( 'style.css' => 'hash-1' ) ) ),
			$scanner->saved,
			'The restored tree must become the baseline, stamped with the revision its own snapshot carries.'
		);
		$this->assertSame(
			'snapsha',
			$saved_options['puck_repositories']['theme-demo']['last_deployed_sha'],
			'The record must name the revision that is back on disk.'
		);
	}

	/**
	 * A snapshot taken before the plugin ever stamped a deploy carries no revision.
	 *
	 * The tree still has to be recorded, or the baseline stays on the revision
	 * that was rolled back; the record keeps the revision it had rather than
	 * inventing one.
	 */
	public function test_rollback_without_a_stamp_still_records_the_restored_tree(): void {
		$dir = sys_get_temp_dir() . '/puck-rollback-' . bin2hex( random_bytes( 4 ) );
		mkdir( $dir );

		$scanner = new class() extends \Puck_Manifest_Scanner {
			/**
			 * Recorded save_manifest() calls.
			 *
			 * @var array<int, array>
			 */
			public $saved = array();

			/**
			 * @param string $root_dir Entity directory.
			 * @return array<string, string>
			 */
			public function scan_directory( $root_dir ) {
				return array( 'style.css' => 'hash-1' );
			}

			/**
			 * @param string $repo_id    Repository ID.
			 * @param string $commit_sha Revision.
			 * @param array  $files_map  Scanned tree.
			 * @return bool
			 */
			public function save_manifest( $repo_id, $commit_sha, array $files_map ) {
				$this->saved[] = array( $repo_id, $commit_sha, $files_map );

				return true;
			}
		};

		Functions\when( 'get_option' )->justReturn(
			array(
				'theme-demo' => array(
					'id'                => 'theme-demo',
					'type'              => 'theme',
					'slug'              => 'demo',
					'last_deployed_sha' => 'rolledbackfrom',
				),
			)
		);
		Functions\expect( 'update_option' )->never();

		$written = $this->registry_in( $dir, $scanner )->rebaseline_after_rollback( 'theme-demo' );

		rmdir( $dir );

		$this->assertTrue( $written );
		$this->assertSame( array( array( 'theme-demo', 'rolledbackfrom', array( 'style.css' => 'hash-1' ) ) ), $scanner->saved );
	}

	/**
	 * A database that refuses the write must not look like a refreshed baseline.
	 */
	public function test_refresh_manifest_reports_a_failed_write(): void {
		$dir = sys_get_temp_dir() . '/puck-refresh-' . bin2hex( random_bytes( 4 ) );
		mkdir( $dir );

		$scanner = new class() extends \Puck_Manifest_Scanner {
			/**
			 * @param string $root_dir Entity directory.
			 * @return array<string, string>
			 */
			public function scan_directory( $root_dir ) {
				return array( 'style.css' => 'hash-1' );
			}

			/**
			 * @param string $repo_id    Repository ID.
			 * @param string $commit_sha Revision.
			 * @param array  $files_map  Scanned tree.
			 * @return bool
			 */
			public function save_manifest( $repo_id, $commit_sha, array $files_map ) {
				return false;
			}
		};

		Functions\when( 'get_option' )->justReturn(
			array(
				'theme-demo' => array(
					'id'   => 'theme-demo',
					'type' => 'theme',
					'slug' => 'demo',
				),
			)
		);

		$written = $this->registry_in( $dir, $scanner )->refresh_manifest( 'theme-demo', 'sha999' );

		rmdir( $dir );

		$this->assertFalse( $written, 'A failed write leaves the previous baseline in place and must say so.' );
	}

	/**
	 * Builds a registry whose entity path and scanner are controlled by the test.
	 *
	 * @param string $dir     Entity directory.
	 * @param object $scanner Manifest scanner double.
	 * @return Puck_Repository_Registry
	 */
	private function registry_in( string $dir, $scanner ) {
		return new class( $dir, $scanner ) extends \Puck_Repository_Registry {
			/**
			 * Entity directory.
			 *
			 * @var string
			 */
			private $dir;

			/**
			 * @param string $dir     Entity directory.
			 * @param object $scanner Manifest scanner double.
			 */
			public function __construct( $dir, $scanner ) {
				parent::__construct( $scanner );
				$this->dir = $dir;
			}

			/**
			 * @param array $repo Repository record.
			 * @return string
			 */
			public function get_entity_path( array $repo ) {
				return $this->dir;
			}
		};
	}
}
