<?php
/**
 * Runtime smoke check for the declared minimum PHP version (7.4).
 *
 * The plugin header advertises `Requires PHP: 7.4`, but the unit suite cannot
 * execute there: PHPUnit 10 requires PHP 8.1+, and the provider contract tests
 * use PHPUnit 10 `#[DataProvider]` attributes that PHPUnit 9 does not read.
 * Static analysis (PHPStan `phpVersion: 70400`) and PHPCS
 * (`testVersion 7.4-`) cover syntax and API availability, but neither proves
 * the code *runs* on 7.4.
 *
 * This script closes that gap without a test framework. It boots the plugin the
 * same way the unit suite does, then exercises the paths that need no
 * WordPress, MySQL, filesystem or upgrader at runtime.
 *
 * What it does NOT prove: anything that calls WordPress, the database, the
 * filesystem or the upgrader. Those stay under the PHP 8.x suite and
 * `tests/e2e/`. Its job is to turn an unverified compatibility claim into an
 * executed one for the parts that can be checked cheaply.
 *
 * Run: php tests/compat/php74-smoke.php
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

require_once dirname( __DIR__ ) . '/bootstrap.php';

$puck_php_failures = 0;

/**
 * Records and prints one check.
 *
 * @param bool   $passed  Whether the check held.
 * @param string $message Human-readable description.
 * @param string $detail  Extra context, printed only on failure.
 * @return void
 */
function puck_php_check( $passed, $message, $detail = '' ) {
	global $puck_php_failures;

	if ( $passed ) {
		printf( "  ok   %s\n", $message );
		return;
	}

	++$puck_php_failures;
	printf( "  FAIL %s\n", $message );

	if ( '' !== $detail ) {
		printf( "       %s\n", $detail );
	}
}

printf( "PHP %s (%s)\n\n", PHP_VERSION, PHP_SAPI );

/*
 * 1. The bootstrap must load: every include and provider file parses and
 *    declares the class it is supposed to declare.
 */
foreach ( array( 'Puck_Plugin', 'Puck_Admin', 'Puck_Secret_Vault', 'Puck_Archive_Sanitizer', 'Puck_Manifest_Scanner' ) as $puck_php_class ) {
	puck_php_check( class_exists( $puck_php_class ), "$puck_php_class loads" );
}

/*
 * 2. All eight drivers must instantiate and identify themselves. This is the
 *    widest surface that can be touched without a configured repository, and
 *    it is what a 7.4 parse or inheritance break would break first.
 */
$puck_php_drivers = array(
	'Puck_Provider_GitHub'      => 'github',
	'Puck_Provider_GitLab'      => 'gitlab',
	'Puck_Provider_Bitbucket'   => 'bitbucket',
	'Puck_Provider_Gitea'       => 'gitea',
	'Puck_Provider_Codeberg'    => 'codeberg',
	'Puck_Provider_Azure'       => 'azure',
	'Puck_Provider_AWS'         => 'aws',
	'Puck_Provider_Generic_CLI' => 'generic-cli',
);

foreach ( $puck_php_drivers as $puck_php_driver => $puck_php_id ) {
	if ( ! class_exists( $puck_php_driver ) ) {
		puck_php_check( false, "$puck_php_driver loads", 'class not declared' );
		continue;
	}

	$puck_php_instance = new $puck_php_driver();

	puck_php_check(
		$puck_php_id === $puck_php_instance->get_id(),
		"$puck_php_driver::get_id() is '$puck_php_id'",
		'got ' . $puck_php_instance->get_id()
	);
}

/*
 * 3. Archive path validation is pure string work and is the guard against
 *    writing outside the target directory, so it must behave identically here.
 */
puck_php_check(
	false === Puck_Archive_Sanitizer::is_entry_path_safe( '../../evil.php' ),
	'archive sanitizer rejects a traversal entry'
);
puck_php_check(
	true === Puck_Archive_Sanitizer::is_entry_path_safe( 'puck/index.php' ),
	'archive sanitizer accepts an in-package entry'
);

/*
 * 4. Secret vault round-trip. OpenSSL is the one extension the plugin cannot
 *    degrade without, so a missing or broken build must be visible here rather
 *    than at the operator's first credential save.
 */
if ( ! function_exists( 'openssl_encrypt' ) ) {
	puck_php_check( false, 'OpenSSL extension available', 'openssl_encrypt() is missing' );
} else {
	$puck_php_plaintext = 'puck-php-compat-smoke-secret';
	$puck_php_sealed    = Puck_Secret_Vault::encrypt( $puck_php_plaintext );

	puck_php_check(
		is_string( $puck_php_sealed ) && '' !== $puck_php_sealed && $puck_php_plaintext !== $puck_php_sealed,
		'vault encrypt() produces ciphertext'
	);
	puck_php_check(
		$puck_php_plaintext === Puck_Secret_Vault::decrypt( $puck_php_sealed ),
		'vault decrypt() round-trips the plaintext'
	);
	puck_php_check(
		false === strpos( (string) Puck_Secret_Vault::mask( $puck_php_plaintext ), $puck_php_plaintext ),
		'vault mask() does not disclose the secret'
	);
}

echo "\n";
printf( "%s on PHP %s\n", 0 === $puck_php_failures ? 'PASS' : 'FAIL', PHP_VERSION );

exit( 0 === $puck_php_failures ? 0 : 1 );
