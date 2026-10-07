<?php
/**
 * Fired when the plugin is uninstalled.
 *
 * @package Puck_Push_Pull
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

// Purge database options.
delete_option( 'puck_repositories' );
delete_option( 'puck_settings' );
delete_option( 'puck_db_version' );

// Purge transients.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_puck_%' OR option_name LIKE '_transient_timeout_puck_%'" );

// Drop custom tables.
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}puck_logs" );
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}puck_manifests" );
