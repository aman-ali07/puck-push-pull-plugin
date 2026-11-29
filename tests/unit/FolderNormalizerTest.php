<?php
/**
 * Folder normalizer tests.
 *
 * This filter decides where an extracted package is moved to. It crosses two
 * filter boundaries — `hook_extra` from the upgrader and its own `puck_slug`
 * context — so a slug that arrives containing a path separator must not be able
 * to move the tree outside the upgrader's working directory. The class had no
 * coverage at all.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Unit;

use Brain\Monkey\Functions;
use Puck\Tests\TestCase;

final class FolderNormalizerTest extends TestCase {

	/**
	 * Stubs the WordPress helpers the normalizer calls.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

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
		Functions\when( 'sanitize_file_name' )->alias( 'puck_test_sanitize_file_name' );
	}

	/**
	 * A registry double that resolves the slugs a test declares.
	 *
	 * @param array<string, string> $themes  theme slug => repo slug.
	 * @param array<string, string> $plugins plugin slug => repo slug.
	 * @return \Puck_Repository_Registry
	 */
	private function registry( array $themes = array(), array $plugins = array() ): \Puck_Repository_Registry {
		return new class( $themes, $plugins ) extends \Puck_Repository_Registry {
			/** @var array<string, string> */
			private $themes;

			/** @var array<string, string> */
			private $plugins;

			/**
			 * @param array<string, string> $themes  Theme slugs.
			 * @param array<string, string> $plugins Plugin slugs.
			 */
			public function __construct( $themes, $plugins ) {
				$this->themes  = $themes;
				$this->plugins = $plugins;
			}

			public function get_by_slug( $slug, $type = '' ) {
				$map = ( 'theme' === $type ) ? $this->themes : $this->plugins;

				return isset( $map[ $slug ] ) ? array( 'slug' => $map[ $slug ], 'type' => $type ) : false;
			}

			public function get_by_type( $type ) {
				return array();
			}
		};
	}

	/**
	 * A minimal WP_Filesystem double that reports nothing existing.
	 *
	 * @return object
	 */
	private function fake_filesystem() {
		return new class() {
			public function exists( $path ) {
				return false;
			}

			public function delete( $path, $recursive = false ) {
				return true;
			}

			public function move( $from, $to ) {
				return true;
			}
		};
	}

	/**
	 * An entity the plugin does not manage must be left exactly as it was, so the
	 * filter cannot interfere with ordinary WordPress updates.
	 */
	public function test_an_unmanaged_update_is_passed_through_untouched(): void {
		$normalizer = new \Puck_Folder_Normalizer( $this->registry() );
		$source     = '/tmp/wp-upgrade/repo-main-91fc8ac/';

		$result = $normalizer->normalize_source_folder(
			$source,
			'/tmp/wp-upgrade/',
			null,
			array( 'theme' => 'twentyfourteen' )
		);

		$this->assertSame( $source, $result );
	}

	/**
	 * Core hands extraction failures to this filter as WP_Error. Forwarding it
	 * unchanged is the only safe response; treating it as a path made the real
	 * WordPress upgrader crash with a TypeError instead of reporting the error.
	 */
	public function test_an_extraction_error_is_passed_through_unchanged(): void {
		$error      = new \WP_Error( 'puck_unzip_failed', 'The package could not be extracted.' );
		$normalizer = new \Puck_Folder_Normalizer( $this->registry() );

		$result = $normalizer->normalize_source_folder(
			$error,
			'/tmp/wp-upgrade/',
			null,
			array( 'puck_slug' => 'demo-theme' )
		);

		$this->assertSame( $error, $result );
	}

	/**
	 * A slug carrying a path separator must resolve to a single directory name.
	 * `basename()` alone is not enough — `..` survives it — so the guard rejects
	 * the dot entries explicitly.
	 */
	public function test_a_traversal_slug_cannot_escape_the_working_directory(): void {
		$GLOBALS['wp_filesystem'] = $this->fake_filesystem();

		$normalizer = new \Puck_Folder_Normalizer( $this->registry() );

		$result = $normalizer->normalize_source_folder(
			'/tmp/wp-upgrade/repo-main-91fc8ac/',
			'/tmp/wp-upgrade/',
			null,
			array( 'puck_slug' => '../../etc' )
		);

		$this->assertSame(
			'/tmp/wp-upgrade/etc/',
			$result,
			'A traversal slug must be reduced to its final path segment inside the working directory.'
		);
		$this->assertStringNotContainsString( '..', $result );

		unset( $GLOBALS['wp_filesystem'] );
	}

	/**
	 * A theme registered under Puck keeps its configured slug rather than the
	 * provider-generated commit directory name.
	 */
	public function test_a_managed_theme_is_renamed_to_its_registered_slug(): void {
		$base = sys_get_temp_dir() . '/puck-norm-' . uniqid();
		mkdir( $base . '/repo-main-91fc8ac', 0777, true );

		$GLOBALS['wp_filesystem'] = new class() {
			public function exists( $path ) {
				return false;
			}

			public function delete( $path, $recursive = false ) {
				return true;
			}

			public function move( $from, $to ) {
				return rename( $from, $to );
			}
		};

		$normalizer = new \Puck_Folder_Normalizer( $this->registry( array( 'demo-theme' => 'demo-theme' ) ) );

		$result = $normalizer->normalize_source_folder(
			$base . '/repo-main-91fc8ac/',
			$base . '/',
			null,
			array( 'theme' => 'demo-theme' )
		);

		$this->assertSame( $base . '/demo-theme/', $result );
		$this->assertDirectoryExists( $base . '/demo-theme' );

		rmdir( $base . '/demo-theme' );
		rmdir( $base );

		unset( $GLOBALS['wp_filesystem'] );
	}

	/**
	 * A source that already sits in the right directory is not moved again: the
	 * upgrader is mid-operation and a redundant delete would be destructive.
	 */
	public function test_a_correctly_named_source_is_left_alone(): void {
		$normalizer = new \Puck_Folder_Normalizer( $this->registry( array( 'demo-theme' => 'demo-theme' ) ) );

		$result = $normalizer->normalize_source_folder(
			'/tmp/wp-upgrade/demo-theme/',
			'/tmp/wp-upgrade/',
			null,
			array( 'theme' => 'demo-theme' )
		);

		$this->assertSame( '/tmp/wp-upgrade/demo-theme/', $result );
	}
}
