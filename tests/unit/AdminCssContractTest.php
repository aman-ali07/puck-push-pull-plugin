<?php
/**
 * Install UX stylesheet contract tests.
 *
 * These cases pin the CSS surface the install form markup relies on: hint,
 * detection, error and advanced fields, the busy spinner, and a focus ring for
 * every newly interactive affordance. They read the shipped stylesheet from
 * disk rather than rendering markup, because a missing rule degrades silently
 * (an error message without its rose tint, a toggle without a focus ring).
 *
 * Visual confirmation — spacing, colour balance, spinner motion on small
 * screens — is manual; no pixel results are asserted here.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Unit;

use Puck\Tests\TestCase;

/**
 * Pins the install UX selectors present in the admin stylesheet.
 */
final class AdminCssContractTest extends TestCase {

	/**
	 * Header that starts the install UX rules at the end of the sheet.
	 */
	private const INSTALL_UX_MARKER = 'Add from Git — install UX feedback';

	/**
	 * Selectors the install form markup depends on.
	 *
	 * @var string[]
	 */
	private const NEW_SELECTORS = array(
		'#puck_install_url_hint',
		'.puck-install-hint',
		'#puck_install_detect',
		'.puck-install-detect',
		'#puck_install_url_error',
		'.puck-install-error-text',
		'#puck_install_advanced_toggle',
		'.puck-install-advanced-toggle',
		'#puck-install-advanced',
		'.puck-install-advanced',
		'#puck-install-error',
		'.puck-install-error-summary',
		'.puck-spinner',
	);

	/**
	 * Reads the admin stylesheet from the plugin directory.
	 *
	 * @return string
	 */
	private function stylesheet(): string {
		$path = PUCK_PLUGIN_DIR . 'assets/css/puck-admin.css';
		$this->assertFileExists( $path );

		return (string) file_get_contents( $path );
	}

	/**
	 * Only the appended install UX block, so raw colours elsewhere in the sheet
	 * do not make this check fail.
	 *
	 * @return string
	 */
	private function install_ux_css(): string {
		$css   = $this->stylesheet();
		$start = strpos( $css, self::INSTALL_UX_MARKER );
		$this->assertNotFalse( $start, 'Install UX section marker must exist.' );

		return substr( $css, (int) $start );
	}

	/**
	 * Every selector in the markup contract must have at least one rule.
	 */
	public function test_install_ux_selectors_are_styled(): void {
		$css = $this->install_ux_css();

		foreach ( self::NEW_SELECTORS as $selector ) {
			$this->assertStringContainsString( $selector, $css, "{$selector} must be styled." );
		}
	}

	/**
	 * Disabled buttons must be styled, not left to the browser default.
	 */
	public function test_disabled_button_rule_exists(): void {
		$this->assertStringContainsString( '.puck-btn:disabled', $this->install_ux_css() );
	}

	/**
	 * Focus rings must come from the design token, never a one-off colour.
	 */
	public function test_focus_visible_block_uses_the_primary_token(): void {
		$css = $this->install_ux_css();

		preg_match( '/\.puck-btn:focus-visible[^{}]*\{[^}]*\}/', $css, $matches );
		$this->assertArrayHasKey( 0, $matches, 'A :focus-visible block must exist.' );
		$this->assertStringContainsString( 'var(--puck-primary)', $matches[0] );
	}

	/**
	 * The new rules must reuse tokens rather than introduce raw hex colours.
	 */
	public function test_new_rules_do_not_introduce_raw_hex_colours(): void {
		$this->assertSame( 0, preg_match( '/#[0-9a-fA-F]{3,8}\b/', $this->install_ux_css() ) );
	}
}
