<?php
/**
 * Unit tests for the add-from-Git admin screens.
 *
 * The two native "add new" screens share one form, and the asset test pins the
 * contract their JavaScript relies on: the standalone puckInstallData object
 * must be localized without changing the dashboard's puckData payload.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Unit;

use Brain\Monkey\Functions;
use Puck\Tests\TestCase;

/**
 * Pins menu registration, form markup and asset localization.
 */
final class AdminInstallPagesTest extends TestCase {

	/**
	 * Localized objects captured from wp_localize_script().
	 *
	 * @var array<string, array>
	 */
	private $localized = array();

	/**
	 * Script handles captured from wp_enqueue_script().
	 *
	 * @var string[]
	 */
	private $enqueued = array();

	protected function setUp(): void {
		parent::setUp();

		Functions\when( '__' )->returnArg( 1 );
		Functions\when( 'esc_html__' )->returnArg( 1 );
		Functions\when( 'esc_attr__' )->returnArg( 1 );
		Functions\when( 'esc_html' )->returnArg( 1 );
		Functions\when( 'esc_attr' )->returnArg( 1 );
		Functions\when( 'esc_url' )->returnArg( 1 );
		Functions\when( 'esc_url_raw' )->returnArg( 1 );
		Functions\when( 'esc_html_e' )->alias(
			static function ( $text ) {
				echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- double for an escaping function.
			}
		);
		Functions\when( 'esc_attr_e' )->alias(
			static function ( $text ) {
				echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- double for an escaping function.
			}
		);
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'plugins_url' )->justReturn( '' );
		Functions\when( 'admin_url' )->returnArg( 1 );
		Functions\when( 'rest_url' )->justReturn( 'https://example.test/wp-json/puck/v1/admin' );
		Functions\when( 'wp_create_nonce' )->justReturn( 'rest-nonce' );
		Functions\when( 'get_plugins' )->justReturn( array() );
		Functions\when( 'add_menu_page' )->justReturn( true );
		Functions\when( 'wp_enqueue_style' )->justReturn( true );
		Functions\when( 'wp_style_add_data' )->justReturn( true );

		$this->localized = array();
		$this->enqueued  = array();
		$localized       = &$this->localized;
		$enqueued        = &$this->enqueued;

		Functions\when( 'wp_enqueue_script' )->alias(
			static function ( $handle ) use ( &$enqueued ) {
				$enqueued[] = $handle;
			}
		);
		Functions\when( 'wp_localize_script' )->alias(
			static function ( $handle, $name, $data ) use ( &$localized ) {
				$localized[ $name ] = $data;
			}
		);
	}

	/**
	 * Builds the admin controller over real collaborators.
	 *
	 * @return \Puck_Admin
	 */
	private function admin(): \Puck_Admin {
		$registry = new \Puck_Repository_Registry();

		return new \Puck_Admin(
			$registry,
			new \Puck_Push_Manager( $registry, new \Puck_Manifest_Scanner() ),
			new \Puck_Update_Manager( $registry )
		);
	}

	public function test_register_menu_adds_both_native_submenus(): void {
		$calls = array( 'theme' => array(), 'plugin' => array() );
		$theme = &$calls['theme'];
		$plugin = &$calls['plugin'];

		Functions\when( 'add_theme_page' )->alias(
			static function () use ( &$theme ) {
				$theme[] = func_get_args();
			}
		);
		Functions\when( 'add_plugins_page' )->alias(
			static function () use ( &$plugin ) {
				$plugin[] = func_get_args();
			}
		);

		$admin = $this->admin();
		$admin->register_menu();

		$this->assertCount( 1, $calls['theme'] );
		$this->assertSame(
			array( 'Add Theme from Git', 'Add Theme from Git', 'manage_options', 'puck-add-theme', array( $admin, 'render_add_theme_page' ) ),
			$calls['theme'][0]
		);
		$this->assertCount( 1, $calls['plugin'] );
		$this->assertSame(
			array( 'Add Plugin from Git', 'Add Plugin from Git', 'manage_options', 'puck-add-plugin', array( $admin, 'render_add_plugin_page' ) ),
			$calls['plugin'][0]
		);
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function install_page_provider(): array {
		return array(
			'theme page'  => array( 'render_add_theme_page', 'theme' ),
			'plugin page' => array( 'render_add_plugin_page', 'plugin' ),
		);
	}

	/**
	 * @dataProvider install_page_provider
	 * @param string $callback Render method under test.
	 * @param string $type     Expected form entity type.
	 */
	public function test_install_pages_render_the_shared_form( string $callback, string $type ): void {
		ob_start();
		$this->admin()->$callback();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'id="puck-install-form"', $html );
		$this->assertStringContainsString( 'data-type="' . $type . '"', $html );
		$this->assertStringContainsString( 'type="url" id="puck_install_url" name="url"', $html );
		$this->assertStringContainsString( 'required spellcheck="false" autocomplete="url"', $html );
		$this->assertStringContainsString( 'aria-describedby="puck_install_url_hint puck_install_url_error"', $html );
		$this->assertStringContainsString( 'id="puck_install_url_hint" class="puck-install-hint"', $html );
		$this->assertStringContainsString( 'id="puck_install_detect" class="puck-install-detect" aria-live="polite"', $html );
		$this->assertStringContainsString( 'id="puck_install_url_error" class="puck-install-error-text" role="alert" hidden', $html );
		$this->assertStringContainsString( 'id="puck_install_advanced_toggle" class="puck-install-advanced-toggle" aria-expanded="false" aria-controls="puck-install-advanced"', $html );
		$this->assertStringContainsString( 'id="puck-install-advanced" class="puck-install-advanced" hidden', $html );
		$this->assertStringContainsString( 'id="puck_install_provider"', $html );
		$this->assertStringContainsString( 'GitHub', $html );
		$this->assertStringContainsString( 'GitLab', $html );
		$this->assertStringContainsString( 'Bitbucket', $html );
		$this->assertStringContainsString( 'puck.json', $html );
		$this->assertStringContainsString( 'Already installed? Connect an existing theme or plugin', $html );
		$this->assertStringContainsString( 'id="puck-btn-install"', $html );
		$this->assertStringContainsString( 'class="puck-spinner" aria-hidden="true"', $html );
		$this->assertStringContainsString( 'id="puck-install-error" class="puck-install-error-summary" role="alert" hidden', $html );
		$this->assertStringContainsString( 'type="password"', $html );
		$this->assertStringContainsString( 'autocomplete="off"', $html );
		$this->assertStringNotContainsString( 'value="ghp_', $html );
	}

	/**
	 * The provider must never default to GitHub: an empty first option keeps
	 * the installer's URL parsing authoritative.
	 *
	 * @dataProvider install_page_provider
	 * @param string $callback Render method under test.
	 * @param string $type     Expected form entity type.
	 */
	public function test_install_provider_select_starts_with_one_blank_option( string $callback, string $type ): void {
		ob_start();
		$this->admin()->$callback();
		$html = (string) ob_get_clean();

		$this->assertSame( 1, preg_match( '/<select id="puck_install_provider"[^>]*>(.*?)<\/select>/s', $html, $matches ) );
		preg_match_all( '/<option value="([^"]*)"/', $matches[1], $options );

		$this->assertSame( array( '', 'github', 'gitlab', 'bitbucket' ), $options[1] );
		$this->assertSame( 1, count( array_keys( $options[1], '', true ) ) );
		$this->assertStringContainsString( 'Detect from URL', $matches[1] );
	}

	/**
	 * @return string[]
	 */
	public static function install_hook_provider(): array {
		return array(
			'appearance page' => array( 'appearance_page_puck-add-theme' ),
			'plugins page'    => array( 'plugins_page_puck-add-plugin' ),
		);
	}

	/**
	 * @dataProvider install_hook_provider
	 * @param string $hook Admin page hook suffix.
	 */
	public function test_install_pages_localize_puck_install_data( string $hook ): void {
		$this->admin()->enqueue_assets( $hook );

		$this->assertContains( 'puck-admin-js', $this->enqueued );
		$this->assertArrayHasKey( 'puckInstallData', $this->localized );
		$this->assertArrayNotHasKey( 'puckData', $this->localized );

		$data = $this->localized['puckInstallData'];
		$this->assertSame( 'https://example.test/wp-json/puck/v1/admin', $data['restUrl'] );
		$this->assertSame( 'rest-nonce', $data['nonce'] );
		$this->assertSame( 'admin.php?page=puck-push-pull', $data['overviewUrl'] );
		$this->assertSame(
			array(
				'github'    => 'GitHub',
				'gitlab'    => 'GitLab',
				'bitbucket' => 'Bitbucket',
			),
			$data['providers']
		);
		foreach (
			array(
				'installing', 'success', 'error', 'pushConfig',
				'enterUrl', 'unsupportedHost', 'readingInstalling', 'detected',
				'installedTheme', 'installedPlugin', 'activateTheme', 'activatePlugin',
				'viewOverview', 'targetExistsHint', 'connectionFailedHint',
				'pushConfigProgress', 'checkingChanges', 'noChanges',
			) as $key
		) {
			$this->assertArrayHasKey( $key, $data['strings'] );
		}
	}

	public function test_install_notice_links_to_the_matching_page(): void {
		foreach ( array( 'themes.php' => 'puck-add-theme', 'plugins.php' => 'puck-add-plugin' ) as $page => $slug ) {
			$GLOBALS['pagenow'] = $page;

			ob_start();
			$this->admin()->render_install_notices();
			$html = (string) ob_get_clean();

			$this->assertStringContainsString( 'puck-install-notice', $html );
			$this->assertStringContainsString( 'admin.php?page=' . $slug, $html );
		}

		$GLOBALS['pagenow'] = 'index.php';
		ob_start();
		$this->admin()->render_install_notices();
		$this->assertSame( '', (string) ob_get_clean() );
		unset( $GLOBALS['pagenow'] );
	}

	public function test_dashboard_still_localizes_puck_data(): void {
		$this->admin()->enqueue_assets( 'toplevel_page_puck-push-pull' );

		$this->assertArrayHasKey( 'puckData', $this->localized );
		$this->assertArrayNotHasKey( 'puckInstallData', $this->localized );
	}
}
