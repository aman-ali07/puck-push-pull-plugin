<?php
/**
 * Unit tests for pushing only the per-entity config file.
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
 * Pins the single-path push filter used for `puck.json`.
 */
final class ConfigPushTest extends TestCase {

	/** @var string */
	private $tmp_dir;

	/** @var WpdbStub */
	private $wpdb;

	/** @var FakeProvider */
	private $provider;

	/** @var \Puck_Git_Provider_Interface|null */
	private $original_provider;

	protected function setUp(): void {
		parent::setUp();

		$this->wpdb      = new WpdbStub();
		$GLOBALS['wpdb'] = $this->wpdb;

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
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_textarea_field' )->returnArg();
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'current_time' )->justReturn( '2026-11-06 12:00:00' );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'delete_transient' )->justReturn( true );

		$this->tmp_dir = sys_get_temp_dir() . '/puck-config-push-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->tmp_dir, 0777, true );

		\Puck_Plugin::instance();

		$this->provider = new FakeProvider();
		$this->use_provider( $this->provider );
	}

	protected function tearDown(): void {
		if ( null !== $this->original_provider ) {
			$this->register_provider( $this->original_provider );
			$this->original_provider = null;
		}

		$this->remove_dir( $this->tmp_dir );
		parent::tearDown();
	}

	/**
	 * A config-only push of a theme assembles a payload with only puck.json.
	 */
	public function test_config_only_theme_push_sends_only_puck_json(): void {
		file_put_contents( $this->tmp_dir . '/puck.json', "{\"schema_version\":1}\n" );
		file_put_contents( $this->tmp_dir . '/style.css', "body { color: red; }\n" );

		$push   = new \Puck_Push_Manager( $this->registry_for( 'theme' ), new \Puck_Manifest_Scanner() );
		$result = $push->execute_push( 'theme-demo', 'Update config', 'main', true, array( 'puck.json' ) );

		$this->assertIsArray( $result );
		$this->assertCount( 1, $this->provider->pushes );

		$files = $this->provider->pushes[0]['files'];
		$this->assertCount( 1, $files, 'An unrelated file must never ride along with a config push.' );
		$this->assertSame( 'puck.json', $files[0]['path'] );
		$this->assertSame( "{\"schema_version\":1}\n", $files[0]['content'] );
		$this->assertSame( 'create', $files[0]['action'] );
		$this->assertSame( 1, $result['files_count'] );
	}

	/**
	 * The same filter applies to plugin entities.
	 */
	public function test_config_only_plugin_push_sends_only_puck_json(): void {
		file_put_contents( $this->tmp_dir . '/puck.json', "{\"schema_version\":1}\n" );
		file_put_contents( $this->tmp_dir . '/demo-plugin.php', "<?php // Plugin Name: Demo\n" );

		$push   = new \Puck_Push_Manager( $this->registry_for( 'plugin' ), new \Puck_Manifest_Scanner() );
		$result = $push->execute_push( 'plugin-demo', 'Update config', 'main', true, array( 'puck.json' ) );

		$this->assertIsArray( $result );
		$this->assertCount( 1, $this->provider->pushes );
		$this->assertCount( 1, $this->provider->pushes[0]['files'] );
		$this->assertSame( 'puck.json', $this->provider->pushes[0]['files'][0]['path'] );
	}

	/**
	 * A config path absent from the delta is a no-op, not a push of everything else.
	 */
	public function test_missing_config_change_returns_puck_no_changes(): void {
		file_put_contents( $this->tmp_dir . '/style.css', "body { color: red; }\n" );

		$push   = new \Puck_Push_Manager( $this->registry_for( 'theme' ), new \Puck_Manifest_Scanner() );
		$result = $push->execute_push( 'theme-demo', 'Update config', 'main', true, array( 'puck.json' ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_no_changes', $result->get_error_code() );
		$this->assertSame( 'No config changes to push.', $result->get_error_message() );
		$this->assertCount( 0, $this->provider->pushes, 'An unrelated change must not be pushed by a config-only call.' );
	}

	/**
	 * A filtered push leaves the tree intact, so it may include a config deletion
	 * even though the "would empty repository" guard would reject a full push.
	 */
	public function test_filtered_push_skips_the_would_empty_repository_guard(): void {
		$this->wpdb = new class() extends WpdbStub {
			/**
			 * @param string $query      Query (unused).
			 * @param mixed  $output     Output (unused).
			 * @param int    $row_offset Offset (unused).
			 * @return array
			 */
			public function get_row( $query, $output = null, $row_offset = 0 ) {
				return array( 'file_tree' => (string) json_encode( array( 'puck.json' => str_repeat( 'a', 64 ) ) ) );
			}
		};
		$GLOBALS['wpdb'] = $this->wpdb;

		// The entity directory is empty: a full push would be refused.
		$push   = new \Puck_Push_Manager( $this->registry_for( 'theme' ), new \Puck_Manifest_Scanner() );
		$result = $push->execute_push( 'theme-demo', 'Remove config', 'main', true, array( 'puck.json' ) );

		$this->assertIsArray( $result );
		$this->assertCount( 1, $this->provider->pushes );
		$this->assertSame( 'delete', $this->provider->pushes[0]['files'][0]['action'] );
	}

	/**
	 * Builds a registry double mapping either entity type to the temp directory.
	 *
	 * @param string $type Entity type ('theme' or 'plugin').
	 * @return \Puck_Repository_Registry
	 */
	private function registry_for( string $type ): \Puck_Repository_Registry {
		return new class( $this->tmp_dir, $type ) extends \Puck_Repository_Registry {
			/** @var string */
			private $dir;

			/** @var string */
			private $type;

			/**
			 * @param string $dir  Entity directory.
			 * @param string $type Entity type.
			 */
			public function __construct( $dir, $type ) {
				$this->dir  = $dir;
				$this->type = $type;
			}

			/**
			 * @param string $id Repository ID.
			 * @return array
			 */
			public function get( $id ) {
				return array(
					'id'       => $id,
					'type'     => $this->type,
					'slug'     => 'demo-entity',
					'name'     => 'Demo Entity',
					'provider' => 'github',
					'branch'   => 'main',
					'status'   => '',
				);
			}

			/**
			 * @param array $repo Repository record (unused).
			 * @return string
			 */
			public function get_entity_path( array $repo ) {
				return $this->dir;
			}

			/**
			 * @param string $id      Repository ID (unused).
			 * @param string $status  Status (unused).
			 * @param string $message Message (unused).
			 * @return void
			 */
			public function update_status( $id, $status, $message = '' ) {
				// No option storage in a unit test.
			}

			/**
			 * @param string $id        Repository ID (unused).
			 * @param array  $revisions Revision map (unused).
			 * @return bool
			 */
			public function record_revisions( $id, array $revisions ) {
				return true;
			}
		};
	}

	/**
	 * Installs a provider driver into the plugin container for one test.
	 *
	 * @param \Puck_Git_Provider_Interface $provider Driver to install.
	 * @return void
	 */
	private function use_provider( \Puck_Git_Provider_Interface $provider ): void {
		if ( null === $this->original_provider ) {
			$this->original_provider = puck_push_pull()->get_provider( 'github' );
		}

		$this->register_provider( $provider );
	}

	/**
	 * Writes a driver into the container's provider map.
	 *
	 * @param \Puck_Git_Provider_Interface $provider Driver to register.
	 * @return void
	 */
	private function register_provider( \Puck_Git_Provider_Interface $provider ): void {
		$container = puck_push_pull();
		$property  = new \ReflectionProperty( \Puck_Plugin::class, 'providers' );
		$property->setAccessible( true );

		$providers           = $property->getValue( $container );
		$providers['github'] = $provider;
		$property->setValue( $container, $providers );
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
