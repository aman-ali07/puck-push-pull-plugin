<?php
/**
 * Install-from-Git end-to-end checks.
 *
 * The unit suite drives the installer with doubles. This harness drives it
 * inside a real WordPress install with the real `Theme_Upgrader` and
 * `Plugin_Upgrader`, serving fixture packages over HTTP from the site's own
 * uploads directory. It covers both entity types symmetrically: a theme and a
 * plugin are installed from a "repository", registered, stamped and baselined.
 *
 * A fake GitHub driver is injected into the live container so no credential or
 * external network is needed. Everything else is real: download_url(), the
 * archive sanitiser, WP_Filesystem, the native upgrader and the database.
 *
 * Prints one `ok`/`FAIL` line per check and an INSTALL_SUMMARY line.
 *
 * @package Puck_Push_Pull
 */

// Only meaningful once WordPress is loaded.
defined( 'ABSPATH' ) || exit( 1 );

add_filter(
	'http_request_args',
	static function ( $args ) {
		$args['reject_unsafe_urls'] = false;

		return $args;
	}
);

/**
 * Deterministic fake driver. Only the read methods the installer calls do work.
 */
class Puck_E2E_Install_Provider implements Puck_Git_Provider_Interface {

	/**
	 * Commit SHA reported for the tracked branch.
	 *
	 * @var string
	 */
	const SHA = 'e2e1nstall0123456789abcdef0123456789abcdef';

	/**
	 * Archive URL used by the current check.
	 *
	 * @var string
	 */
	public $package_url = '';

	/**
	 * Whether a token was observed on the download request.
	 *
	 * @var bool
	 */
	public $saw_auth = false;

	/**
	 * Ref the installer requested the archive for.
	 *
	 * @var string
	 */
	public $archive_ref = '';

	/**
	 * {@inheritdoc}
	 */
	public function get_id() {
		return 'github';
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_name() {
		return 'GitHub (E2E fixture)';
	}

	/**
	 * {@inheritdoc}
	 */
	public function test_connection( array $config ) {
		return array(
			'success'   => true,
			'message'   => 'E2E connection ok',
			'repo_info' => array( 'default_branch' => 'main' ),
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_branch_commit( array $config, string $branch = 'main' ) {
		return array(
			'sha'       => self::SHA,
			'message'   => 'E2E commit',
			'author'    => 'Puck E2E',
			'timestamp' => time(),
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_latest_release( array $config ) {
		return new WP_Error( 'puck_e2e_unused', 'Not used by the installer.' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_file_content( array $config, string $file_path, string $branch = 'main' ) {
		return '';
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_archive_package( array $config, string $ref = 'main' ) {
		$this->archive_ref = $ref;

		return array(
			'url'     => $this->package_url,
			'headers' => array(),
		);
	}

	/**
	 * Records that the scoped download filter ran for this driver.
	 *
	 * @param array  $args   HTTP arguments.
	 * @param string $url    Requested URL.
	 * @param array  $config Provider config.
	 * @return array
	 */
	public function filter_http_args( array $args, string $url, array $config ) {
		if ( ! empty( $config['token'] ) ) {
			$this->saw_auth = true;
			$args['headers']['Authorization'] = 'Bearer ' . $config['token'];
		}

		return $args;
	}

	/**
	 * {@inheritdoc}
	 */
	public function verify_webhook_signature( WP_REST_Request $request, string $secret ) {
		return false;
	}

	/**
	 * {@inheritdoc}
	 */
	public function parse_webhook_payload( array $payload ) {
		return array();
	}

	/**
	 * {@inheritdoc}
	 */
	public function push_commit( array $config, array $files, string $message, string $branch = 'main' ) {
		return array( 'new_commit_sha' => self::SHA );
	}
}

/**
 * Records and prints one check.
 *
 * @param bool   $passed  Whether the check held.
 * @param string $message Human-readable description.
 * @param string $detail  Extra context, printed only on failure.
 * @return void
 */
function puck_install_check( $passed, $message, $detail = '' ) {
	if ( $passed ) {
		printf( "ok   %s\n", $message );
		return;
	}

	$GLOBALS['puck_install_failures'] = puck_install_failures() + 1;
	printf( "FAIL %s\n", $message );

	if ( '' !== $detail ) {
		printf( "     %s\n", $detail );
	}
}

/**
 * Failure counter shared through $GLOBALS (wp eval-file evals inside a method).
 *
 * @return int
 */
function puck_install_failures() {
	return isset( $GLOBALS['puck_install_failures'] ) ? (int) $GLOBALS['puck_install_failures'] : 0;
}

$GLOBALS['puck_install_failures'] = 0;

/**
 * Builds a provider-style archive whose root folder does NOT match the slug,
 * which is the case the folder normaliser has to fix.
 *
 * @param string $path    Archive path.
 * @param string $root    Root directory inside the archive.
 * @param string $type    'theme' or 'plugin'.
 * @param string $slug    Target entity slug.
 * @param bool   $valid   Whether the package is structurally valid.
 * @return bool
 */
function puck_install_build_package( $path, $root, $type, $slug, $valid = true ) {
	$zip = new ZipArchive();

	if ( true !== $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
		return false;
	}

	if ( 'theme' === $type ) {
		$zip->addFromString(
			$root . '/style.css',
			"/*\nTheme Name: Puck E2E Install Theme\nVersion: 1.0.0\n */\n"
		);
		// WordPress itself refuses a standalone theme without a template file.
		if ( $valid ) {
			$zip->addFromString( $root . '/index.php', "<?php // Puck E2E template.\n" );
		}
		$zip->addFromString( $root . '/README.md', "Installed by Puck E2E.\n" );
	} else {
		$zip->addFromString(
			$root . '/' . $slug . '.php',
			"<?php\n/**\n * Plugin Name: Puck E2E Install Plugin\n * Version: 1.0.0\n */\n"
		);
		$zip->addFromString( $root . '/README.md', "Installed by Puck E2E.\n" );
	}

	return $zip->close();
}

/**
 * Deletes an installed entity directory with WP_Filesystem.
 *
 * @param string $dir Directory to remove.
 * @return void
 */
function puck_install_remove_dir( $dir ) {
	global $wp_filesystem;

	if ( is_dir( $dir ) && $wp_filesystem ) {
		$wp_filesystem->delete( $dir, true );
	}
}

puck_install_check( class_exists( 'ZipArchive' ), 'ZipArchive available for install packages' );

$plugin = puck_push_pull();
$driver = new Puck_E2E_Install_Provider();

// Inject the fixture driver into the live container's provider registry.
$providers_property = new ReflectionProperty( 'Puck_Plugin', 'providers' );
$providers_property->setAccessible( true );
$providers = $providers_property->getValue( $plugin );
$providers['github'] = $driver;
$providers_property->setValue( $plugin, $providers );

$uploads    = wp_upload_dir();
$base_url   = 'http://wordpress' . wp_make_link_relative( $uploads['baseurl'] );
$installer  = $plugin->installer;
$slug_theme = 'puck-e2e-install-theme';
$slug_plugin = 'puck-e2e-install-plugin';
$theme_dir  = trailingslashit( get_theme_root() ) . $slug_theme;
$plugin_dir = trailingslashit( WP_PLUGIN_DIR ) . $slug_plugin;
$zip_theme  = trailingslashit( $uploads['basedir'] ) . 'puck-e2e-install-theme.zip';
$zip_plugin = trailingslashit( $uploads['basedir'] ) . 'puck-e2e-install-plugin.zip';

foreach ( array( $theme_dir, $plugin_dir ) as $existing_dir ) {
	puck_install_remove_dir( $existing_dir );
}

foreach ( array( $slug_theme, $slug_plugin ) as $existing_slug ) {
	$existing = $plugin->registry->get_by_slug( $existing_slug, 0 === strpos( $existing_slug, 'puck-e2e-install-theme' ) ? 'theme' : 'plugin' );
	if ( is_array( $existing ) ) {
		$plugin->registry->delete( $existing['id'] );
	}
}

$built_theme = puck_install_build_package( $zip_theme, 'repo-main-91fc8ac', 'theme', $slug_theme );
$built_plugin = puck_install_build_package( $zip_plugin, 'repo-main-91fc8ac', 'plugin', $slug_plugin );

puck_install_check( $built_theme && $built_plugin, 'built theme and plugin fixture packages with a provider-style root folder' );

$cases = array(
	'theme'  => array(
		'slug' => $slug_theme,
		'url'  => $base_url . '/puck-e2e-install-theme.zip',
		'dir'  => $theme_dir,
	),
	'plugin' => array(
		'slug' => $slug_plugin,
		'url'  => $base_url . '/puck-e2e-install-plugin.zip',
		'dir'  => $plugin_dir,
	),
);

foreach ( $cases as $type => $case ) {
	$driver->package_url = $case['url'];
	$token               = 'e2e-token-' . $type;

	$result = $installer->install(
		array(
			'type'      => $type,
			'provider'  => 'github',
			'owner'     => 'puck-e2e',
			'repo_name' => $type . '-repo',
			'branch'    => 'main',
			'token'     => $token,
			'slug'      => $case['slug'],
			'name'      => 'Puck E2E ' . ucfirst( $type ),
		)
	);

	puck_install_check(
		! is_wp_error( $result ) && ! empty( $result['success'] ),
		$type . ' installed through the native upgrader',
		is_wp_error( $result ) ? $result->get_error_code() . ': ' . $result->get_error_message() : var_export( $result, true )
	);

	puck_install_check( is_dir( $case['dir'] ), $type . ' directory exists at the requested slug' );

	if ( ! is_dir( $case['dir'] ) ) {
		continue;
	}

	$config_path = trailingslashit( $case['dir'] ) . Puck_Entity_Config::FILE_NAME;
	$config_raw  = is_readable( $config_path ) ? (string) file_get_contents( $config_path ) : '';
	$config      = json_decode( $config_raw, true );

	puck_install_check(
		is_array( $config ) && isset( $config['schema_version'], $config['provider'], $config['slug'] ) && false === strpos( $config_raw, $token ),
		$type . ' config file written without the token'
	);

	$repo = $plugin->registry->get_by_slug( $case['slug'], $type );
	puck_install_check( is_array( $repo ), $type . ' repository registered in the registry' );

	if ( is_array( $repo ) ) {
		$stamp_path = trailingslashit( $case['dir'] ) . '.gitcommit';
		$stamp      = is_readable( $stamp_path ) ? trim( (string) file_get_contents( $stamp_path ) ) : '';
		puck_install_check(
			Puck_E2E_Install_Provider::SHA === $stamp,
			$type . ' .gitcommit stamped with the pinned revision'
		);

		global $wpdb;
		$stored_tree = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT file_tree FROM {$wpdb->prefix}puck_manifests WHERE repo_id = %s",
				$repo['id']
			)
		);
		$tree        = is_string( $stored_tree ) ? json_decode( $stored_tree, true ) : array();
		puck_install_check(
			is_array( $tree ) && count( $tree ) > 0 && isset( $tree[ Puck_Entity_Config::FILE_NAME ] ),
			$type . ' manifest baseline includes the config file'
		);
	}

	if ( 'theme' === $type ) {
		puck_install_check(
			is_readable( trailingslashit( $case['dir'] ) . 'style.css' ),
			'theme style.css survived the provider-style folder rename'
		);
	} else {
		puck_install_check(
			is_readable( trailingslashit( $case['dir'] ) . $case['slug'] . '.php' ),
			'plugin main file survived the provider-style folder rename'
		);
	}
}

/*
 * A theme package WordPress rejects before the post-install stage makes the
 * upgrader return NULL rather than its WP_Error. The installer must surface the
 * real reason and leave no half-installed directory behind.
 */
$slug_theme_bad = 'puck-e2e-install-theme-bad';
$dir_theme_bad  = trailingslashit( get_theme_root() ) . $slug_theme_bad;
$zip_theme_bad  = trailingslashit( $uploads['basedir'] ) . 'puck-e2e-install-theme-bad.zip';
puck_install_remove_dir( $dir_theme_bad );

$driver->package_url = $base_url . '/puck-e2e-install-theme-bad.zip';
puck_install_check(
	puck_install_build_package( $zip_theme_bad, 'repo-main-91fc8ac', 'theme', $slug_theme_bad, false ),
	'built a theme package without the required index.php template'
);

$bad_result = $installer->install(
	array(
		'type'      => 'theme',
		'provider'  => 'github',
		'owner'     => 'puck-e2e',
		'repo_name' => 'bad-theme-repo',
		'branch'    => 'main',
		'slug'      => $slug_theme_bad,
	)
);

puck_install_check(
	is_wp_error( $bad_result ) && false !== strpos( $bad_result->get_error_message(), 'Template is missing' ),
	'a rejected package reports WordPress\'s real reason instead of a generic error',
	is_wp_error( $bad_result ) ? $bad_result->get_error_message() : var_export( $bad_result, true )
);
puck_install_check( ! is_dir( $dir_theme_bad ), 'a failed theme install leaves no half-installed directory' );

puck_install_check( $driver->saw_auth, 'private-repo download carried the scoped Authorization header' );
puck_install_check(
	Puck_E2E_Install_Provider::SHA === $driver->archive_ref,
	'archive was pinned to the read commit rather than the moving branch'
);

// Cleanup: leave the WordPress install exactly as it was before this harness.
foreach ( $cases as $type => $case ) {
	$repo = $plugin->registry->get_by_slug( $case['slug'], $type );
	if ( is_array( $repo ) ) {
		$plugin->registry->delete( $repo['id'] );
	}
	puck_install_remove_dir( $case['dir'] );
}
$bad_repo = $plugin->registry->get_by_slug( $slug_theme_bad, 'theme' );
if ( is_array( $bad_repo ) ) {
	$plugin->registry->delete( $bad_repo['id'] );
}
puck_install_remove_dir( $dir_theme_bad );
@unlink( $zip_theme );
@unlink( $zip_plugin );
@unlink( $zip_theme_bad );

printf( "INSTALL_SUMMARY failures=%d\n", puck_install_failures() );
exit( puck_install_failures() > 0 ? 1 : 0 );
