<?php
/**
 * Unit tests for Puck_Entity_Installer.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Unit;

use Brain\Monkey\Functions;
use Puck\Tests\Support\FakeProvider;
use Puck\Tests\Support\WpdbStub;
use Puck\Tests\TestCase;

/**
 * Provider double that can stage files and control the download credentials.
 */
class InstallTestProvider extends FakeProvider {

	/** @var array */
	public $connection = array( 'success' => true, 'message' => 'ok' );

	/** @var array */
	public $commit = array( 'sha' => 'abc123def456' );

	/** @var array */
	public $package = array( 'url' => 'https://example.test/repo.zip', 'headers' => array() );

	/** @var string */
	public $materialize_dir = '';

	/** @var array<string, string> */
	public $materialize_files = array();

	/** @var string 'inject' or 'strip' */
	public $auth_mode = 'inject';

	/** @var array<int, array> */
	public $filter_configs = array();

	/** @var array<int, string> */
	public $filter_urls = array();

	/** @var string Ref the installer requested the archive for. */
	public $archive_ref = '';

	/**
	 * @return string
	 */
	public function get_id() {
		return 'github';
	}

	/**
	 * @param array $config Repository configuration.
	 * @return array
	 */
	public function test_connection( array $config ) {
		return $this->connection;
	}

	/**
	 * @param array  $config Repository configuration.
	 * @param string $branch Branch name.
	 * @return array
	 */
	public function get_branch_commit( array $config, string $branch = 'main' ) {
		return $this->commit;
	}

	/**
	 * Stands in for extraction: the fixture upgrader never unpacks a ZIP.
	 *
	 * @param array  $config Repository configuration.
	 * @param string $ref    Branch or tag.
	 * @return array
	 */
	public function get_archive_package( array $config, string $ref = 'main' ) {
		$this->archive_ref = $ref;

		if ( '' !== $this->materialize_dir ) {
			if ( ! is_dir( $this->materialize_dir ) ) {
				mkdir( $this->materialize_dir, 0777, true );
			}

			foreach ( $this->materialize_files as $relative => $content ) {
				file_put_contents( $this->materialize_dir . '/' . $relative, $content );
			}
		}

		return $this->package;
	}

	/**
	 * @param array  $args   Request arguments.
	 * @param string $url    Request URL.
	 * @param array  $config Repository configuration.
	 * @return array
	 */
	public function filter_http_args( array $args, string $url, array $config ) {
		$this->filter_configs[] = $config;
		$this->filter_urls[]    = $url;

		if ( 'strip' === $this->auth_mode ) {
			unset( $args['headers']['Authorization'] );

			return $args;
		}

		$args['headers']['Authorization'] = 'Bearer ' . $config['token'];

		return $args;
	}
}

/**
 * Scanner double that records the baseline write instead of touching the DB.
 */
class InstallScanner extends \Puck_Manifest_Scanner {

	/** @var array<int, array> */
	public $saved = array();

	/** @var bool */
	public $save_result = true;

	/**
	 * @param string $repo_id    Repository ID.
	 * @param string $commit_sha Commit SHA.
	 * @param array  $files_map  File tree.
	 * @return bool
	 */
	public function save_manifest( $repo_id, $commit_sha, array $files_map ) {
		$this->saved[] = array(
			'id'   => $repo_id,
			'sha'  => $commit_sha,
			'tree' => $files_map,
		);

		return $this->save_result;
	}
}

/**
 * End-to-end installer coverage for both entity types and every failure gate.
 */
final class EntityInstallerTest extends TestCase {

	/** @var string */
	private $base;

	/** @var WpdbStub */
	private $wpdb;

	/** @var array<string, mixed> */
	private $options = array();

	/** @var \Puck_Repository_Registry */
	private $registry;

	/** @var \Puck_Entity_Config */
	private $config;

	/** @var InstallScanner */
	private $scanner;

	/** @var InstallTestProvider */
	private $provider;

	/** @var \Puck_Plugin */
	private $plugin;

	/** @var \Puck_Plugin|null */
	private $previous_plugin;

	/** @var string */
	private $archive;

	/** @var array<int, array> */
	private $downloads = array();

	/** @var \Puck_Entity_Installer|null */
	private $installer_instance = null;

	/** @var \WP_Error|null */
	private $download_error = null;

	/** @var array<int, string> */
	private $dirs = array();

	/**
	 * Builds a real filesystem sandbox with all WordPress helpers stubbed.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->base = sys_get_temp_dir() . '/puck-install-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->base . '/themes', 0777, true );
		mkdir( WP_PLUGIN_DIR, 0777, true );

		$this->wpdb         = new WpdbStub();
		$GLOBALS['wpdb']    = $this->wpdb;
		$this->options      = array();
		$this->downloads    = array();
		$this->download_error = null;
		$this->installer_instance = null;
		$this->dirs         = array();
		$GLOBALS['puck_test_install_calls'] = array();
		unset( $GLOBALS['puck_test_install_result'] );

		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_textarea_field' )->returnArg();
		Functions\when( 'sanitize_file_name' )->alias( 'puck_test_sanitize_file_name' );
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'current_time' )->justReturn( '2026-11-29 12:00:00' );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'get_theme_root' )->justReturn( $this->base . '/themes' );
		Functions\when( 'untrailingslashit' )->alias(
			static function ( $value ) {
				return rtrim( (string) $value, '/\\' );
			}
		);
		Functions\when( 'trailingslashit' )->alias(
			static function ( $value ) {
				return rtrim( (string) $value, '/\\' ) . '/';
			}
		);
		Functions\when( 'wp_normalize_path' )->alias( 'puck_test_normalize_path' );
		Functions\when( 'wp_mkdir_p' )->alias(
			static function ( $dir ) {
				return is_dir( $dir ) || mkdir( $dir, 0777, true );
			}
		);
		Functions\when( 'get_option' )->alias(
			function ( $key, $default = false ) {
				return array_key_exists( $key, $this->options ) ? $this->options[ $key ] : $default;
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( $key, $value ) {
				$this->options[ $key ] = $value;
				return true;
			}
		);
		// WP_Filesystem() comes from the upgrader fixture and returns true.
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'wp_clean_themes_cache' )->justReturn( true );
		Functions\when( 'wp_clean_plugins_cache' )->justReturn( true );

		$this->archive = $this->base . '/archive.zip';
		Functions\when( 'download_url' )->alias(
			function ( $url, $timeout = 300 ) {
				$args = array( 'headers' => array( 'Authorization' => 'Bearer initial' ) );

				// WordPress applies the scoped filter before fetching; call the
				// real callback here so the download stub sees the final args.
				if ( null !== $this->installer_instance ) {
					$args = call_user_func( array( $this->installer_instance, 'authenticate_install_download' ), $args, $url );
				}

				$this->downloads[] = array(
					'url'     => $url,
					'timeout' => $timeout,
					'args'    => $args,
				);

				return null !== $this->download_error ? $this->download_error : $this->archive;
			}
		);

		$this->scanner  = new InstallScanner();
		$this->registry = new \Puck_Repository_Registry( $this->scanner );
		$this->config   = new \Puck_Entity_Config( $this->registry );
		$this->provider = new InstallTestProvider();

		// The real puck_push_pull() returns the plugin singleton. Install a
		// boot-free container so no REST/admin subsystem is constructed.
		$this->plugin                 = new \Puck_Plugin();
		$this->plugin->registry       = $this->registry;
		$this->plugin->scanner        = $this->scanner;
		$this->plugin->silent_upgrader = new \Puck_Silent_Upgrader( $this->registry, new \Puck_Backup_Manager() );

		$providers = new \ReflectionProperty( \Puck_Plugin::class, 'providers' );
		$providers->setAccessible( true );
		$providers->setValue( $this->plugin, array( 'github' => $this->provider ) );

		$instance = new \ReflectionProperty( \Puck_Plugin::class, 'instance' );
		$instance->setAccessible( true );
		$this->previous_plugin = $instance->getValue();
		$instance->setValue( null, $this->plugin );

		$this->make_zip( $this->archive, array( 'style.css' => "/*\nTheme Name: Demo\n*/\n" ) );
	}

	/**
	 * Removes sandbox files and scripted globals.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		foreach ( $this->dirs as $dir ) {
			$this->remove_tree( $dir );
		}

		if ( is_file( $this->archive ) ) {
			unlink( $this->archive );
		}
		$this->remove_tree( $this->base );
		if ( is_dir( WP_PLUGIN_DIR ) && ! ( new \FilesystemIterator( WP_PLUGIN_DIR ) )->valid() ) {
			rmdir( WP_PLUGIN_DIR );
		}
		$instance = new \ReflectionProperty( \Puck_Plugin::class, 'instance' );
		$instance->setAccessible( true );
		$instance->setValue( null, $this->previous_plugin );
		unset( $GLOBALS['puck_test_install_calls'], $GLOBALS['puck_test_install_result'], $GLOBALS['wpdb'] );

		parent::tearDown();
	}

	/**
	 * Installs a theme and asserts registry, config, baseline and audit state.
	 *
	 * @return void
	 */
	public function test_theme_install_succeeds_and_records_everything(): void {
		$dir = $this->base . '/themes/demo-theme';
		$this->stage_entity( $dir, array( 'style.css' => "/*\nTheme Name: Demo\n*/\n" ) );

		$result = $this->installer()->install( $this->args( 'theme', 'demo-theme' ) );

		$this->assertTrue( $result['success'] );
		$this->assertSame( 'demo-theme', $result['slug'] );
		$this->assertSame( 'theme-demo-theme', $result['repo_id'] );
		$this->assertSame( 'abc123def456', $result['commit_sha'] );
		$this->assertSame( $dir . '/puck.json', $result['config_file'] );
		$this->assertSame(
			'abc123def456',
			$this->provider->archive_ref,
			'The archive must be pinned to the commit that was read, not to the moving branch.'
		);

		$call = $GLOBALS['puck_test_install_calls'][0];
		$this->assertSame( 'theme', $call['type'] );
		$this->assertSame( $this->archive, $call['package'], 'The validated local archive must be handed to the native upgrader.' );
		$this->assertFalse( $call['args']['clear_destination'] );
		$this->assertTrue( $call['args']['clear_working'] );
		$this->assertSame( array( 'puck_install' => true ), $call['args']['hook_extra'] );
		$this->assertDirectoryExists( $dir );

		$config_raw = (string) file_get_contents( $dir . '/puck.json' );
		$this->assertStringContainsString( '"provider": "github"', $config_raw );
		$this->assertStringNotContainsString( 'topsecret-token', $config_raw );
		$this->assertSame( 'abc123def456', trim( (string) file_get_contents( $dir . '/.gitcommit' ) ) );

		$this->assertCount( 1, $this->scanner->saved );
		$this->assertSame( 'theme-demo-theme', $this->scanner->saved[0]['id'] );
		$this->assertSame( 'abc123def456', $this->scanner->saved[0]['sha'] );
		$this->assertArrayHasKey( 'style.css', $this->scanner->saved[0]['tree'] );

		$record = $this->registry->get( 'theme-demo-theme' );
		$this->assertSame( 'theme', $record['type'] );
		$this->assertSame( 'acme', $record['owner'] );
		$this->assertSame( 'demo-theme', $record['repo_name'] );
		$this->assertSame( 'branch', $record['channel'] );
		$this->assertSame( 'abc123def456', $record['remote_head_sha'] );
		$this->assertSame( 'abc123def456', $record['last_pushed_sha'] );
		$this->assertSame( 'abc123def456', $record['last_deployed_sha'] );
		$this->assertSame( 'in_sync', $record['status'] );
		$this->assertNotEmpty( $record['encrypted_token'] );
		$this->assertStringNotContainsString( 'topsecret-token', $record['encrypted_token'] );

		$success = $this->audit_rows( 'success' );
		$this->assertCount( 1, $success );
		$this->assertStringContainsString( 'Installed theme demo-theme from github/acme/demo-theme', $success[0]['message'] );
		$this->assert_scoping_cleared();
	}

	/**
	 * The plugin path uses Plugin_Upgrader and WP_PLUGIN_DIR.
	 *
	 * @return void
	 */
	public function test_plugin_install_succeeds_and_records_everything(): void {
		$dir = trailingslashit( WP_PLUGIN_DIR ) . 'demo-plugin';
		$this->stage_entity( $dir, array( 'demo-plugin.php' => "<?php\n/** Plugin Name: Demo */\n" ) );

		$result = $this->installer()->install( $this->args( 'plugin', 'demo-plugin' ) );

		$this->assertTrue( $result['success'] );
		$this->assertSame( 'plugin-demo-plugin', $result['repo_id'] );
		$this->assertSame( $dir . '/puck.json', $result['config_file'] );
		$this->assertSame( 'plugin', $GLOBALS['puck_test_install_calls'][0]['type'] );
		$this->assertSame( $this->archive, $GLOBALS['puck_test_install_calls'][0]['package'] );
		$this->assertDirectoryExists( $dir );
		$this->assertFileExists( $dir . '/demo-plugin.php' );
		$this->assertCount( 1, $this->scanner->saved );
		$this->assertNotNull( $this->registry->get( 'plugin-demo-plugin' ) );
		$this->assertCount( 1, $this->audit_rows( 'success' ) );
		$this->assert_scoping_cleared();
	}

	/**
	 * @return void
	 */
	public function test_unsupported_provider_is_rejected(): void {
		$args         = $this->args( 'theme', 'demo-theme' );
		$args['provider'] = 'gitea';
		$result       = $this->installer()->install( $args );

		$this->assertSame( 'puck_install_provider_not_supported', $result->get_error_code() );
		$this->assertDirectoryDoesNotExist( $this->base . '/themes/demo-theme' );
		$this->assertSame( array(), $GLOBALS['puck_test_install_calls'] );
		$this->assertCount( 1, $this->audit_rows( 'failed' ) );
	}

	/**
	 * @return void
	 */
	public function test_existing_target_is_never_overwritten(): void {
		$dir = $this->base . '/themes/demo-theme';
		mkdir( $dir, 0777, true );
		$this->dirs[] = $dir;
		file_put_contents( $dir . '/original.txt', 'keep me' );

		$result = $this->installer()->install( $this->args( 'theme', 'demo-theme' ) );

		$this->assertSame( 'puck_install_target_exists', $result->get_error_code() );
		$this->assertFileExists( $dir . '/original.txt' );
		$this->assertSame( array(), $GLOBALS['puck_test_install_calls'] );
		$this->assertCount( 1, $this->audit_rows( 'failed' ) );
	}

	/**
	 * @return void
	 */
	public function test_invalid_slug_is_rejected(): void {
		$args         = $this->args( 'theme', 'demo-theme' );
		$args['slug'] = '../evil';
		$result       = $this->installer()->install( $args );

		$this->assertSame( 'puck_install_invalid_repo', $result->get_error_code() );
		$this->assertDirectoryDoesNotExist( $this->base . '/themes/demo-theme' );
		$this->assertCount( 1, $this->audit_rows( 'failed' ) );
	}

	/**
	 * @return void
	 */
	public function test_failed_connection_leaves_no_target(): void {
		$this->provider->connection = array(
			'success' => false,
			'message' => 'Bad credentials',
		);

		$result = $this->installer()->install( $this->args( 'theme', 'demo-theme' ) );

		$this->assertSame( 'puck_install_connection_failed', $result->get_error_code() );
		$this->assertStringContainsString( 'Bad credentials', $result->get_error_message() );
		$this->assertStringNotContainsString( 'topsecret-token', $result->get_error_message() );
		$this->assertDirectoryDoesNotExist( $this->base . '/themes/demo-theme' );
		$this->assertCount( 1, $this->audit_rows( 'failed' ) );
	}

	/**
	 * Provider-authored error text must not carry the token into the audit log.
	 *
	 * @return void
	 */
	public function test_provider_error_message_is_redacted_in_audit(): void {
		$this->provider->connection = array(
			'success' => false,
			'message' => 'Rejected token topsecret-token for repository',
		);

		$result = $this->installer()->install( $this->args( 'theme', 'demo-theme' ) );

		$this->assertSame( 'puck_install_connection_failed', $result->get_error_code() );
		$this->assertStringNotContainsString( 'topsecret-token', $result->get_error_message() );
		$failed = $this->audit_rows( 'failed' );
		$this->assertCount( 1, $failed );
		$this->assertStringNotContainsString( 'topsecret-token', $failed[0]['message'] );
		$this->assertStringContainsString( '[redacted]', $failed[0]['message'] );
	}

	/**
	 * @return void
	 */
	public function test_failed_download_leaves_no_target(): void {
		$this->download_error = new \WP_Error( 'puck_http_500', 'Provider is unavailable.' );

		$result = $this->installer()->install( $this->args( 'theme', 'demo-theme' ) );

		$this->assertSame( 'puck_install_download_failed', $result->get_error_code() );
		$this->assertSame( 'Provider is unavailable.', $result->get_error_message() );
		$this->assertDirectoryDoesNotExist( $this->base . '/themes/demo-theme' );
		$this->assertCount( 1, $this->audit_rows( 'failed' ) );
		$this->assert_scoping_cleared();
	}

	/**
	 * @return void
	 */
	public function test_unsafe_archive_is_deleted(): void {
		$this->make_zip( $this->archive, array( '../evil.php' => '<?php echo "escaped";' ) );

		$result = $this->installer()->install( $this->args( 'theme', 'demo-theme' ) );

		$this->assertSame( 'puck_zip_unsafe_entry', $result->get_error_code() );
		$this->assertFileDoesNotExist( $this->archive, 'A rejected archive must not remain for core to extract.' );
		$this->assertDirectoryDoesNotExist( $this->base . '/themes/demo-theme' );
		$this->assertSame( array(), $GLOBALS['puck_test_install_calls'] );
		$this->assertCount( 1, $this->audit_rows( 'failed' ) );
	}

	/**
	 * @return void
	 */
	public function test_install_failure_removes_partial_directory(): void {
		$dir = $this->base . '/themes/demo-theme';
		$this->stage_entity( $dir, array( 'style.css' => "/*\nTheme Name: Demo\n*/\n" ) );
		$GLOBALS['puck_test_install_result'] = new \WP_Error( 'puck_upgrader_rejected', 'The package is corrupt.' );

		$result = $this->installer()->install( $this->args( 'theme', 'demo-theme' ) );

		$this->assertSame( 'puck_install_failed', $result->get_error_code() );
		$this->assertStringContainsString( 'The package is corrupt.', $result->get_error_message() );
		$this->assertDirectoryDoesNotExist( $dir, 'A partial install must not be left on disk.' );
		$this->assertFileDoesNotExist( $this->archive );
		$this->assertCount( 1, $this->audit_rows( 'failed' ) );
	}

	/**
	 * @return void
	 */
	public function test_unhealthy_theme_is_removed(): void {
		$dir = $this->base . '/themes/demo-theme';
		$this->stage_entity( $dir, array( 'style.css' => 'body { color: red; }' ) );

		$result = $this->installer()->install( $this->args( 'theme', 'demo-theme' ) );

		$this->assertSame( 'puck_deploy_unhealthy', $result->get_error_code() );
		$this->assertStringContainsString( 'Theme Name', $result->get_error_message() );
		$this->assertDirectoryDoesNotExist( $dir );
		$this->assertFileDoesNotExist( $this->archive );
		$this->assertCount( 1, $this->audit_rows( 'failed' ) );
	}

	/**
	 * @return void
	 */
	public function test_unhealthy_plugin_is_removed(): void {
		$dir = trailingslashit( WP_PLUGIN_DIR ) . 'demo-plugin';
		$this->stage_entity( $dir, array( 'readme.txt' => 'Nothing loadable here.' ) );

		$result = $this->installer()->install( $this->args( 'plugin', 'demo-plugin' ) );

		$this->assertSame( 'puck_deploy_unhealthy', $result->get_error_code() );
		$this->assertStringContainsString( 'no top-level PHP file', $result->get_error_message() );
		$this->assertDirectoryDoesNotExist( $dir );
		$this->assertCount( 1, $this->audit_rows( 'failed' ) );
	}

	/**
	 * A private repository's token reaches download_url through the provider.
	 *
	 * @return void
	 */
	public function test_private_install_authenticates_the_scoped_download(): void {
		$dir = $this->base . '/themes/demo-theme';
		$this->stage_entity( $dir, array( 'style.css' => "/*\nTheme Name: Demo\n*/\n" ) );

		$result = $this->installer()->install( $this->args( 'theme', 'demo-theme' ) );

		$this->assertTrue( $result['success'] );
		$this->assertCount( 1, $this->downloads );
		$this->assertSame( 'https://example.test/repo.zip', $this->downloads[0]['url'] );
		$this->assertSame( 300, $this->downloads[0]['timeout'] );
		$this->assertSame( 'Bearer topsecret-token', $this->downloads[0]['args']['headers']['Authorization'] );
		$this->assertSame( array( $this->provider->package['url'] ), $this->provider->filter_urls );
		$this->assertSame( 'topsecret-token', $this->provider->filter_configs[0]['token'] );
		$this->assert_scoping_cleared();
	}

	/**
	 * A provider that strips Authorization on a CDN redirect must be respected.
	 *
	 * @return void
	 */
	public function test_redirect_stripping_provider_is_respected(): void {
		$dir = $this->base . '/themes/demo-theme';
		$this->stage_entity( $dir, array( 'style.css' => "/*\nTheme Name: Demo\n*/\n" ) );
		$this->provider->auth_mode = 'strip';

		$result = $this->installer()->install( $this->args( 'theme', 'demo-theme' ) );

		$this->assertTrue( $result['success'] );
		$this->assertArrayNotHasKey( 'Authorization', $this->downloads[0]['args']['headers'] );
		$this->assert_scoping_cleared();
	}

	/**
	 * A pasted hosted URL supplies provider, owner and repository name.
	 *
	 * @return void
	 */
	public function test_repository_url_is_parsed_into_provider_fields(): void {
		$dir = $this->base . '/themes/demo-theme';
		$this->stage_entity( $dir, array( 'style.css' => "/*\nTheme Name: Demo\n*/\n" ) );
		$args = array(
			'type'  => 'theme',
			'url'   => 'https://github.com/acme/demo-theme.git',
			'token' => 'topsecret-token',
		);

		$result = $this->installer()->install( $args );

		$this->assertTrue( $result['success'] );
		$record = $this->registry->get( 'theme-demo-theme' );
		$this->assertSame( 'github', $record['provider'] );
		$this->assertSame( 'acme', $record['owner'] );
		$this->assertSame( 'demo-theme', $record['repo_name'] );
		$this->assertSame( 'https://github.com/acme/demo-theme.git', $record['repo_url'] );
	}

	/**
	 * @return \Puck_Entity_Installer
	 */
	private function installer() {
		$this->installer_instance = new \Puck_Entity_Installer( $this->registry, $this->config, $this->scanner );

		return $this->installer_instance;
	}

	/**
	 * Proves the scoped filter state cannot affect a later request or install.
	 *
	 * @return void
	 */
	private function assert_scoping_cleared(): void {
		$values = array(
			'install_package_path' => '',
			'install_slug'         => '',
			'install_provider'     => null,
			'install_config'       => array(),
			'install_archive_url'  => '',
			'install_token'        => '',
		);

		foreach ( $values as $name => $expected ) {
			$property = new \ReflectionProperty( \Puck_Entity_Installer::class, $name );
			$property->setAccessible( true );
			$this->assertSame( $expected, $property->getValue( $this->installer_instance ), $name . ' must be reset in finally.' );
		}

		$args = array( 'headers' => array( 'Authorization' => 'Bearer topsecret-token' ) );
		$this->assertSame( $args, $this->installer_instance->authenticate_install_download( $args, 'https://example.test/repo.zip' ) );
		$this->assertFalse( $this->installer_instance->provide_validated_package( false, 'https://example.test/repo.zip' ) );
		$this->assertSame( '/tmp/source', $this->installer_instance->normalize_install_source( '/tmp/source', '/tmp/' ) );
	}

	/**
	 * @param string $type Entity type.
	 * @param string $slug Entity slug.
	 * @return array
	 */
	private function args( string $type, string $slug ): array {
		return array(
			'type'      => $type,
			'provider'  => 'github',
			'owner'     => 'acme',
			'repo_name' => $slug,
			'branch'    => 'main',
			'token'     => 'topsecret-token',
			'slug'      => $slug,
		);
	}

	/**
	 * Stages files the fixture upgrader would have extracted from the ZIP.
	 *
	 * @param string              $dir   Entity directory.
	 * @param array<string, string> $files Relative path to content.
	 * @return void
	 */
	private function stage_entity( string $dir, array $files ): void {
		$this->dirs[]            = $dir;
		$this->provider->materialize_dir   = $dir;
		$this->provider->materialize_files = $files;
	}

	/**
	 * @param string $path   Absolute ZIP path.
	 * @param array  $entries Entry name to content.
	 * @return void
	 */
	private function make_zip( string $path, array $entries ): void {
		$zip = new \ZipArchive();
		$this->assertTrue( true === $zip->open( $path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) );

		foreach ( $entries as $name => $content ) {
			$zip->addFromString( $name, $content );
		}

		$zip->close();
	}

	/**
	 * @param string $status Audit status.
	 * @return array<int, array>
	 */
	private function audit_rows( string $status ): array {
		$rows = array();

		foreach ( $this->wpdb->inserts as $insert ) {
			if ( isset( $insert['data']['status'] ) && $status === $insert['data']['status'] ) {
				$rows[] = $insert['data'];
			}
		}

		return $rows;
	}

	/**
	 * @param string $dir Directory to remove recursively.
	 * @return void
	 */
	private function remove_tree( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \RecursiveDirectoryIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $iterator as $item ) {
			if ( $item->isDir() ) {
				rmdir( $item->getPathname() );
			} else {
				unlink( $item->getPathname() );
			}
		}

		rmdir( $dir );
	}
}
