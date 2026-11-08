<?php
/**
 * In-container assertions for the end-to-end harness.
 *
 * Executed with `wp eval-file` inside the running WordPress container, so
 * WordPress and the plugin are fully loaded and `Puck_*` classes are available.
 *
 * This deliberately uses PHP instead of `wp db query`. `wp db query` shells out
 * to a `mysql` client that the `wordpress:cli` image does not reliably ship, so
 * the harness hung on the first schema check — and it hardcodes a `wp_` table
 * prefix that only matches a default install. Going through `$wpdb` removes
 * both dependencies and exercises the same database layer production uses.
 *
 * Prints one `ok`/`FAIL` line per assertion and exits non-zero on failure.
 *
 * @package Puck_Push_Pull
 */

// Only meaningful once WordPress is loaded. Under `wp eval-file` that happens
// automatically; the legacy harness (tests/e2e/legacy-boot.php) loads it from
// the PHP 7.4 web container, where WP-CLI is not installed and must not be
// used — the point there is to run on 7.4, not on a modern interpreter.
defined( 'ABSPATH' ) || exit( 1 );

global $wpdb;

$puck_e2e_failures = 0;

/**
 * Records and prints one assertion result.
 *
 * @param bool   $passed  Whether the assertion held.
 * @param string $message Human-readable description.
 * @param string $detail  Extra context, printed only on failure.
 * @return void
 */
function puck_e2e_assert( $passed, $message, $detail = '' ) {
	global $puck_e2e_failures;

	if ( $passed ) {
		printf( "ok   %s\n", $message );
		return;
	}

	++$puck_e2e_failures;
	printf( "FAIL %s\n", $message );

	if ( '' !== $detail ) {
		printf( "     %s\n", $detail );
	}
}

/*
 * 1. The schema must exist on a real MySQL server, under whatever prefix this
 *    install uses.
 */
$puck_e2e_all = $wpdb->get_col(
	$wpdb->prepare( 'SHOW TABLES LIKE %s', '%' . $wpdb->esc_like( 'puck' ) . '%' )
);
$puck_e2e_all = implode( ', ', (array) $puck_e2e_all );

foreach ( array( 'puck_logs', 'puck_manifests', 'puck_webhook_events' ) as $puck_e2e_suffix ) {
	$puck_e2e_table = $wpdb->prefix . $puck_e2e_suffix;
	$puck_e2e_found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $puck_e2e_table ) );

	puck_e2e_assert(
		$puck_e2e_found === $puck_e2e_table,
		"table $puck_e2e_suffix exists",
		"tables present: $puck_e2e_all"
	);
}

/*
 * 2. Idempotency is enforced by MySQL, not by application code, so prove the
 *    index exists and that a duplicate payload is actually rejected.
 */
$puck_e2e_events = $wpdb->prefix . 'puck_webhook_events';
$puck_e2e_index  = array();

foreach ( (array) $wpdb->get_results( "SHOW INDEX FROM {$puck_e2e_events}" ) as $puck_e2e_row ) {
	$puck_e2e_index[] = $puck_e2e_row->Key_name;
}

puck_e2e_assert(
	in_array( 'repo_payload', $puck_e2e_index, true ),
	'unique key repo_payload exists',
	'indexes: ' . implode( ', ', array_unique( $puck_e2e_index ) )
);

$puck_e2e_row = array(
	'repo_id'           => 'e2e-probe',
	'provider_event_id' => '',
	'payload_hash'      => str_repeat( 'a', 64 ),
	'received_at'       => gmdate( 'Y-m-d H:i:s' ),
);

$wpdb->insert( $puck_e2e_events, $puck_e2e_row );

// The second insert is expected to fail. WordPress logs it to the PHP error log
// as "WordPress database error Duplicate entry …", which is the assertion
// succeeding, not a fault in the plugin.
$wpdb->insert( $puck_e2e_events, $puck_e2e_row );
$puck_e2e_duplicate_rejected = ( 0 === (int) $wpdb->insert_id && '' !== (string) $wpdb->last_error );

puck_e2e_assert(
	$puck_e2e_duplicate_rejected,
	'a duplicate (repo_id, payload_hash) is rejected by the database',
	'second insert succeeded; the idempotency guarantee is not enforced'
);

$wpdb->delete( $puck_e2e_events, array( 'repo_id' => 'e2e-probe' ) );

/*
 * 3. The upgrade path must run against real options storage, not a double.
 */
update_option( 'puck_db_version', '1.0.9' );
Puck_Activator::maybe_upgrade();

$puck_e2e_version = (string) get_option( 'puck_db_version' );

puck_e2e_assert(
	PUCK_DB_VERSION === $puck_e2e_version,
	'maybe_upgrade() advanced puck_db_version to ' . PUCK_DB_VERSION,
	"got '$puck_e2e_version'"
);

/*
 * 4. The backup directory and its server guards must exist on a real uploads
 *    directory. `get_backup_dir()` creates and protects it on first call.
 */
$puck_e2e_manager = new Puck_Backup_Manager();
$puck_e2e_dir     = $puck_e2e_manager->get_backup_dir();

puck_e2e_assert(
	1 === preg_match( '/puck-backups-[0-9a-f]{12}$/', $puck_e2e_dir ),
	'backup directory uses an unguessable name',
	"got '$puck_e2e_dir'"
);

foreach ( array( '.htaccess', 'web.config', 'index.php' ) as $puck_e2e_guard ) {
	puck_e2e_assert(
		file_exists( trailingslashit( $puck_e2e_dir ) . $puck_e2e_guard ),
		"guard file $puck_e2e_guard written"
	);
}

/*
 * The background deploy queue is an option-backed class with no database of its
 * own, so the only thing worth asserting here is that it loads and reads on this
 * PHP version — its behaviour is covered by the deploy path and the unit suite.
 */
puck_e2e_assert(
	class_exists( 'Puck_Deploy_Queue' ) && is_array( Puck_Deploy_Queue::jobs() ),
	'the deploy queue loads and its job store is readable'
);

exit( 0 === $puck_e2e_failures ? 0 : 1 );
