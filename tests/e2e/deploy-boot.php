<?php
/**
 * Deploy-path end-to-end checks.
 *
 * The other harnesses prove the schema, the floors, and the storage layer. None
 * of them has ever driven a real `Plugin_Upgrader`, which is the feature the
 * plugin exists for. This script deploys a fixture package through
 * `Puck_Silent_Upgrader::upgrade()` and then deploys a deliberately broken one
 * to prove the fail-closed backup, the post-deploy health check, and the
 * automatic rollback all work against WordPress's real upgrader rather than a
 * double.
 *
 * Runs inside the WordPress container via `wp eval-file`, so it uses the same
 * PHP and the same WordPress that production would.
 *
 * Prints one `ok`/`FAIL` line per check and exits non-zero on failure.
 *
 * @package Puck_Push_Pull
 */

// Only meaningful once WordPress is loaded.
defined( 'ABSPATH' ) || exit( 1 );

/*
 * `download_url()` fetches packages through `wp_safe_remote_get()`, which sets
 * `reject_unsafe_urls` and therefore refuses private or non-resolvable hosts.
 * The harness serves the fixture package from the `wordpress` service on the
 * Compose network, so that guard has to be lifted for the test only — the
 * package never leaves the Docker network.
 */
add_filter(
	'http_request_args',
	static function ( $args ) {
		$args['reject_unsafe_urls'] = false;

		return $args;
	}
);

global $wpdb;

/**
 * Number of failed checks, shared by the recorder and the summary.
 *
 * Both readers must go through `$GLOBALS` under the same key: `wp eval-file`
 * evals this file inside a method, so neither a file-scope variable nor a
 * per-function `static` is visible across functions. Getting this wrong makes
 * a failing run report zero failures.
 *
 * @return int
 */
function puck_deploy_failures() {
	return isset( $GLOBALS['puck_deploy_failures'] ) ? (int) $GLOBALS['puck_deploy_failures'] : 0;
}

$GLOBALS['puck_deploy_failures'] = 0;

/**
 * Records and prints one check.
 *
 * @param bool   $passed  Whether the check held.
 * @param string $message Human-readable description.
 * @param string $detail  Extra context, printed only on failure.
 * @return void
 */
function puck_deploy_check( $passed, $message, $detail = '' ) {
	if ( $passed ) {
		printf( "ok   %s\n", $message );
		return;
	}

	$GLOBALS['puck_deploy_failures'] = puck_deploy_failures() + 1;

	printf( "FAIL %s\n", $message );

	if ( '' !== $detail ) {
		printf( "     %s\n", $detail );
	}
}
/**
 * Builds a fixture package zip.
 *
 * @param string                $path    Archive path.
 * @param string                $slug    Top-level directory inside the archive.
 * @param string                $version Version written into the plugin header.
 * @param bool                  $nested  Nest the files one directory deeper, which
 *                                      is the packaging failure a real user hits.
 * @return bool
 */
function puck_deploy_build_package( $path, $slug, $version, $nested = false ) {
	$zip = new ZipArchive();

	if ( true !== $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
		return false;
	}

	$prefix = $nested ? $slug . '/' . $slug . '/' : $slug . '/';

	$zip->addFromString(
		$prefix . $slug . '.php',
		"<?php\n/**\n * Plugin Name: Puck E2E Fixture\n * Version: {$version}\n */\n"
	);
	$zip->addFromString( $prefix . 'VERSION.txt', $version );

	return $zip->close();
}

/**
 * Points WordPress at a local package, the same way an update transient would.
 *
 * @param string $package_url  Package URL, e.g. `file:///tmp/puck-e2e-v2.zip`.
 * @param string $plugin_file Relative plugin file, e.g. `slug/slug.php`.
 * @param string $version     Advertised new version.
 * @param string $installed   Currently installed version.
 * @return void
 */
/*
 * Test isolation: `Puck_Update_Manager` rewrites the plugin update transient
 * from the registry on every read and write (both
 * `pre_set_site_transient_update_plugins` and `site_transient_update_plugins`),
 * which replaces the fixture's package URL with `package => ''` because the
 * registry entry has no reachable provider.
 *
 * Removing the filters once is not enough: `remove_all_filters()` only drops
 * callbacks already registered, and the update manager is initialised after
 * this point. Re-asserting the fixture entry on every read of the transient is
 * order-independent, and it is what core actually consumes —
 * `Plugin_Upgrader::upgrade()` returns `false` outright when
 * `$transient->response[$plugin]` is missing, which is the silent no-op this
 * harness exists to catch.
 */
remove_all_filters( 'pre_set_site_transient_update_plugins' );
remove_all_filters( 'site_transient_update_plugins' );

/**
 * @var array|null Package entry that must survive every transient read.
 */
$GLOBALS['puck_deploy_update_entry'] = null;

add_filter(
	'site_transient_update_plugins',
	static function ( $transient ) {
		$entry = $GLOBALS['puck_deploy_update_entry'];

		if ( ! is_object( $transient ) || ! is_array( $entry ) ) {
			return $transient;
		}

		if ( ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
			$transient->response = array();
		}

		$file = key( $entry );

		$transient->response[ $file ] = current( $entry );

		if ( isset( $transient->no_update[ $file ] ) ) {
			unset( $transient->no_update[ $file ] );
		}

		return $transient;
	},
	PHP_INT_MAX
);

function puck_deploy_offer_update( $package_url, $plugin_file, $version, $installed ) {
	$updates = (object) array(
		'last_checked' => time(),
		'checked'      => array( $plugin_file => $installed ),
		'response'     => array(
			$plugin_file => (object) array(
				'slug'        => dirname( $plugin_file ),
				'plugin'      => $plugin_file,
				'new_version' => $version,
				'package'     => $package_url,
			),
		),
	);

	set_site_transient( 'update_plugins', $updates );

	$GLOBALS['puck_deploy_update_entry'] = array( $plugin_file => $updates->response[ $plugin_file ] );
}

$puck_deploy_slug        = 'puck-e2e-fixture';
$puck_deploy_plugin_file = $puck_deploy_slug . '/' . $puck_deploy_slug . '.php';
$puck_deploy_dir         = WP_PLUGIN_DIR . '/' . $puck_deploy_slug;
$puck_deploy_sha         = 'e2e5ha0123456789abcdef0123456789abcdef0';

// Packages are served over HTTP from the site's own uploads directory, so the
// real download path in WP_Upgrader runs rather than being short-circuited.
/*
 * Instrumentation. When WordPress silently declines to install a valid
 * package, guessing at the reason costs more than recording it: these three
 * probes capture the package URL the upgrader was handed, whether the HTTP
 * fetch happened and what it returned, and whether WordPress ever reached the
 * "process complete" stage. Printed only when the good deploy fails.
 */
$GLOBALS['puck_deploy_trace'] = array();

add_filter(
	'upgrader_pre_download',
	static function ( $reply, $package = '' ) {
		$GLOBALS['puck_deploy_trace'][] = 'upgrader_pre_download package=' . var_export( $package, true );

		return $reply;
	},
	1,
	2
);

add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		$GLOBALS['puck_deploy_trace'][] = 'http ' . ( isset( $args['method'] ) ? $args['method'] : 'GET' ) . ' ' . $url;

		return $pre;
	},
	1,
	3
);

add_action(
	'upgrader_process_complete',
	static function ( $upgrader, $data ) {
		$GLOBALS['puck_deploy_trace'][] = 'upgrader_process_complete action=' . ( isset( $data['action'] ) ? $data['action'] : '?' );
	},
	1,
	2
);

$puck_deploy_uploads     = wp_upload_dir();
$puck_deploy_base_url    = 'http://wordpress' . wp_make_link_relative( $puck_deploy_uploads['baseurl'] );
$puck_deploy_zip_v2_name = 'puck-e2e-v2.zip';
$puck_deploy_zip_bad_name = 'puck-e2e-bad.zip';
$puck_deploy_zip_v3_name  = 'puck-e2e-v3.zip';
$puck_deploy_zip_v2      = trailingslashit( $puck_deploy_uploads['basedir'] ) . $puck_deploy_zip_v2_name;
$puck_deploy_zip_bad     = trailingslashit( $puck_deploy_uploads['basedir'] ) . $puck_deploy_zip_bad_name;
$puck_deploy_v2_url      = $puck_deploy_base_url . '/' . $puck_deploy_zip_v2_name;
$puck_deploy_bad_url     = $puck_deploy_base_url . '/' . $puck_deploy_zip_bad_name;
$puck_deploy_zip_v3      = trailingslashit( $puck_deploy_uploads['basedir'] ) . $puck_deploy_zip_v3_name;
$puck_deploy_v3_url      = $puck_deploy_base_url . '/' . $puck_deploy_zip_v3_name;

/*
 * Preconditions. A missing extension must be reported as a harness problem,
 * not mistaken for a deploy defect.
 */
puck_deploy_check( class_exists( 'ZipArchive' ), 'ZipArchive available (backups and package inspection)' );
puck_deploy_check( class_exists( 'Plugin_Upgrader' ) || file_exists( ABSPATH . 'wp-admin/includes/class-wp-upgrader.php' ), 'WordPress upgrader classes are loadable' );

/*
 * 1. An existing installation, so the upgrade path is exercised rather than a
 *    fresh install (upgrades are where snapshot and rollback matter).
 */
if ( ! is_dir( $puck_deploy_dir ) ) {
	wp_mkdir_p( $puck_deploy_dir );
}
file_put_contents(
	trailingslashit( $puck_deploy_dir ) . $puck_deploy_slug . '.php',
	"<?php\n/**\n * Plugin Name: Puck E2E Fixture\n * Version: 1.0.0\n */\n"
);
file_put_contents( trailingslashit( $puck_deploy_dir ) . 'VERSION.txt', '1.0.0' );

puck_deploy_check( '1.0.0' === file_get_contents( trailingslashit( $puck_deploy_dir ) . 'VERSION.txt' ), 'fixture installed at version 1.0.0' );

/*
 * 2. Registry record. `last_commit_sha` is set so the `.gitcommit` stamp is
 *    asserted below, not silently skipped.
 */
$puck_deploy_registry = new Puck_Repository_Registry();
$puck_deploy_registry->save(
	array(
		'type'            => 'plugin',
		'slug'            => $puck_deploy_slug,
		'name'            => 'Puck E2E Fixture',
		'provider'        => 'github',
		'last_commit_sha' => $puck_deploy_sha,
	)
);

$puck_deploy_repo = $puck_deploy_registry->get_by_slug( $puck_deploy_slug, 'plugin' );
puck_deploy_check( is_array( $puck_deploy_repo ), 'repository registered in the registry' );

/*
 * 3. A good package: deploy must succeed and land the new files.
 */
puck_deploy_check(
	puck_deploy_build_package( $puck_deploy_zip_v2, $puck_deploy_slug, '2.0.0' ),
	'built the 2.0.0 package'
);
puck_deploy_offer_update( $puck_deploy_v2_url, $puck_deploy_plugin_file, '2.0.0', '1.0.0' );
// `false` is deliberate: `wp_clean_plugins_cache( true )` calls
// `delete_site_transient( 'update_plugins' )`, which would erase the entry set
// on the line above, and core then returns `false` before it downloads
// anything. Only the plugin cache needs resetting here.
wp_clean_plugins_cache( false );

/*
 * Core reads the package URL from this transient, so assert the fixture entry
 * survived the plugin's own rewriter before blaming the deploy. Without this,
 * a missing entry and a broken download look identical from the outside.
 */
$puck_deploy_transient = get_site_transient( 'update_plugins' );
$puck_deploy_entry     = is_object( $puck_deploy_transient ) && isset( $puck_deploy_transient->response[ $puck_deploy_plugin_file ] )
	? $puck_deploy_transient->response[ $puck_deploy_plugin_file ]
	: null;

puck_deploy_check(
	is_object( $puck_deploy_entry ) && $puck_deploy_v2_url === (string) $puck_deploy_entry->package,
	'the update transient exposes the fixture package to core',
	sprintf(
		"expected key %s, got %s; package=%s",
		$puck_deploy_plugin_file,
		implode( ', ', is_object( $puck_deploy_transient ) && isset( $puck_deploy_transient->response ) ? array_keys( $puck_deploy_transient->response ) : array( '<no response>' ) ),
		is_object( $puck_deploy_entry ) ? var_export( $puck_deploy_entry->package, true ) : '<absent>'
	)
);

$puck_deploy_upgrader = new Puck_Silent_Upgrader( $puck_deploy_registry, new Puck_Backup_Manager() );
$puck_deploy_result   = $puck_deploy_upgrader->upgrade( $puck_deploy_slug, 'plugin' );

puck_deploy_check(
	true === $puck_deploy_result,
	'upgrade() returns true for a valid package',
	( is_wp_error( $puck_deploy_result ) ? $puck_deploy_result->get_error_message() : var_export( $puck_deploy_result, true ) )
		. "\n   trace:\n     " . implode( "\n     ", $GLOBALS['puck_deploy_trace'] )
);

$puck_deploy_installed = (string) file_get_contents( trailingslashit( $puck_deploy_dir ) . 'VERSION.txt' );

puck_deploy_check(
	'2.0.0' === $puck_deploy_installed,
	'the deployed files are live (VERSION.txt is 2.0.0)',
	"got '$puck_deploy_installed'"
);

$puck_deploy_stamp = (string) file_get_contents( trailingslashit( $puck_deploy_dir ) . '.gitcommit' );

puck_deploy_check(
	$puck_deploy_sha === $puck_deploy_stamp,
	'.gitcommit stamp records the deployed revision',
	"got '$puck_deploy_stamp'"
);

/*
 * 4. A broken package: it must be refused while still staged, so the live
 *    entity is never replaced at all. This is the difference phase 2b makes —
 *    before it, the only defence was noticing afterwards and restoring a
 *    snapshot, which left a window where the site was broken.
 */
puck_deploy_check(
	puck_deploy_build_package( $puck_deploy_zip_bad, $puck_deploy_slug, '3.0.0', true ),
	'built the nested-wrapper package (a real packaging mistake)'
);
puck_deploy_offer_update( $puck_deploy_bad_url, $puck_deploy_plugin_file, '3.0.0', '2.0.0' );
// See the note above: keep the transient, refresh only the plugin cache.
wp_clean_plugins_cache( false );

$puck_deploy_stamp_before = (string) file_get_contents( trailingslashit( $puck_deploy_dir ) . '.gitcommit' );
$puck_deploy_bad_result   = $puck_deploy_upgrader->upgrade( $puck_deploy_slug, 'plugin' );

puck_deploy_check(
	is_wp_error( $puck_deploy_bad_result ) && 'puck_deploy_unhealthy' === $puck_deploy_bad_result->get_error_code(),
	'a package with no top-level PHP file is rejected as unhealthy',
	is_wp_error( $puck_deploy_bad_result ) ? 'got code ' . $puck_deploy_bad_result->get_error_code() : 'upgrade() reported success'
);

/*
 * The message says which point rejected it. A regression that quietly moves the
 * check back to after installation would still return the same error code, so
 * the code alone cannot tell the two designs apart.
 */
puck_deploy_check(
	is_wp_error( $puck_deploy_bad_result ) && false !== strpos( $puck_deploy_bad_result->get_error_message(), 'before installation' ),
	'the unhealthy package is rejected before it replaces the live entity',
	is_wp_error( $puck_deploy_bad_result ) ? $puck_deploy_bad_result->get_error_message() : 'upgrade() reported success'
);

$puck_deploy_after_bad = (string) file_get_contents( trailingslashit( $puck_deploy_dir ) . 'VERSION.txt' );
$puck_deploy_stamp_bad = (string) file_get_contents( trailingslashit( $puck_deploy_dir ) . '.gitcommit' );

puck_deploy_check(
	'2.0.0' === $puck_deploy_after_bad,
	'the live entity still holds the version that was working',
	"got '$puck_deploy_after_bad'"
);

puck_deploy_check(
	$puck_deploy_stamp_before === $puck_deploy_stamp_bad,
	'a refused package records no deployed revision',
	"stamp changed from '$puck_deploy_stamp_before' to '$puck_deploy_stamp_bad'"
);

/*
 * 5. A refusal nobody can see is a refusal nobody can audit.
 */
$puck_deploy_logs = $wpdb->prefix . 'puck_logs';
$puck_deploy_row  = $wpdb->get_var(
	$wpdb->prepare(
		"SELECT message FROM {$puck_deploy_logs} WHERE message LIKE %s ORDER BY id DESC LIMIT 1",
		'%rejected before installation%'
	)
);

puck_deploy_check(
	is_string( $puck_deploy_row ) && '' !== $puck_deploy_row,
	'the staged refusal is recorded in the audit log',
	'no audit row mentioning a staged refusal'
);

/*
 * 6. Rollback still has to work for failures that happen *after* the move — a
 *    disk error, or an entity that only breaks once installed. Simulated here by
 *    deleting the plugin's entry file at the moment core finishes installing it,
 *    which is exactly the state the post-deploy health check exists to catch.
 */
$puck_deploy_break_entry = static function ( $response ) use ( $puck_deploy_plugin_file ) {
	$target = WP_PLUGIN_DIR . '/' . $puck_deploy_plugin_file;
	if ( file_exists( $target ) ) {
		unlink( $target );
	}
	return $response;
};
add_filter( 'upgrader_post_install', $puck_deploy_break_entry, 10, 1 );

puck_deploy_check(
	puck_deploy_build_package( $puck_deploy_zip_v3, $puck_deploy_slug, '3.0.0' ),
	'built the 3.0.0 package'
);
puck_deploy_offer_update( $puck_deploy_v3_url, $puck_deploy_plugin_file, '3.0.0', '2.0.0' );
wp_clean_plugins_cache( false );

$puck_deploy_post_install_result = $puck_deploy_upgrader->upgrade( $puck_deploy_slug, 'plugin' );

remove_filter( 'upgrader_post_install', $puck_deploy_break_entry, 10 );

puck_deploy_check(
	is_wp_error( $puck_deploy_post_install_result ) && 'puck_deploy_unhealthy' === $puck_deploy_post_install_result->get_error_code(),
	'an entity that only breaks after installation is caught by the post-deploy check',
	is_wp_error( $puck_deploy_post_install_result ) ? 'got code ' . $puck_deploy_post_install_result->get_error_code() : 'upgrade() reported success'
);

puck_deploy_check(
	file_exists( WP_PLUGIN_DIR . '/' . $puck_deploy_plugin_file ),
	'rollback restored the entry file the failed deploy removed'
);

$puck_deploy_after_rollback = (string) file_get_contents( trailingslashit( $puck_deploy_dir ) . 'VERSION.txt' );

puck_deploy_check(
	'2.0.0' === $puck_deploy_after_rollback,
	'the rolled-back entity is the 2.0.0 snapshot, not the failed 3.0.0',
	"got '$puck_deploy_after_rollback'"
);

$puck_deploy_rollback_row = $wpdb->get_var(
	$wpdb->prepare(
		"SELECT message FROM {$puck_deploy_logs} WHERE message LIKE %s ORDER BY id DESC LIMIT 1",
		'%rolled back%'
	)
);

puck_deploy_check(
	is_string( $puck_deploy_rollback_row ) && '' !== $puck_deploy_rollback_row,
	'the rollback is recorded in the audit log',
	'no audit row mentioning a rollback'
);

/*
 * The snapshot restore promotes a staged tree, so the rollback must leave the
 * target matching the snapshot exactly — including the absence of directories
 * the failed deploy added. Asserting this stopped being optional once the run
 * showed the nested wrapper gone: the code guarantees more than the docs
 * claimed, and a weaker assertion would have hidden that.
 */
puck_deploy_check(
	! is_dir( trailingslashit( $puck_deploy_dir ) . $puck_deploy_slug ),
	'rollback left no directory the failed deploy had added (exact snapshot state)'
);

/*
 * Operation locking, against real MySQL. The unit tests only prove the SQL
 * shape; this proves that the second caller actually loses the race in a real
 * options table, and that a released lock is reacquirable.
 */
$puck_deploy_lock = Puck_Operation_Lock::acquire( 'plugin-' . $puck_deploy_slug, 'deploy' );
puck_deploy_check( is_string( $puck_deploy_lock ), 'the operation lock can be acquired' );

$puck_deploy_second = Puck_Operation_Lock::acquire( 'plugin-' . $puck_deploy_slug, 'deploy' );
puck_deploy_check(
	is_wp_error( $puck_deploy_second ) && 'puck_operation_locked' === $puck_deploy_second->get_error_code(),
	'a second concurrent operation is rejected while the lock is held',
	is_wp_error( $puck_deploy_second ) ? 'got ' . $puck_deploy_second->get_error_code() : 'the second acquire succeeded'
);

puck_deploy_check( true === Puck_Operation_Lock::release( 'plugin-' . $puck_deploy_slug, $puck_deploy_lock ), 'the lock can be released by its holder' );

$puck_deploy_reacquired = Puck_Operation_Lock::acquire( 'plugin-' . $puck_deploy_slug, 'deploy' );
puck_deploy_check( is_string( $puck_deploy_reacquired ), 'a released lock can be acquired again' );
Puck_Operation_Lock::release( 'plugin-' . $puck_deploy_slug, $puck_deploy_reacquired );

$puck_deploy_lock_rows = $wpdb->get_var(
	$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", Puck_Operation_Lock::option_name( 'plugin-' . $puck_deploy_slug ) )
);

puck_deploy_check( '0' === (string) $puck_deploy_lock_rows, 'no lock row is left behind after release' );

/*
 * Background queue, end to end. A webhook deploy now only enqueues work; the
 * upgrade happens on the scheduled hook. Assert the whole path — queued,
 * scheduled, run by the hook, and recorded as completed — because a queue that
 * schedules nothing would look identical to a working one from the webhook's
 * 202 response alone.
 */
$puck_deploy_queue = new Puck_Deploy_Queue( new Puck_Repository_Registry(), new Puck_Silent_Upgrader( new Puck_Repository_Registry(), new Puck_Backup_Manager() ) );
$puck_deploy_job   = $puck_deploy_queue->enqueue( 'plugin-' . $puck_deploy_slug, 'queuedsha', 'webhook' );

puck_deploy_check(
	is_array( $puck_deploy_job ) && Puck_Deploy_Queue::STATUS_PENDING === $puck_deploy_job['status'],
	'a webhook delivery is queued rather than deployed in the request'
);

puck_deploy_check(
	false !== wp_next_scheduled( Puck_Deploy_Queue::HOOK_RUN, array( 'plugin-' . $puck_deploy_slug ) ),
	'the queued deployment is scheduled, so it will actually run'
);

// Re-assert the offered package: every earlier deploy consumed and rewrote the
// transient, and the worker reads it again.
puck_deploy_offer_update( $puck_deploy_v2_url, $puck_deploy_plugin_file, '2.0.0', '1.0.0' );

do_action( Puck_Deploy_Queue::HOOK_RUN, 'plugin-' . $puck_deploy_slug );

$puck_deploy_ran = $puck_deploy_queue->get( 'plugin-' . $puck_deploy_slug );

puck_deploy_check(
	is_array( $puck_deploy_ran ) && Puck_Deploy_Queue::STATUS_COMPLETED === $puck_deploy_ran['status'],
	'the scheduled worker performs the upgrade and records completion',
	is_array( $puck_deploy_ran ) ? 'status=' . $puck_deploy_ran['status'] . ' error=' . $puck_deploy_ran['error'] : 'no job record'
);

delete_option( Puck_Deploy_Queue::OPTION_JOBS );
wp_clear_scheduled_hook( Puck_Deploy_Queue::HOOK_RUN );

/*
 * Cleanup, so a kept stack can be re-run without the fixture interfering.
 */
$puck_deploy_registry->delete( 'plugin-' . $puck_deploy_slug );
delete_site_transient( 'update_plugins' );
$GLOBALS['puck_deploy_update_entry'] = null;
$wpdb->query( $wpdb->prepare( "DELETE FROM {$puck_deploy_logs} WHERE repo_id = %s", 'plugin-' . $puck_deploy_slug ) );
@unlink( $puck_deploy_zip_v2 );
@unlink( $puck_deploy_zip_bad );
@unlink( $puck_deploy_zip_v3 );
remove_all_filters( 'http_request_args' );

printf( "DEPLOY_SUMMARY failures=%d\n", (int) puck_deploy_failures() );

exit( 0 === (int) puck_deploy_failures() ? 0 : 1 );
