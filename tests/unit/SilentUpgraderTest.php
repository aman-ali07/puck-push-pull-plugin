<?php
/**
 * Unit tests for Puck_Silent_Upgrader.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Unit;

use Brain\Monkey\Functions;
use Puck\Tests\Support\WpdbStub;
use Puck\Tests\TestCase;

final class SilentUpgraderTest extends TestCase {

	/** @var WpdbStub */
	private $wpdb;

	protected function setUp(): void {
		parent::setUp();

		$this->wpdb      = new WpdbStub();
		$GLOBALS['wpdb'] = $this->wpdb;

		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_textarea_field' )->returnArg();
		// The per-target operation lock calls wp_cache_delete() around its direct SQL.
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'current_time' )->justReturn( '2026-11-06 12:00:00' );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'wp_clean_themes_cache' )->justReturn( true );
		Functions\when( 'wp_clean_plugins_cache' )->justReturn( true );
	}

	public function test_upgrade_aborts_with_error_when_backup_fails(): void {
		$registry = new class() extends \Puck_Repository_Registry {
			public function get_by_slug( $slug, $type = null ) {
				return array(
					'id'              => 'theme-' . $slug,
					'type'            => null === $type ? 'theme' : $type,
					'slug'            => $slug,
					'last_commit_sha' => 'abc123',
				);
			}
		};

		$backup = new class() extends \Puck_Backup_Manager {
			public function create_snapshot( $slug, $type = 'theme' ) {
				return new \WP_Error( 'puck_no_ziparchive', 'ZipArchive extension is missing.' );
			}
		};

		$upgrader = new \Puck_Silent_Upgrader( $registry, $backup );
		$result   = $upgrader->upgrade( 'demo-theme', 'theme' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_backup_failed', $result->get_error_code() );
		$this->assertStringContainsString( 'ZipArchive extension is missing.', $result->get_error_message() );
		$this->assertSame( 'puck_no_ziparchive', $result->get_error_data()['backup_error'] );

		$this->assertCount( 1, $this->wpdb->inserts );
		$row = $this->wpdb->inserts[0]['data'];
		$this->assertSame( 'failed', $row['status'] );
		$this->assertStringContainsString( 'Deployment aborted', $row['message'] );
	}

	/**
	 * Clears the scripted upgrader result between tests.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['puck_test_upgrade_result'] );

		parent::tearDown();
	}

	/**
	 * Builds a registry double rooted at a real temporary directory.
	 *
	 * `get_entity_path()` is the only registry call the rollback path needs, and a
	 * real directory keeps the test honest about what the restore would touch.
	 *
	 * @param string $dir Entity directory.
	 * @return Puck_Repository_Registry
	 */
	private function registry_at( string $dir, array $states = array() ) {
		return new class( $dir, $states ) extends \Puck_Repository_Registry {
			/**
			 * Entity directory.
			 *
			 * @var string
			 */
			private $dir;

			/**
			 * Revision states the repo reports.
			 *
			 * @var array
			 */
			private $states;

			/**
			 * Revisions the upgrader recorded.
			 *
			 * @var array
			 */
			public $revisions = array();

			/**
			 * Manifest re-baselines the upgrader requested.
			 *
			 * @var array
			 */
			public $manifests = array();

			/**
			 * Re-baselines requested after a rollback restored a snapshot.
			 *
			 * @var array<int, string>
			 */
			public $rebaselines = array();

			/**
			 * @param string $dir    Entity directory.
			 * @param array  $states Revision states.
			 */
			public function __construct( $dir, $states = array() ) {
				$this->dir    = $dir;
				$this->states = $states;
			}

			/**
			 * @param string      $slug Slug.
			 * @param string|null $type Entity type.
			 * @return array
			 */
			public function get_by_slug( $slug, $type = null ) {
				return array_merge(
					array(
						'id'              => 'theme-' . $slug,
						'type'            => null === $type ? 'theme' : $type,
						'slug'            => $slug,
						'last_commit_sha' => 'abc123',
					),
					$this->states
				);
			}

			/**
			 * @param array $repo Repository record.
			 * @return string
			 */
			public function get_entity_path( array $repo ) {
				return $this->dir;
			}

			/**
			 * Records nothing: this double exists to isolate the upgrader from option
			 * storage, and Brain Monkey has no `get_option` stub in these tests.
			 *
			 * @param string $id        Repository ID.
			 * @param array  $revisions Revision states.
			 * @return bool
			 */
			public function record_revisions( $id, array $revisions ) {
				$this->revisions[] = $revisions;

				return true;
			}

			/**
			 * Records the requested re-baseline without touching the manifest table.
			 *
			 * @param string             $id    Repository ID.
			 * @param string             $sha   Deployed revision.
			 * @param array<int, string> $paths Package paths, when known.
			 * @return void
			 */
			public function refresh_manifest( $id, $sha, array $paths = array() ) {
				$this->manifests[] = array( $id, $sha, $paths );
			}

			/**
			 * Records a post-rollback re-baseline without touching option storage.
			 *
			 * @param string $id Repository ID.
			 * @return bool
			 */
			public function rebaseline_after_rollback( $id ) {
				$this->rebaselines[] = $id;

				return true;
			}
		};
	}

	/**
	 * A legacy record with no revision at all still installs files. Skipping the
	 * baseline in that case makes the next push commit the deployed tree back.
	 */
	public function test_a_deploy_without_a_resolvable_sha_still_refreshes_the_manifest(): void {
		$dir = sys_get_temp_dir() . '/puck-nosha-' . uniqid();
		mkdir( $dir );
		file_put_contents( $dir . '/style.css', "/*\nTheme Name: Demo\nVersion: 1.0.0\n*/\n" );

		$registry = $this->registry_at(
			$dir,
			array(
				'remote_head_sha' => '',
				'last_commit_sha' => '',
			)
		);
		$backup   = new class() extends \Puck_Backup_Manager {
			/**
			 * @param string $slug Slug.
			 * @param string $type Entity type.
			 * @return string
			 */
			public function create_snapshot( $slug, $type = 'theme' ) {
				return '/tmp/puck-demo-theme.zip';
			}
		};

		$GLOBALS['puck_test_upgrade_result'] = true;
		$result = ( new \Puck_Silent_Upgrader( $registry, $backup ) )->upgrade( 'demo-theme', 'theme' );

		$this->assertTrue( $result );
		$this->assertCount( 1, $registry->manifests, 'The installed tree must become the baseline even without a SHA.' );

		unlink( $dir . '/style.css' );
		unlink( $dir . '/.gitcommit' );
		rmdir( $dir );
	}

	/**
	 * A crash later in the same request must not roll back a deploy that already
	 * succeeded, so the guard armed at snapshot time has to be disarmed on exit.
	 */
	public function test_a_finished_deploy_disarms_the_fatal_rollback_guard(): void {
		$dir = sys_get_temp_dir() . '/puck-disarm-' . uniqid();
		mkdir( $dir );
		file_put_contents( $dir . '/style.css', "/*\nTheme Name: Demo\nVersion: 1.0.0\n*/\n" );

		$property = new \ReflectionProperty( \Puck_Backup_Manager::class, 'active_upgrade' );
		$property->setAccessible( true );
		$property->setValue(
			null,
			array(
				'slug'        => 'demo-theme',
				'type'        => 'theme',
				'source_dir'  => $dir,
				'backup_path' => '/tmp/puck-demo-theme.zip',
			)
		);

		$backup = new class() extends \Puck_Backup_Manager {
			/**
			 * @param string $slug Slug.
			 * @param string $type Entity type.
			 * @return string
			 */
			public function create_snapshot( $slug, $type = 'theme' ) {
				return '/tmp/puck-demo-theme.zip';
			}
		};

		$GLOBALS['puck_test_upgrade_result'] = true;
		$result = ( new \Puck_Silent_Upgrader( $this->registry_at( $dir ), $backup ) )->upgrade( 'demo-theme', 'theme' );

		$this->assertTrue( $result );
		$this->assertSame( array(), $property->getValue(), 'The guard must be disarmed once the deploy is finished.' );

		unlink( $dir . '/style.css' );
		unlink( $dir . '/.gitcommit' );
		rmdir( $dir );
	}

	/**
	 * A deploy installs the remote branch head, which is not necessarily what this
	 * install last pushed. Recording the pushed SHA as the deployed one made a
	 * local push look like an up-to-date deploy and could hide a real update.
	 */
	public function test_deploy_records_the_remote_head_as_the_deployed_revision(): void {
		$dir = sys_get_temp_dir() . '/puck-deployed-' . uniqid();
		mkdir( $dir );
		file_put_contents( $dir . '/style.css', "/*\nTheme Name: Demo\nVersion: 1.0.0\n*/\n" );

		$backup = new class() extends \Puck_Backup_Manager {
			/**
			 * @param string $slug Slug.
			 * @param string $type Entity type.
			 * @return string
			 */
			public function create_snapshot( $slug, $type = 'theme' ) {
				return '/tmp/puck-demo-theme.zip';
			}
		};

		$registry = $this->registry_at(
			$dir,
			array(
				'remote_head_sha'   => 'remote999',
				'last_pushed_sha'   => 'pushed111',
				'last_deployed_sha' => 'deployed111',
			)
		);

		$result = ( new \Puck_Silent_Upgrader( $registry, $backup ) )->upgrade( 'demo-theme', 'theme' );

		$this->assertTrue( $result );
		$this->assertSame( 'remote999', trim( (string) file_get_contents( $dir . '/.gitcommit' ) ), 'The stamp must record what is on disk, not what was pushed.' );
		$this->assertSame( array( array( 'deployed' => 'remote999' ) ), $registry->revisions, 'Only the deployed state may be recorded by a deploy.' );
		$this->assertSame(
			array( array( 'theme-demo-theme', 'remote999', array() ) ),
			$registry->manifests,
			'The deployed tree must become the baseline, or the next push commits it straight back. The fixture upgrader never stages a package, so no file list is available.'
		);

		unlink( $dir . '/style.css' );
		unlink( $dir . '/.gitcommit' );
		rmdir( $dir );
	}

	/**
	 * A failed upgrade must restore the pre-deployment snapshot, not just return
	 * an error — otherwise a partial write is left live on disk.
	 */
	public function test_failed_upgrade_restores_the_pre_deployment_snapshot(): void {
		$dir = sys_get_temp_dir() . '/puck-rollback-' . uniqid();
		mkdir( $dir );

		$backup = new class() extends \Puck_Backup_Manager {
			/**
			 * Recorded restore calls.
			 *
			 * @var array<int, array{0: string, 1: string}>
			 */
			public $restored = array();

			/**
			 * @param string $slug Slug.
			 * @param string $type Entity type.
			 * @return string
			 */
			public function create_snapshot( $slug, $type = 'theme' ) {
				return '/tmp/puck-demo-theme.zip';
			}

			/**
			 * @param string $backup_zip Snapshot path.
			 * @param string $destination Target directory.
			 * @return bool
			 */
			public function restore_snapshot( $backup_zip, $destination ) {
				$this->restored[] = array( $backup_zip, $destination );

				return true;
			}
		};

		$GLOBALS['puck_test_upgrade_result'] = new \WP_Error( 'puck_download_failed', 'Download failed.' );

		$registry = $this->registry_at( $dir );
		$result   = ( new \Puck_Silent_Upgrader( $registry, $backup ) )->upgrade( 'demo-theme', 'theme' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_download_failed', $result->get_error_code(), 'The original error must survive the rollback unchanged.' );

		$this->assertCount( 1, $backup->restored, 'A failed deploy must restore the snapshot exactly once.' );
		$this->assertSame( '/tmp/puck-demo-theme.zip', $backup->restored[0][0] );
		$this->assertSame( $dir, $backup->restored[0][1], 'The restore must target the entity directory.' );
		$this->assertSame(
			array( 'theme-demo-theme' ),
			$registry->rebaselines,
			'The manifest must describe the restored tree, or auto-push commits a revert of the shared branch.'
		);

		$row = $this->wpdb->inserts[0]['data'];
		$this->assertSame( 'failed', $row['status'] );
		$this->assertStringContainsString( 'rolled back', $row['message'] );

		rmdir( $dir );
	}

	/**
	 * WordPress only documents `true` as success, but `WP_Upgrader::run()` can
	 * return `false` and the plugin upgrader passes it through unchanged. An
	 * end-to-end run against the real upgrader proved this path was reported as a
	 * successful deploy: the files were untouched, yet `.gitcommit` was stamped
	 * with a revision that was never written. A no-op must fail loudly.
	 */
	public function test_a_no_op_upgrade_is_not_reported_as_a_deploy(): void {
		$dir = sys_get_temp_dir() . '/puck-noop-' . uniqid();
		mkdir( $dir );

		$backup = new class() extends \Puck_Backup_Manager {
			/**
			 * @var array
			 */
			public $restored = array();

			/**
			 * @param string $slug Slug.
			 * @param string $type Entity type.
			 * @return string
			 */
			public function create_snapshot( $slug, $type = 'theme' ) {
				return '/tmp/puck-demo-theme.zip';
			}

			/**
			 * @param string $backup_zip Snapshot path.
			 * @param string $destination Target directory.
			 * @return bool
			 */
			public function restore_snapshot( $backup_zip, $destination ) {
				$this->restored[] = array( $backup_zip, $destination );

				return true;
			}
		};

		$GLOBALS['puck_test_upgrade_result'] = false;

		$result = ( new \Puck_Silent_Upgrader( $this->registry_at( $dir ), $backup ) )->upgrade( 'demo-theme', 'theme' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_deploy_incomplete', $result->get_error_code() );
		$this->assertCount( 1, $backup->restored, 'A deploy that replaced nothing must still restore the snapshot it took.' );

		$row = $this->wpdb->inserts[0]['data'];
		$this->assertSame( 'failed', $row['status'] );
		$this->assertStringContainsString( 'rolled back', $row['message'] );

		rmdir( $dir );
	}

	/**
	 * When the rollback itself fails the operator must be told to intervene; a
	 * silent failure here would leave a broken entity with no recovery point.
	 */
	public function test_failed_rollback_is_reported_as_requiring_manual_restore(): void {
		$dir = sys_get_temp_dir() . '/puck-rollback-' . uniqid();
		mkdir( $dir );

		$backup = new class() extends \Puck_Backup_Manager {
			/**
			 * @param string $slug Slug.
			 * @param string $type Entity type.
			 * @return string
			 */
			public function create_snapshot( $slug, $type = 'theme' ) {
				return '/tmp/puck-demo-theme.zip';
			}

			/**
			 * @param string $backup_zip Snapshot path.
			 * @param string $destination Target directory.
			 * @return \WP_Error
			 */
			public function restore_snapshot( $backup_zip, $destination ) {
				return new \WP_Error( 'puck_zip_open_failed', 'Could not open backup archive for restoration.' );
			}
		};

		$GLOBALS['puck_test_upgrade_result'] = new \WP_Error( 'puck_download_failed', 'Download failed.' );

		$result = ( new \Puck_Silent_Upgrader( $this->registry_at( $dir ), $backup ) )->upgrade( 'demo-theme', 'theme' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_download_failed', $result->get_error_code() );

		$row = $this->wpdb->inserts[0]['data'];
		$this->assertSame( 'failed', $row['status'] );
		$this->assertStringContainsString( 'Manual restore required', $row['message'] );
		$this->assertStringContainsString( 'puck-demo-theme.zip', $row['message'], 'The operator needs to know which archive to restore from.' );

		rmdir( $dir );
	}

	/**
	 * Backup double that records restores without touching the filesystem.
	 *
	 * @return \Puck_Backup_Manager
	 */
	private function snapshot_double() {
		return new class() extends \Puck_Backup_Manager {
			/**
			 * Recorded restores.
			 *
			 * @var array<int, array{0: string, 1: string}>
			 */
			public $restored = array();

			/**
			 * @param string $slug Slug.
			 * @param string $type Entity type.
			 * @return string
			 */
			public function create_snapshot( $slug, $type = 'theme' ) {
				return '/tmp/puck-snapshot.zip';
			}

			/**
			 * @param string $backup_zip Snapshot path.
			 * @param string $destination Target directory.
			 * @return bool
			 */
			public function restore_snapshot( $backup_zip, $destination ) {
				$this->restored[] = array( $backup_zip, $destination );

				return true;
			}
		};
	}

	/**
	 * A package with the wrong internal structure extracts "successfully" but
	 * cannot be loaded by WordPress. Without this check the site is left with a
	 * broken theme and a report saying the deploy worked.
	 */
	/**
	 * A failed filesystem init is permanent for automated deploys: WordPress
	 * cannot render the credential form on a REST or webhook request, so every
	 * retry fails identically. The message must therefore name the fix.
	 */
	public function test_filesystem_failure_names_the_configuration_fix(): void {
		$registry = new class() extends \Puck_Repository_Registry {
			public function get_by_slug( $slug, $type = null ) {
				return array(
					'id'              => 'theme-' . $slug,
					'type'            => null === $type ? 'theme' : $type,
					'slug'            => $slug,
					'last_commit_sha' => 'abc123',
				);
			}
		};

		$backup = new class() extends \Puck_Backup_Manager {
			public function create_snapshot( $slug, $type = 'theme' ) {
				return 'snapshot.zip';
			}
		};

		Functions\when( 'WP_Filesystem' )->justReturn( false );
		$GLOBALS['puck_test_fs_method'] = 'ftpext';

		$upgrader = new \Puck_Silent_Upgrader( $registry, $backup );
		$result   = $upgrader->upgrade( 'demo-theme', 'theme' );

		unset( $GLOBALS['puck_test_fs_method'] );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_fs_init_failure', $result->get_error_code() );
		$this->assertStringContainsString( 'FS_METHOD', $result->get_error_message(), 'Operators need the actual fix, not a generic message.' );
		$this->assertStringContainsString( 'ftpext', $result->get_error_message(), 'The detected method belongs in the message.' );
		$this->assertCount( 0, $this->wpdb->inserts, 'Nothing was attempted, so nothing should be logged as an attempt.' );
	}

	public function test_theme_without_style_css_is_rolled_back(): void {
		$dir = sys_get_temp_dir() . '/puck-health-' . uniqid();
		mkdir( $dir );

		$backup                              = $this->snapshot_double();
		$GLOBALS['puck_test_upgrade_result'] = true;

		$result = ( new \Puck_Silent_Upgrader( $this->registry_at( $dir ), $backup ) )->upgrade( 'demo-theme', 'theme' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_deploy_unhealthy', $result->get_error_code() );
		$this->assertStringContainsString( 'style.css', $result->get_error_message() );
		$this->assertCount( 1, $backup->restored, 'An unhealthy deploy must restore the warm snapshot.' );
		$this->assertSame( 'failed', $this->wpdb->inserts[0]['data']['status'] );

		rmdir( $dir );
	}

	/**
	 * A style.css without a Theme Name header is not a loadable theme either;
	 * presence of the file alone would be too weak a check.
	 */
	public function test_theme_with_style_css_but_no_header_is_rolled_back(): void {
		$dir = sys_get_temp_dir() . '/puck-health-' . uniqid();
		mkdir( $dir );
		file_put_contents( $dir . '/style.css', "body { color: red; }\n" );

		$backup                              = $this->snapshot_double();
		$GLOBALS['puck_test_upgrade_result'] = true;

		$result = ( new \Puck_Silent_Upgrader( $this->registry_at( $dir ), $backup ) )->upgrade( 'demo-theme', 'theme' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_deploy_unhealthy', $result->get_error_code() );
		$this->assertStringContainsString( 'Theme Name', $result->get_error_message() );

		unlink( $dir . '/style.css' );
		rmdir( $dir );
	}

	/**
	 * The happy path must not be disturbed: a valid theme is accepted and no
	 * rollback fires.
	 */
	public function test_healthy_theme_completes_without_rollback(): void {
		$dir = sys_get_temp_dir() . '/puck-health-' . uniqid();
		mkdir( $dir );
		file_put_contents( $dir . '/style.css', "/*\nTheme Name: Demo Theme\nVersion: 1.0\n*/\n" );

		$backup                              = $this->snapshot_double();
		$GLOBALS['puck_test_upgrade_result'] = true;

		$result = ( new \Puck_Silent_Upgrader( $this->registry_at( $dir ), $backup ) )->upgrade( 'demo-theme', 'theme' );

		$this->assertTrue( $result, 'A structurally valid theme must deploy.' );
		$this->assertCount( 0, $backup->restored, 'A healthy deploy must not roll back.' );
		$this->assertFileExists( $dir . '/.gitcommit' );

		unlink( $dir . '/style.css' );
		unlink( $dir . '/.gitcommit' );
		rmdir( $dir );
	}

	/**
	 * A plugin directory with no PHP file cannot be a plugin.
	 */
	public function test_plugin_without_php_file_is_rolled_back(): void {
		$dir = sys_get_temp_dir() . '/puck-health-' . uniqid();
		mkdir( $dir );
		file_put_contents( $dir . '/readme.txt', "Nothing to load.\n" );

		$registry = new class( $dir ) extends \Puck_Repository_Registry {
			/**
			 * @var string
			 */
			private $dir;

			/**
			 * @param string $dir Entity directory.
			 */
			public function __construct( $dir ) {
				$this->dir = $dir;
			}

			/**
			 * @param string      $slug Slug.
			 * @param string|null $type Entity type.
			 * @return array
			 */
			public function get_by_slug( $slug, $type = null ) {
				return array(
					'id'              => 'plugin-' . $slug,
					'type'            => 'plugin',
					'slug'            => $slug,
					'last_commit_sha' => 'abc123',
				);
			}

			/**
			 * @param array $repo Repository record.
			 * @return string
			 */
			public function get_entity_path( array $repo ) {
				return $this->dir;
			}

			/**
			 * @param array $repo Repository record.
			 * @return string
			 */
			public function resolve_plugin_file( array $repo ) {
				return 'demo-plugin/demo-plugin.php';
			}
		};

		$backup                              = $this->snapshot_double();
		$GLOBALS['puck_test_upgrade_result'] = true;

		$result = ( new \Puck_Silent_Upgrader( $registry, $backup ) )->upgrade( 'demo-plugin', 'plugin' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_deploy_unhealthy', $result->get_error_code() );
		$this->assertCount( 1, $backup->restored );

		unlink( $dir . '/readme.txt' );
		rmdir( $dir );
	}
}
