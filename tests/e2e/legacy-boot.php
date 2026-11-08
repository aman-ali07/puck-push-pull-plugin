<?php
/**
 * Boots the declared-floor stack and runs the shared E2E assertions.
 *
 * This exists because of an interpreter trap. The main harness drives WP-CLI,
 * which ships in its own container on a modern PHP — so asserting the plugin
 * through it would prove PHP 8.2 behaviour while claiming the PHP 7.4 floor.
 * Here WordPress 6.0, the plugin, and every assertion run on the `wordpress`
 * container's PHP 7.4.
 *
 * PHP-CLI only: load WordPress, activate the plugin, then hand off to
 * assertions.php, which owns the checks and the exit code.
 *
 * Run: tests/e2e/legacy.sh
 *
 * @package Puck_Push_Pull
 */

// phpcs:disable WordPress.Security,WordPress.PHP.DiscouragedPHPFunctions -- test harness, never shipped.

$puck_root = getenv( 'WP_ROOT' );

if ( ! is_string( $puck_root ) || ! is_dir( $puck_root ) ) {
	$puck_root = '/var/www/html';
}

define( 'WP_USE_THEMES', false );
require $puck_root . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

printf( "PHP %s, WordPress %s\n", PHP_VERSION, get_bloginfo( 'version' ) );

$puck_plugin = 'puck-push-pull/puck-push-pull.php';

// Activation is part of what is being verified: it is the moment the schema is
// created by dbDelta() and the one moment a broken statement takes the site down.
if ( ! is_plugin_active( $puck_plugin ) ) {
	$puck_activated = activate_plugin( $puck_plugin );

	if ( is_wp_error( $puck_activated ) ) {
		printf( "  FAIL plugin activates\n       %s\n", $puck_activated->get_error_message() );
		exit( 1 );
	}

	echo "  ok   plugin activates\n";
} else {
	echo "  ok   plugin already active\n";
}

require __DIR__ . '/assertions.php';
