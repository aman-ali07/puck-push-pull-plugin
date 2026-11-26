<?php
/**
 * Update evaluation tests.
 *
 * The native update transient is the only place where a remote revision becomes
 * an installable WordPress update. These tests pin that an update is advertised
 * only when the plugin can actually hand WordPress a package to install.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Unit;

use Brain\Monkey\Functions;
use Puck\Tests\TestCase;

/**
 * Guards the branch-channel update decision.
 */
final class UpdateManagerTest extends TestCase {

	/**
	 * Provider double whose archive result can be flipped per test.
	 *
	 * @var object
	 */
	private $provider;

	/**
	 * Manager under test, with version/commit detection isolated.
	 *
	 * @var \Puck_Update_Manager
	 */
	private $manager;

	/**
	 * Tracked repository record.
	 *
	 * @var array<string, string>
	 */
	private $repo;

	/**
	 * Provider registered before the test, restored on tear down.
	 *
	 * @var object|null
	 */
	private $original_provider;

	/**
	 * Builds the doubles and scripted repository.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );

		$this->provider = new class() {
			/**
			 * Branch head returned to the manager.
			 *
			 * @var array|object|\WP_Error
			 */
			public $commit = array(
				'sha'       => 'abc123def456',
				'timestamp' => 1700000000,
			);

			/**
			 * Archive result returned to the manager.
			 *
			 * @var array|object|\WP_Error
			 */
			public $archive = array( 'url' => 'https://example.test/package.zip' );

			/**
			 * @param array  $config Repository config (unused).
			 * @param string $branch Branch name (unused).
			 * @return array|object|\WP_Error
			 */
			public function get_branch_commit( array $config, string $branch = 'main' ) {
				return $this->commit;
			}

			/**
			 * @param array  $config Repository config (unused).
			 * @param string $ref    Revision (unused).
			 * @return array|object|\WP_Error
			 */
			public function get_archive_package( array $config, string $ref = 'main' ) {
				return $this->archive;
			}

			/**
			 * Providers without release objects (CodeCommit) return a commit here.
			 *
			 * @param array $config Repository config (unused).
			 * @return array|object|\WP_Error
			 */
			public function get_latest_release( array $config ) {
				return $this->commit;
			}
		};

		// The manager resolves drivers through the global container. Patchwork
		// cannot redefine puck_push_pull() after the bootstrap loaded it, so the
		// provider map is swapped the same way PushManagerTest swaps it.
		$container             = \puck_push_pull();
		$property              = new \ReflectionProperty( \Puck_Plugin::class, 'providers' );
		$property->setAccessible( true );
		$providers              = $property->getValue( $container );
		$this->original_provider = $providers['github'];
		$providers['github']     = $this->provider;
		$property->setValue( $container, $providers );

		$this->manager = new class() extends \Puck_Update_Manager {
			/**
			 * No registry needed for the method under test.
			 */
			public function __construct() {}

			/**
			 * @param array $repo Repository record (unused).
			 * @return string
			 */
			public function detect_installed_version( array $repo ) {
				return '1.0.0';
			}

			/**
			 * @param array $repo Repository record (unused).
			 * @return string
			 */
			public function detect_installed_commit( array $repo ) {
				return 'older-sha';
			}
		};

		$this->repo = array(
			'id'       => 'repo-1',
			'type'     => 'plugin',
			'slug'     => 'demo-plugin',
			'provider' => 'github',
			'channel'  => 'commit',
			'branch'   => 'main',
			'repo_url' => 'https://example.test/owner/demo-plugin',
		);
	}

	/**
	 * Restores the real provider map so later tests are unaffected.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		if ( null !== $this->original_provider ) {
			$container = \puck_push_pull();
			$property  = new \ReflectionProperty( \Puck_Plugin::class, 'providers' );
			$property->setAccessible( true );
			$providers              = $property->getValue( $container );
			$providers['github']    = $this->original_provider;
			$property->setValue( $container, $providers );
			$this->original_provider = null;
		}

		parent::tearDown();
	}

	/**
	 * A package-less update would appear in wp-admin as "Update available" and
	 * then fail on click, so it must not be advertised at all.
	 *
	 * @return void
	 */
	public function test_no_update_is_advertised_when_archive_build_fails(): void {
		$this->provider->archive = new \WP_Error( 'puck_archive_failed', 'Could not build the package.' );

		$update = $this->manager->check_entity_update( $this->repo );

		$this->assertFalse( $update['has_update'], 'An undeliverable update must not be offered to WordPress.' );
		$this->assertSame( '', $update['package'] );
	}

	/**
	 * A provider with no release objects (CodeCommit) returns a commit from
	 * get_latest_release(). Without a tag_name the release channel must still
	 * compare the branch head rather than silently reporting "in sync".
	 *
	 * @return void
	 */
	public function test_a_release_channel_without_tags_falls_back_to_the_branch_commit(): void {
		$this->repo['channel'] = 'release';

		$update = $this->manager->check_entity_update( $this->repo );

		$this->assertTrue( $update['has_update'], 'A newer commit must be detected even when the provider has no release tags.' );
		$this->assertSame( 'abc123def456', $update['remote_sha'] );
	}

	/**
	 * The deliverable path must still work: a new commit with a package URL is
	 * reported as an update with a synthetic version.
	 *
	 * @return void
	 */
	public function test_a_deliverable_commit_is_advertised_with_a_package(): void {
		$update = $this->manager->check_entity_update( $this->repo );

		$this->assertTrue( $update['has_update'] );
		$this->assertSame( 'https://example.test/package.zip', $update['package'] );
		$this->assertSame( 'abc123def456', $update['remote_sha'] );
		$this->assertSame( '1.0.0.git.' . gmdate( 'Ymd.Hi', 1700000000 ), $update['new_version'] );
	}
}
