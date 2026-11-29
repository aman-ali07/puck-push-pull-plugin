<?php
/**
 * RTL asset contract tests.
 *
 * `wp_style_add_data( 'puck-admin-css', 'rtl', 'replace' )` makes WordPress
 * load `puck-admin-rtl.css` instead of `puck-admin.css` when the admin
 * language is RTL. If that sibling file is missing, WordPress emits the LTR
 * sheet unchanged and RTL users get tooltips and the native-sync overlay card
 * pinned to the wrong edge — a defect invisible to anyone testing in English.
 *
 * These cases pin the pairing, not the pixel result: an RTL layout can only be
 * confirmed by looking at it.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Unit;

use Puck\Tests\TestCase;

/**
 * Pins the RTL stylesheet contract.
 */
final class AdminRtlAssetsTest extends TestCase {

	/**
	 * Selectors that carry an asymmetric physical offset in the LTR sheet and
	 * therefore must be mirrored.
	 *
	 * @var string[]
	 */
	private const MIRRORED_SELECTORS = array(
		'#puck-btn-open-add-modal',
		'.puck-action-delete',
		'.puck-native-sync-card',
		'.puck-native-overlay-bar',
		'.puck-native-plugin-badge',
		'.puck-install-note',
		'.puck-install-detect',
		'.puck-install-error-summary',
		'.puck-install-progress',
		'.puck-spinner',
	);

	/**
	 * Reads an asset relative to the plugin root.
	 *
	 * @param string $relative Path below the plugin directory.
	 * @return string
	 */
	private function asset( string $relative ): string {
		$path = PUCK_PLUGIN_DIR . $relative;
		$this->assertFileExists( $path );

		return (string) file_get_contents( $path );
	}

	/**
	 * The sheet WordPress will look for must actually ship.
	 */
	public function test_rtl_stylesheet_ships_next_to_the_ltr_sheet(): void {
		$this->asset( 'assets/css/puck-admin.css' );
		$this->asset( 'assets/css/puck-admin-rtl.css' );
	}

	/**
	 * Every selector with a physical offset must be mirrored, and every
	 * override must still refer to a selector the LTR sheet defines.
	 */
	public function test_rtl_sheet_mirrors_the_same_selectors_as_the_ltr_sheet(): void {
		$ltr = $this->asset( 'assets/css/puck-admin.css' );
		$rtl = $this->asset( 'assets/css/puck-admin-rtl.css' );

		foreach ( self::MIRRORED_SELECTORS as $selector ) {
			$this->assertStringContainsString( $selector, $rtl, "{$selector} must be mirrored for RTL." );
			$this->assertStringContainsString( $selector, $ltr, "{$selector} is overridden for RTL but no longer exists in the LTR sheet." );
		}
	}
}
