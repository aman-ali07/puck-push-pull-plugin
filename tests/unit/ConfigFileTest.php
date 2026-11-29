<?php
/**
 * Unit tests for the per-entity `puck.json` config file service.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Unit;

use Brain\Monkey\Functions;
use Puck\Tests\TestCase;

/**
 * Pins the portable config shape and its read/write round trip.
 */
final class ConfigFileTest extends TestCase {

	/** @var string */
	private $tmp_dir;

	/** @var string */
	private $themes_dir;

	protected function setUp(): void {
		parent::setUp();

		$this->tmp_dir    = sys_get_temp_dir() . '/puck-config-' . bin2hex( random_bytes( 4 ) );
		$this->themes_dir = $this->tmp_dir . '/themes';
		mkdir( $this->themes_dir, 0777, true );

		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'get_theme_root' )->justReturn( $this->themes_dir );
		Functions\when( 'trailingslashit' )->alias(
			static function ( $value ) {
				return rtrim( (string) $value, '/\\' ) . '/';
			}
		);
		Functions\when( 'untrailingslashit' )->alias(
			static function ( $value ) {
				return rtrim( (string) $value, '/\\' );
			}
		);
		Functions\when( 'wp_mkdir_p' )->alias(
			static function ( $dir ) {
				return is_dir( $dir ) || mkdir( $dir, 0777, true );
			}
		);
	}

	protected function tearDown(): void {
		$this->remove_dir( $this->tmp_dir );
		parent::tearDown();
	}

	/**
	 * The config must describe the entity without carrying any credential.
	 */
	public function test_build_contains_expected_fields_and_no_secrets(): void {
		$config = new \Puck_Entity_Config( new \Puck_Repository_Registry() );

		$data = $config->build(
			array(
				'type'            => 'theme',
				'slug'            => 'demo-theme',
				'name'            => 'Demo Theme',
				'provider'        => 'github',
				'owner'           => 'acme',
				'repo_name'       => 'demo-repo',
				'branch'          => 'develop',
				'channel'         => 'release',
				'auto_deploy'     => true,
				'auto_push'       => false,
				'token'           => 'ghp_plaintext_secret',
				'encrypted_token' => 'GCM:encrypted_secret',
				'webhook_secret'  => 'webhook_super_secret',
				'metadata'        => array( 'enterprise_url' => 'https://git.internal.example' ),
			)
		);

		$this->assertSame( 1, $data['schema_version'] );
		$this->assertSame( 'theme', $data['type'] );
		$this->assertSame( 'demo-theme', $data['slug'] );
		$this->assertSame( 'Demo Theme', $data['name'] );
		$this->assertSame( 'github', $data['provider'] );
		$this->assertSame( 'acme', $data['owner'] );
		$this->assertSame( 'demo-repo', $data['repo_name'] );
		$this->assertSame( 'develop', $data['branch'] );
		$this->assertSame( 'release', $data['channel'] );
		$this->assertTrue( $data['auto_deploy'] );
		$this->assertFalse( $data['auto_push'] );

		foreach ( array( 'token', 'encrypted_token', 'webhook_secret', 'metadata', 'enterprise_url' ) as $key ) {
			$this->assertArrayNotHasKey( $key, $data );
		}

		$encoded = (string) json_encode( $data );
		foreach ( array( 'ghp_plaintext_secret', 'encrypted_secret', 'webhook_super_secret', 'git.internal.example' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $encoded );
		}
	}

	/**
	 * Missing branch and channel keys must not invent a timestamp or secret.
	 */
	public function test_build_defaults_branch_and_channel(): void {
		$config = new \Puck_Entity_Config( new \Puck_Repository_Registry() );

		$data = $config->build( array( 'type' => 'plugin', 'slug' => 'demo-plugin' ) );

		$this->assertSame( 'main', $data['branch'] );
		$this->assertSame( 'branch', $data['channel'], 'The default channel matches the registry default.' );
		$this->assertFalse( $data['auto_deploy'] );
		$this->assertFalse( $data['auto_push'] );
		$this->assertSame( array( 'schema_version', 'type', 'slug', 'name', 'provider', 'owner', 'repo_name', 'branch', 'channel', 'auto_deploy', 'auto_push' ), array_keys( $data ) );
	}

	/**
	 * The file always sits at the entity root, for both entity types.
	 */
	public function test_path_for_theme_and_plugin(): void {
		$config = new \Puck_Entity_Config( new \Puck_Repository_Registry() );

		$this->assertSame(
			$this->themes_dir . '/demo-theme/puck.json',
			$config->path( array( 'type' => 'theme', 'slug' => 'demo-theme' ) )
		);
		$this->assertSame(
			trailingslashit( WP_PLUGIN_DIR ) . 'demo-plugin/puck.json',
			$config->path( array( 'type' => 'plugin', 'slug' => 'demo-plugin' ) )
		);
	}

	/**
	 * The registry passed in stays reachable and the file round-trips.
	 */
	public function test_write_and_read_round_trip(): void {
		$registry = new \Puck_Repository_Registry();
		$config   = new \Puck_Entity_Config( $registry );
		$repo     = array(
			'type'        => 'theme',
			'slug'        => 'demo-theme',
			'name'        => 'Demo Theme',
			'provider'    => 'gitlab',
			'owner'       => 'group/sub',
			'repo_name'   => 'demo-repo',
			'branch'      => 'main',
			'channel'     => 'branch',
			'auto_deploy' => true,
			'auto_push'   => true,
		);

		$this->assertSame( $registry, $config->registry() );
		$this->assertTrue( $config->write( $repo ) );

		$file = $this->themes_dir . '/demo-theme/puck.json';
		$this->assertFileExists( $file );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads a temporary test file.
		$raw = (string) file_get_contents( $file );
		$this->assertStringEndsWith( "\n", $raw );
		$this->assertStringContainsString( '"schema_version": 1', $raw, 'Pretty printing is part of the committed-file format.' );

		$read = $config->read( $this->themes_dir . '/demo-theme' );
		$this->assertIsArray( $read );
		$this->assertSame( json_decode( $raw, true ), $read );
		$this->assertSame( 'group/sub', $read['owner'] );
		$this->assertTrue( $read['auto_deploy'] );
	}

	/**
	 * Malformed JSON is rejected rather than returned as an empty config.
	 */
	public function test_read_rejects_malformed_json(): void {
		$dir = $this->themes_dir . '/bad-json';
		mkdir( $dir, 0777, true );
		file_put_contents( $dir . '/puck.json', '{ not json' );

		$result = ( new \Puck_Entity_Config( new \Puck_Repository_Registry() ) )->read( $dir );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_config_invalid', $result->get_error_code() );
	}

	/**
	 * A config missing a required identity field is not usable for a deploy.
	 */
	public function test_read_rejects_missing_keys(): void {
		$dir = $this->themes_dir . '/missing-keys';
		mkdir( $dir, 0777, true );
		file_put_contents( $dir . '/puck.json', '{"schema_version":1,"type":"theme","slug":"demo"}' );

		$result = ( new \Puck_Entity_Config( new \Puck_Repository_Registry() ) )->read( $dir );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_config_invalid', $result->get_error_code() );
	}

	/**
	 * A newer schema is refused explicitly instead of being read half-correctly.
	 */
	public function test_read_rejects_unsupported_version(): void {
		$dir = $this->themes_dir . '/future';
		mkdir( $dir, 0777, true );
		file_put_contents(
			$dir . '/puck.json',
			'{"schema_version":999,"type":"theme","slug":"demo","provider":"github","owner":"acme","repo_name":"demo","branch":"main"}'
		);

		$result = ( new \Puck_Entity_Config( new \Puck_Repository_Registry() ) )->read( $dir );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_config_unsupported_version', $result->get_error_code() );
	}

	/**
	 * A failed filesystem write must be reported, not silently "succeed".
	 */
	public function test_write_returns_error_for_unwritable_path(): void {
		$dir = $this->tmp_dir . '/blocked';
		// A directory where the file should go makes file_put_contents() fail.
		mkdir( $dir . '/puck.json', 0777, true );

		$registry = new class( $dir ) extends \Puck_Repository_Registry {
			/** @var string */
			private $dir;

			/**
			 * @param string $dir Entity directory this double maps to.
			 */
			public function __construct( $dir ) {
				$this->dir = $dir;
			}

			/**
			 * @param array $repo Repository record (unused).
			 * @return string
			 */
			public function get_entity_path( array $repo ) {
				return $this->dir;
			}
		};

		// The failed write emits E_WARNING; that is the condition under test.
		set_error_handler(
			static function () {
				return true;
			},
			E_WARNING
		);

		try {
			$result = ( new \Puck_Entity_Config( $registry ) )->write( array( 'type' => 'theme', 'slug' => 'demo' ) );
		} finally {
			restore_error_handler();
		}

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_config_write_failed', $result->get_error_code() );
	}

	/**
	 * Only the root config file counts; a lookalike or sub-path does not.
	 */
	public function test_is_config_path(): void {
		$config = new \Puck_Entity_Config( new \Puck_Repository_Registry() );

		$this->assertTrue( $config->is_config_path( 'puck.json' ) );
		$this->assertTrue( $config->is_config_path( '/puck.json' ) );
		$this->assertFalse( $config->is_config_path( 'inc/puck.json' ) );
		$this->assertFalse( $config->is_config_path( 'puck.json.bak' ) );
		$this->assertFalse( $config->is_config_path( '' ) );
	}

	/**
	 * Removes a temporary directory tree.
	 *
	 * @param string $dir Directory to remove.
	 * @return void
	 */
	private function remove_dir( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}

		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \RecursiveDirectoryIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $items as $item ) {
			if ( $item->isDir() ) {
				rmdir( $item->getPathname() );
			} else {
				unlink( $item->getPathname() );
			}
		}

		rmdir( $dir );
	}
}
