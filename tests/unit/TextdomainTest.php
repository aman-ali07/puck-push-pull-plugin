<?php
/**
 * Translation loading test.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Unit;

use Brain\Monkey\Functions;
use Puck\Tests\TestCase;

/**
 * The header declares `Text Domain` and `Domain Path: /languages`, which only
 * take effect for WordPress.org-distributed plugins. Without an explicit load,
 * a language pack dropped into `languages/` silently does nothing on a
 * self-hosted install — a bug that is invisible to English-only testing.
 */
final class TextdomainTest extends TestCase {

	/**
	 * The textdomain must resolve to this plugin's own languages directory.
	 */
	public function test_textdomain_loads_from_the_plugin_languages_directory(): void {
		$captured = array();

		Functions\when( 'load_plugin_textdomain' )->alias(
			function ( $domain, $deprecated, $path ) use ( &$captured ) {
				$captured = array( $domain, $deprecated, $path );

				return true;
			}
		);

		\puck_push_pull()->load_textdomain();

		$this->assertSame( 'puck-push-pull', $captured[0], 'The textdomain must match the plugin header.' );
		$this->assertFalse( $captured[1], 'The deprecated-locations argument must stay false.' );
		$this->assertSame( 'puck-push-pull/languages', $captured[2], 'Translations must load from the plugin\'s own languages directory.' );
	}

	/**
	 * The directory referenced by the load path must exist in the shipped plugin.
	 */
	public function test_languages_directory_exists(): void {
		$this->assertDirectoryExists( PUCK_PLUGIN_DIR . 'languages' );
		$this->assertFileExists( PUCK_PLUGIN_DIR . 'languages/index.php' );
	}
}
