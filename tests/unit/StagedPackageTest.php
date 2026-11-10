<?php
/**
 * Unit tests for the staged-package validation.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Unit;

use Brain\Monkey\Functions;
use Puck\Tests\Support\WpdbStub;
use Puck\Tests\TestCase;

final class StagedPackageTest extends TestCase {

	/**
	 * Directories created by a test.
	 *
	 * @var array<int, string>
	 */
	private $dirs = array();

	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['wpdb'] = new WpdbStub();

		Functions\when( 'untrailingslashit' )->alias(
			static function ( $value ) {
				return rtrim( (string) $value, '/\\' );
			}
		);
		Functions\when( 'wp_normalize_path' )->alias( 'puck_test_normalize_path' );
	}

	protected function tearDown(): void {
		foreach ( $this->dirs as $dir ) {
			$this->remove_dir( $dir );
		}

		$this->dirs = array();

		parent::tearDown();
	}

	/**
	 * Creates a throwaway package directory.
	 *
	 * @param array<string, string> $files File name => contents.
	 * @return string
	 */
	private function package_dir( array $files ): string {
		$dir = sys_get_temp_dir() . '/puck-staged-' . bin2hex( random_bytes( 6 ) );
		mkdir( $dir, 0777, true );

		foreach ( $files as $name => $contents ) {
			if ( ! is_dir( dirname( $dir . '/' . $name ) ) ) {
				mkdir( dirname( $dir . '/' . $name ), 0777, true );
			}

			file_put_contents( $dir . '/' . $name, $contents );
		}

		$this->dirs[] = $dir;

		return $dir;
	}

	/**
	 * Reads the package file list the upgrader captured while staging.
	 *
	 * @param \Puck_Silent_Upgrader $upgrader Upgrader under test.
	 * @return array<int, string>
	 */
	private function staged_tree( \Puck_Silent_Upgrader $upgrader ): array {
		$property = new \ReflectionProperty( \Puck_Silent_Upgrader::class, 'staged_tree' );
		$property->setAccessible( true );

		return (array) $property->getValue( $upgrader );
	}

	/**
	 * Recursively removes a directory.
	 *
	 * @param string $dir Directory.
	 * @return void
	 */
	private function remove_dir( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}

		foreach ( (array) scandir( $dir ) as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}

			$path = $dir . '/' . $entry;
			if ( is_dir( $path ) ) {
				$this->remove_dir( $path );
			} else {
				unlink( $path );
			}
		}

		rmdir( $dir );
	}

	/**
	 * Builds an upgrader whose staged type is set, as `upgrade()` would.
	 *
	 * @param string $type Entity type, or '' to simulate no Puck upgrade in flight.
	 * @return \Puck_Silent_Upgrader
	 */
	private function upgrader( string $type ): \Puck_Silent_Upgrader {
		$upgrader = new \Puck_Silent_Upgrader( new \Puck_Repository_Registry(), new \Puck_Backup_Manager() );

		$property = new \ReflectionProperty( \Puck_Silent_Upgrader::class, 'staged_type' );
		$property->setAccessible( true );
		$property->setValue( $upgrader, $type );

		return $upgrader;
	}

	public function test_a_staged_plugin_without_an_entry_file_is_rejected(): void {
		$source = $this->package_dir( array( 'readme.txt' => 'no php here' ) );

		$result = $this->upgrader( 'plugin' )->validate_staged_source( $source, '', null, array( 'type' => 'plugin' ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_deploy_unhealthy', $result->get_error_code() );
		$this->assertStringContainsString( 'before installation', $result->get_error_message() );
	}

	public function test_a_staged_plugin_with_an_entry_file_passes(): void {
		$source = $this->package_dir( array( 'demo.php' => "<?php\n// plugin header\n" ) );

		$result = $this->upgrader( 'plugin' )->validate_staged_source( $source, '', null, array( 'type' => 'plugin' ) );

		$this->assertSame( $source, $result, 'A healthy package must reach the install step untouched.' );
	}

	public function test_a_staged_theme_without_a_theme_name_header_is_rejected(): void {
		$source = $this->package_dir( array( 'style.css' => "/*\n * Just a stylesheet\n */\n" ) );

		$result = $this->upgrader( 'theme' )->validate_staged_source( $source, '', null, array( 'type' => 'theme' ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
	}

	public function test_another_components_install_is_not_judged(): void {
		$source = $this->package_dir( array( 'readme.txt' => 'not a plugin at all' ) );

		$result = $this->upgrader( 'plugin' )->validate_staged_source( $source, '', null, array( 'type' => 'theme' ) );

		$this->assertSame( $source, $result, 'Rejecting an unrelated install would make Puck someone else’s bug.' );
	}

	public function test_nothing_is_judged_when_no_puck_upgrade_is_running(): void {
		$source = $this->package_dir( array( 'readme.txt' => 'not a plugin at all' ) );

		$result = $this->upgrader( '' )->validate_staged_source( $source, '', null, array() );

		$this->assertSame( $source, $result );
	}

	/**
	 * The installed package's own file list becomes the manifest baseline, so a
	 * local-only file that was already in the directory when the deploy landed is
	 * not adopted as "already synced".
	 */
	public function test_the_package_file_list_is_captured_relative_to_its_root(): void {
		$source = $this->package_dir(
			array(
				'demo.php'         => "<?php\n// plugin header\n",
				'inc/helper.php'   => "<?php\n",
				'assets/js/app.js' => 'console.log(1);',
			)
		);

		$upgrader = $this->upgrader( 'plugin' );
		$upgrader->validate_staged_source( $source, '', null, array( 'type' => 'plugin' ) );

		$this->assertSame(
			array( 'assets/js/app.js', 'demo.php', 'inc/helper.php' ),
			$this->staged_tree( $upgrader ),
			'Paths must be relative to the staged root and include nested files.'
		);
	}

	/**
	 * A package that was refused is never installed, so it must define no
	 * baseline at all.
	 */
	public function test_a_rejected_package_defines_no_baseline(): void {
		$source = $this->package_dir( array( 'readme.txt' => 'no php here' ) );

		$upgrader = $this->upgrader( 'plugin' );
		$result   = $upgrader->validate_staged_source( $source, '', null, array( 'type' => 'plugin' ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( array(), $this->staged_tree( $upgrader ) );
	}
}
