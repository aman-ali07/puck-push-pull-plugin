<?php
/**
 * One-shot installer: install Puck Push & Pull from a direct release ZIP URL.
 *
 * Puck Push & Pull is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 2 of the License, or
 * (at your option) any later version.
 *
 * Puck Push & Pull is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with Puck Push & Pull. If not, see <https://www.gnu.org/licenses/>.
 *
 * This is a standalone mu-plugin drop-in, NOT part of Puck_Plugin. Copy the
 * file from `installer/puck-install-from-url.php` to
 * `wp-content/mu-plugins/puck-install-from-url.php`: it adds one admin page,
 * installs and activates Puck from a pasted release ZIP URL, and then removes
 * itself. It never boots the plugin it is about to install.
 *
 * @package Puck_Push_Pull
 */

defined( 'ABSPATH' ) || exit;

/**
 * Hosts allowed to serve the release ZIP.
 *
 * Exact, case-insensitive host match; no subdomains beyond this list. A fixed
 * allowlist keeps a pasted URL from pointing at an internal or attacker host.
 *
 * @return string[]
 */
function puck_bootstrap_allowed_hosts() {
	return array(
		'github.com',
		'www.github.com',
		'codeload.github.com',
		'objects.githubusercontent.com',
		'githubusercontent.com',
		'gitlab.com',
		'www.gitlab.com',
		'bitbucket.org',
		'www.bitbucket.org',
	);
}

/**
 * Validates a pasted release ZIP URL.
 *
 * @param mixed $url Raw operator input.
 * @return string|WP_Error Sanitized URL or a plain-language error.
 */
function puck_bootstrap_validate_url( $url ) {
	if ( ! is_string( $url ) ) {
		return new WP_Error( 'puck_bootstrap_invalid_url', 'Please enter a release ZIP URL.' );
	}

	$url = trim( $url );

	if ( '' === $url || false !== strpos( $url, "\0" ) ) {
		return new WP_Error( 'puck_bootstrap_invalid_url', 'Please enter a release ZIP URL.' );
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Fallback for runtimes without wp_parse_url(); WordPress itself always has it.
	$parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $url ) : parse_url( $url );

	if ( ! is_array( $parts ) ) {
		return new WP_Error( 'puck_bootstrap_invalid_url', 'That URL could not be read. Check it and try again.' );
	}

	// Userinfo can carry credentials or tokens; a release download needs none.
	if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
		return new WP_Error( 'puck_bootstrap_invalid_url', 'Use a plain release URL without a username or token in it.' );
	}

	$scheme = isset( $parts['scheme'] ) ? strtolower( (string) $parts['scheme'] ) : '';

	if ( 'https' !== $scheme ) {
		return new WP_Error( 'puck_bootstrap_invalid_url', 'Only secure https:// release URLs are accepted.' );
	}

	$host = isset( $parts['host'] ) ? strtolower( (string) $parts['host'] ) : '';

	if ( '' === $host || ! in_array( $host, puck_bootstrap_allowed_hosts(), true ) ) {
		return new WP_Error( 'puck_bootstrap_invalid_url', 'The URL must point to GitHub, GitLab, or Bitbucket.' );
	}

	if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
		return new WP_Error( 'puck_bootstrap_invalid_url', 'IP address URLs are not accepted.' );
	}

	$path = isset( $parts['path'] ) ? (string) $parts['path'] : '';

	if ( '' === $path || ! preg_match( '/\.zip$/i', $path ) ) {
		return new WP_Error( 'puck_bootstrap_invalid_url', 'The URL must end in a .zip file.' );
	}

	$segments = explode( '/', str_replace( '\\', '/', $path ) );
	foreach ( $segments as $segment ) {
		if ( '..' === $segment ) {
			return new WP_Error( 'puck_bootstrap_invalid_url', 'The URL contains an invalid path.' );
		}
	}

	return esc_url_raw( $url );
}

/**
 * Checks one archive entry name for traversal, absolute paths, and NUL bytes.
 *
 * This deliberately mirrors Puck_Archive_Sanitizer: the bootstrap runs before
 * Puck is installed, so its class is not available to reuse here. Keep this
 * copy minimal and in step with the original.
 *
 * @param string $name Entry name from the archive.
 * @return bool
 */
function puck_bootstrap_entry_is_safe( $name ) {
	$name = (string) $name;

	if ( '' === $name ) {
		return true;
	}

	if ( false !== strpos( $name, "\0" ) ) {
		return false;
	}

	$normalized = str_replace( '\\', '/', $name );

	if ( '/' === $normalized[0] ) {
		return false;
	}

	if ( preg_match( '/^[A-Za-z]:\//', $normalized ) ) {
		return false;
	}

	foreach ( explode( '/', $normalized ) as $part ) {
		if ( '..' === $part ) {
			return false;
		}
	}

	return true;
}

/**
 * Detects a Unix symlink entry via its external attributes.
 *
 * @param ZipArchive $zip   Open archive.
 * @param int        $index Entry index.
 * @return bool
 */
function puck_bootstrap_entry_is_symlink( ZipArchive $zip, $index ) {
	$opsys = 0;
	$attr  = 0;

	if ( ! $zip->getExternalAttributesIndex( $index, $opsys, $attr ) ) {
		return false;
	}

	return 0120000 === ( ( $attr >> 16 ) & 0170000 );
}

/**
 * Validates a downloaded ZIP before WordPress is allowed to extract it.
 *
 * This duplicates the checks in Puck_Archive_Sanitizer on purpose: at this
 * point Puck is not loaded, so the standalone bootstrap cannot reuse that
 * class. Keep the copy minimal and in step with the original.
 *
 * @param mixed $path Absolute path to the downloaded archive.
 * @return true|WP_Error
 */
function puck_bootstrap_validate_zip( $path ) {
	if ( ! class_exists( 'ZipArchive' ) ) {
		return new WP_Error( 'puck_bootstrap_zip_unavailable', 'This server cannot read ZIP files. Please enable ZipArchive.' );
	}

	if ( ! is_string( $path ) || ! is_file( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_file -- Validating a temp file before any WordPress filesystem API is loaded.
		return new WP_Error( 'puck_bootstrap_zip_missing', 'The downloaded package could not be found.' );
	}

	$zip = new ZipArchive();

	if ( true !== $zip->open( $path ) ) {
		return new WP_Error( 'puck_bootstrap_zip_invalid', 'The downloaded file is not a readable ZIP archive.' );
	}

	// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive exposes $numFiles; the name is fixed by PHP.
	if ( $zip->numFiles > 10000 ) {
		$zip->close();
		return new WP_Error( 'puck_bootstrap_zip_too_many_entries', 'The package has too many files.' );
	}

	$total    = 0;
	$roots    = array();
	$expected = array(
		'puck-push-pull/puck-push-pull.php',
		'puck-push-pull/includes/class-puck-plugin.php',
		'puck-push-pull/providers/interface-puck-provider.php',
	);
	$found    = array();

	// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive exposes $numFiles; the name is fixed by PHP.
	for ( $i = 0; $i < $zip->numFiles; $i++ ) {
		$stat = $zip->statIndex( $i );

		if ( ! is_array( $stat ) || ! isset( $stat['name'] ) ) {
			continue;
		}

		$name = (string) $stat['name'];

		if ( '' === $name ) {
			continue;
		}

		if ( ! puck_bootstrap_entry_is_safe( $name ) ) {
			$zip->close();
			return new WP_Error(
				'puck_bootstrap_zip_unsafe_entry',
				'The package contains an unsafe file path.',
				array( 'entry' => $name )
			);
		}

		if ( puck_bootstrap_entry_is_symlink( $zip, $i ) ) {
			$zip->close();
			return new WP_Error(
				'puck_bootstrap_zip_symlink',
				'The package contains a symlink.',
				array( 'entry' => $name )
			);
		}

		$total += isset( $stat['size'] ) ? (int) $stat['size'] : 0;

		if ( $total > 104857600 ) {
			$zip->close();
			return new WP_Error( 'puck_bootstrap_zip_too_large', 'The package is too large.' );
		}

		$parts = explode( '/', $name );

		if ( '' !== $parts[0] ) {
			$roots[ $parts[0] ] = true;
		}

		if ( in_array( $name, $expected, true ) ) {
			$found[ $name ] = true;
		}
	}

	if ( array( 'puck-push-pull' ) !== array_keys( $roots ) ) {
		$zip->close();
		return new WP_Error( 'puck_bootstrap_not_puck', 'The ZIP must contain a single puck-push-pull folder.' );
	}

	foreach ( $expected as $file ) {
		if ( ! isset( $found[ $file ] ) ) {
			$zip->close();
			return new WP_Error( 'puck_bootstrap_not_puck', 'The ZIP does not look like Puck Push & Pull.' );
		}
	}

	$header = $zip->getFromName( 'puck-push-pull/puck-push-pull.php' );
	$header = is_string( $header ) ? substr( $header, 0, 8192 ) : '';

	$zip->close();

	$identity = array(
		'/Plugin Name:\s*Puck Push & Pull/i',
		'/Text Domain:\s*puck-push-pull/i',
		'/Version:\s*[0-9]+\.[0-9]+/i',
	);

	foreach ( $identity as $pattern ) {
		if ( ! preg_match( $pattern, $header ) ) {
			return new WP_Error( 'puck_bootstrap_not_puck', 'The ZIP does not look like Puck Push & Pull.' );
		}
	}

	return true;
}

/**
 * Captures a WP_Error that Plugin_Upgrader::install() may reduce to NULL.
 *
 * WordPress drops the error object when the upgrader skin swallows it, so the
 * filter keeps a copy for a useful failure message. The result is returned
 * untouched.
 *
 * @param mixed $result Upgrader result.
 * @return mixed
 */
function puck_bootstrap_capture_error( $result ) {
	if ( is_wp_error( $result ) ) {
		$GLOBALS['puck_bootstrap_captured_error'] = $result;
	}

	return $result;
}

/**
 * Removes the temporary package and any partial plugin directory.
 *
 * @param string $local_zip Temporary package path.
 * @return void
 */
function puck_bootstrap_cleanup_failed_install( $local_zip ) {
	if ( is_string( $local_zip ) && is_file( $local_zip ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_file -- Cleaning up a temp file before any WordPress filesystem API is loaded.
		unlink( $local_zip ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Deleting our own temporary download before any WP_Filesystem API is used.
	}

	$target = WP_PLUGIN_DIR . '/puck-push-pull';

	if ( is_dir( $target ) && isset( $GLOBALS['wp_filesystem'] ) && $GLOBALS['wp_filesystem'] ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_dir -- Check precedes WP_Filesystem::delete().
		$GLOBALS['wp_filesystem']->delete( $target, true );
	}
}

/**
 * Formats the captured upgrader error for an admin-facing message.
 *
 * @return string Detail to append, including a leading space when nonempty.
 */
function puck_bootstrap_captured_error_detail() {
	$captured = isset( $GLOBALS['puck_bootstrap_captured_error'] ) ? $GLOBALS['puck_bootstrap_captured_error'] : null;

	if ( ! is_wp_error( $captured ) ) {
		return '';
	}

	$detail = ' ' . $captured->get_error_message();
	$data   = $captured->get_error_data();

	if ( is_string( $data ) && '' !== $data ) {
		$detail .= ' ' . wp_strip_all_tags( $data );
	}

	return $detail;
}

/**
 * Downloads, validates, installs, activates, and then self-removes.
 *
 * @param mixed $url Raw operator input.
 * @return array|WP_Error Success details or an error to show in the notice.
 */
function puck_bootstrap_install( $url ) {
	$can_install = current_user_can( 'install_plugins' );

	if ( ! $can_install ) {
		/*
		 * WordPress always registers install_plugins, so this fallback is only
		 * for reduced runtimes that model manage_options alone. It must not
		 * apply in WordPress: a multisite site admin has manage_options but
		 * deliberately lacks install_plugins.
		 */
		if ( function_exists( 'wp_roles' ) || ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'puck_bootstrap_forbidden', 'You do not have permission to install plugins.' );
		}
	}

	$validated_url = puck_bootstrap_validate_url( $url );

	if ( is_wp_error( $validated_url ) ) {
		return $validated_url;
	}

	$target = WP_PLUGIN_DIR . '/puck-push-pull';

	if ( file_exists( $target ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_exists -- Pre-install guard; WP_Filesystem is not loaded yet.
		return new WP_Error( 'puck_bootstrap_already_installed', 'Puck Push & Pull is already installed.' );
	}

	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

	if ( ! function_exists( 'WP_Filesystem' ) || ! WP_Filesystem() ) {
		return new WP_Error( 'puck_bootstrap_filesystem', 'WordPress could not access the filesystem.' );
	}

	$local_zip = download_url( $validated_url, 120 );

	if ( is_wp_error( $local_zip ) ) {
		error_log( 'Puck bootstrap: download failed.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Short reason only; never the pasted URL or its token.
		return new WP_Error(
			'puck_bootstrap_download_failed',
			'The release ZIP could not be downloaded: ' . $local_zip->get_error_message()
		);
	}

	if ( ! is_string( $local_zip ) || ! is_file( $local_zip ) || filesize( $local_zip ) > 20971520 ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_file,WordPress.WP.AlternativeFunctions.file_system_operations_filesize -- Operating on the temp file returned by download_url().
		if ( is_string( $local_zip ) && is_file( $local_zip ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_file -- Cleaning up the oversized temp file.
			unlink( $local_zip ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Deleting our own temporary download before any WP_Filesystem API is used.
		}

		error_log( 'Puck bootstrap: downloaded file was unusable.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Short reason only; never the pasted URL or its token.
		return new WP_Error( 'puck_bootstrap_download_failed', 'The downloaded file is not a usable ZIP archive.' );
	}

	$validated = puck_bootstrap_validate_zip( $local_zip );

	if ( is_wp_error( $validated ) ) {
		unlink( $local_zip ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Deleting our own temporary download before any WP_Filesystem API is used.
		return $validated;
	}

	$GLOBALS['puck_bootstrap_captured_error'] = null;
	add_filter( 'upgrader_install_package_result', 'puck_bootstrap_capture_error' );

	try {
		$upgrader = new Plugin_Upgrader( new Automatic_Upgrader_Skin() );
		$result   = $upgrader->install( $local_zip, array( 'clear_destination' => false ) );
	} finally {
		remove_filter( 'upgrader_install_package_result', 'puck_bootstrap_capture_error' );
	}

	if ( true !== $result ) {
		puck_bootstrap_cleanup_failed_install( $local_zip );
		error_log( 'Puck bootstrap: upgrader failed.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Short reason only; never the pasted URL or its token.
		return new WP_Error(
			'puck_bootstrap_install_failed',
			'Puck could not be installed.' . puck_bootstrap_captured_error_detail()
		);
	}

	$activated = activate_plugin( 'puck-push-pull/puck-push-pull.php' );

	if ( is_wp_error( $activated ) ) {
		deactivate_plugins( 'puck-push-pull/puck-push-pull.php', true );
		puck_bootstrap_cleanup_failed_install( $local_zip );
		error_log( 'Puck bootstrap: activation failed.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Short reason only; never the pasted URL or its token.
		return new WP_Error(
			'puck_bootstrap_activation_failed',
			'Puck was installed but could not be activated: ' . $activated->get_error_message()
		);
	}

	if ( ! function_exists( 'puck_push_pull' ) || ! defined( 'PUCK_VERSION' ) ) {
		deactivate_plugins( 'puck-push-pull/puck-push-pull.php', true );
		puck_bootstrap_cleanup_failed_install( $local_zip );
		error_log( 'Puck bootstrap: activation could not be confirmed.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Short reason only; never the pasted URL or its token.
		return new WP_Error( 'puck_bootstrap_activation_failed', 'Puck activated but its runtime could not be confirmed.' );
	}

	// Mark completion first: the page must disappear even if self-removal fails.
	update_option( 'puck_bootstrap_complete', 1 );

	$removed = unlink( __FILE__ ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- This one-shot drop-in must delete itself after a successful install.
	$notice  = $removed
		? ''
		: 'Puck is installed and active. Please delete wp-content/mu-plugins/puck-install-from-url.php manually.';

	return array(
		'success' => true,
		'version' => PUCK_VERSION,
		'notice'  => $notice,
	);
}

/**
 * Registers the single admin page, only where it is needed.
 *
 * @return void
 */
function puck_bootstrap_register_page() {
	if ( get_option( 'puck_bootstrap_complete' ) ) {
		return;
	}

	if ( is_multisite() && ! is_main_site() ) {
		return;
	}

	add_plugins_page(
		'Install Puck from URL',
		'Install Puck from URL',
		'install_plugins',
		'puck-install-from-url',
		'puck_bootstrap_render_page'
	);
}
add_action( 'admin_menu', 'puck_bootstrap_register_page' );

/**
 * Handles the install form submission.
 *
 * @return void
 */
function puck_bootstrap_handle_install() {
	if ( ! current_user_can( 'install_plugins' ) ) {
		wp_die( 'You do not have permission to install plugins.' );
	}

	check_admin_referer( 'puck_bootstrap_install' );

	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_admin_referer() above verifies the nonce.
	$url = isset( $_POST['zip_url'] ) ? sanitize_text_field( wp_unslash( $_POST['zip_url'] ) ) : '';

	$result = puck_bootstrap_install( $url );
	$stored = array(
		'error'  => '',
		'notice' => '',
	);

	if ( is_wp_error( $result ) ) {
		$stored['error'] = $result->get_error_message();
	} else {
		$stored['notice'] = 'Puck Push & Pull is installed and active.';

		if ( ! empty( $result['notice'] ) ) {
			$stored['notice'] .= ' ' . $result['notice'];
		}
	}

	set_transient( 'puck_bootstrap_result', $stored, 5 * MINUTE_IN_SECONDS );
	wp_safe_redirect( admin_url( 'plugins.php?page=puck-install-from-url' ) );
	exit;
}
add_action( 'admin_post_puck_bootstrap_install', 'puck_bootstrap_handle_install' );

/**
 * Shows the single stored notice, then discards it.
 *
 * @return void
 */
function puck_bootstrap_admin_notice() {
	$result = get_transient( 'puck_bootstrap_result' );

	if ( ! is_array( $result ) ) {
		return;
	}

	delete_transient( 'puck_bootstrap_result' );

	$error  = isset( $result['error'] ) ? (string) $result['error'] : '';
	$notice = isset( $result['notice'] ) ? (string) $result['notice'] : '';

	if ( '' !== $error ) {
		echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $error ) . '</p></div>';
	}

	if ( '' !== $notice ) {
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $notice ) . '</p></div>';
	}
}
add_action( 'admin_notices', 'puck_bootstrap_admin_notice' );

/**
 * Renders the one-shot install form.
 *
 * @return void
 */
function puck_bootstrap_render_page() {
	?>
	<div class="wrap">
		<h1><?php echo esc_html( 'Install Puck from URL' ); ?></h1>
		<p>Paste the direct URL of a Puck Push &amp; Pull release ZIP. This page installs the plugin and then removes itself.</p>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="puck_bootstrap_install" />
			<?php wp_nonce_field( 'puck_bootstrap_install' ); ?>

			<p>
				<label for="puck_bootstrap_zip_url"><strong>Release ZIP URL</strong></label><br />
				<input type="url" id="puck_bootstrap_zip_url" name="zip_url" class="regular-text" required />
			</p>
			<p class="description">
				For example:
				<code>https://github.com/aman-ali07/Puck-Push-Pull/releases/download/v1.1.1/puck-push-pull-1.1.1.zip</code>
			</p>

			<?php submit_button( 'Install Puck now' ); ?>
		</form>

		<h2>What happens</h2>
		<ol>
			<li>The URL is checked: HTTPS only, on GitHub, GitLab, or Bitbucket, ending in .zip.</li>
			<li>The ZIP is downloaded and checked for a single, safe puck-push-pull folder.</li>
			<li>WordPress installs the plugin, Puck is activated, and this helper file removes itself.</li>
		</ol>
	</div>
	<?php
}
