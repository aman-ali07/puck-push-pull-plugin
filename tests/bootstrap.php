<?php
/**
 * PHPUnit bootstrap for Puck Push & Pull.
 *
 * The plugin has no runtime Composer dependencies. `vendor/autoload.php` is
 * only needed for the dev tooling (PHPUnit, Brain Monkey).
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/fixtures/wp/' );
define( 'PUCK_TESTS_DIR', __DIR__ );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'WP_PLUGIN_DIR', ABSPATH . 'wp-content/plugins' );

// Deterministic WordPress salts so the vault derives a stable key.
define( 'AUTH_KEY', 'test-auth-key-puck' );
define( 'SECURE_AUTH_KEY', 'test-secure-auth-key-puck' );
define( 'LOGGED_IN_KEY', 'test-logged-in-key-puck' );
define( 'LOGGED_IN_SALT', 'test-logged-in-salt-puck' );

// Only the functions called while loading the plugin file are stubbed here.
// Runtime WordPress functions are mocked per-test with Brain Monkey.
if ( ! function_exists( 'plugin_dir_path' ) ) {
	function plugin_dir_path( $file ) {
		return rtrim( dirname( $file ), '/\\' ) . '/';
	}
}

if ( ! function_exists( 'plugin_basename' ) ) {
	function plugin_basename( $file ) {
		return 'puck-push-pull/puck-push-pull.php';
	}
}

if ( ! function_exists( 'register_activation_hook' ) ) {
	function register_activation_hook( $file, $callback ) {
		return true;
	}
}

if ( ! function_exists( 'register_deactivation_hook' ) ) {
	function register_deactivation_hook( $file, $callback ) {
		return true;
	}
}

if ( ! function_exists( 'add_action' ) ) {
	function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
		return true;
	}
}

if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
		return true;
	}
}

if ( ! function_exists( 'remove_filter' ) ) {
	function remove_filter( $hook, $callback, $priority = 10 ) {
		return true;
	}
}

$autoload = dirname( __DIR__ ) . '/vendor/autoload.php';
if ( is_file( $autoload ) ) {
	require_once $autoload;
}
/*
 * A missing autoloader is only fatal for the PHPUnit suites, which need Brain
 * Monkey and PHPUnit from vendor/. The PHP 7.4 compatibility smoke check has no
 * dev dependencies by design — it runs on the interpreter the plugin advertises
 * support for, where PHPUnit 10 cannot even be installed — so it must be able to
 * load the plugin without one. The suites that do need it declare that below.
 */
require_once __DIR__ . '/Support/wp-stubs.php';

spl_autoload_register(
	static function ( $class ) {
		$prefix = 'Puck\\Tests\\';
		if ( 0 !== strncmp( $class, $prefix, strlen( $prefix ) ) ) {
			return;
		}

		$relative = substr( $class, strlen( $prefix ) );
		$path     = __DIR__ . '/' . str_replace( '\\', '/', $relative ) . '.php';
		if ( is_file( $path ) ) {
			require_once $path;
		}
	}
);

require_once dirname( __DIR__ ) . '/puck-push-pull.php';
