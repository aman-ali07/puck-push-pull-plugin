<?php
/**
 * Unit tests for the one-shot mu-plugin installer drop-in.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use Puck\Tests\TestCase;

require_once dirname( __DIR__, 2 ) . '/installer/puck-install-from-url.php';

final class BootstrapInstallerTest extends TestCase {

	/** @var string */
	private $tmp_dir;

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'esc_url_raw' )->returnArg();

		$this->tmp_dir = sys_get_temp_dir() . '/puck-bootstrap-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->tmp_dir, 0777, true );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['puck_bootstrap_captured_error'] );
		$this->remove_dir( $this->tmp_dir );
		parent::tearDown();
	}

	#[DataProvider( 'valid_urls' )]
	public function test_validate_url_accepts_hosted_release_zips( string $url ): void {
		$this->assertSame( $url, \puck_bootstrap_validate_url( $url ) );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function valid_urls(): array {
		return array(
			'github release'    => array( 'https://github.com/owner/repo/releases/download/v1.1.1/puck-push-pull-1.1.1.zip' ),
			'codeload'          => array( 'https://codeload.github.com/owner/repo/zip/refs/heads/main.zip' ),
			'gitlab archive'    => array( 'https://gitlab.com/owner/repo/-/archive/v1.1.1/repo-v1.1.1.zip' ),
			'bitbucket download' => array( 'https://bitbucket.org/owner/repo/downloads/puck-push-pull-1.1.1.zip' ),
			'query string'      => array( 'https://github.com/owner/repo/releases/download/v1/puck.zip?checksum=abc' ),
		);
	}

	#[DataProvider( 'invalid_urls' )]
	public function test_validate_url_rejects_unsafe_urls( $url ): void {
		$result = \puck_bootstrap_validate_url( $url );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_bootstrap_invalid_url', $result->get_error_code() );
	}

	/**
	 * @return array<string, array{0: mixed}>
	 */
	public static function invalid_urls(): array {
		return array(
			'plain http'        => array( 'http://github.com/owner/repo/releases/download/v1/puck.zip' ),
			'unsupported host'  => array( 'https://example.com/puck.zip' ),
			'subdomain'         => array( 'https://evil.github.com/owner/repo/puck.zip' ),
			'localhost'         => array( 'https://localhost/puck.zip' ),
			'ip literal'        => array( 'https://127.0.0.1/puck.zip' ),
			'username and pass' => array( 'https://user:pass@github.com/owner/repo/puck.zip' ),
			'token userinfo'    => array( 'https://ghp_token@github.com/owner/repo/puck.zip' ),
			'not a zip'         => array( 'https://github.com/owner/repo/releases/download/v1/puck.tar.gz' ),
			'path traversal'    => array( 'https://github.com/owner/repo/releases/../../evil.zip' ),
			'empty string'      => array( '' ),
			'nul byte'          => array( "https://github.com/owner/repo/puck.zip\0evil" ),
			'not a string'      => array( array() ),
		);
	}

	public function test_valid_puck_archive_passes_validation(): void {
		$path = $this->create_zip( 'valid.zip', $this->canonical_entries() );

		$this->assertTrue( \puck_bootstrap_validate_zip( $path ) );
	}

	public function test_archive_without_main_file_is_rejected(): void {
		$entries = $this->canonical_entries();
		unset( $entries['puck-push-pull/puck-push-pull.php'] );

		$result = \puck_bootstrap_validate_zip( $this->create_zip( 'no-main.zip', $entries ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_bootstrap_not_puck', $result->get_error_code() );
	}

	public function test_archive_with_wrong_plugin_name_is_rejected(): void {
		$entries = $this->canonical_entries();
		$entries['puck-push-pull/puck-push-pull.php'] = $this->plugin_header( 'Some Other Plugin' );

		$result = \puck_bootstrap_validate_zip( $this->create_zip( 'wrong-name.zip', $entries ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_bootstrap_not_puck', $result->get_error_code() );
	}

	public function test_archive_with_wrong_text_domain_is_rejected(): void {
		$entries = $this->canonical_entries();
		$entries['puck-push-pull/puck-push-pull.php'] = $this->plugin_header( 'Puck Push & Pull', 'some-other-domain' );

		$result = \puck_bootstrap_validate_zip( $this->create_zip( 'wrong-domain.zip', $entries ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_bootstrap_not_puck', $result->get_error_code() );
	}

	public function test_archive_without_version_is_rejected(): void {
		$entries = $this->canonical_entries();
		$entries['puck-push-pull/puck-push-pull.php'] = "<?php\n/**\n * Plugin Name: Puck Push & Pull\n * Text Domain: puck-push-pull\n */\n";

		$result = \puck_bootstrap_validate_zip( $this->create_zip( 'no-version.zip', $entries ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_bootstrap_not_puck', $result->get_error_code() );
	}

	public function test_archive_without_canonical_includes_file_is_rejected(): void {
		$entries = $this->canonical_entries();
		unset( $entries['puck-push-pull/includes/class-puck-plugin.php'] );

		$result = \puck_bootstrap_validate_zip( $this->create_zip( 'no-plugin-class.zip', $entries ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_bootstrap_not_puck', $result->get_error_code() );
	}

	public function test_archive_without_canonical_provider_interface_is_rejected(): void {
		$entries = $this->canonical_entries();
		unset( $entries['puck-push-pull/providers/interface-puck-provider.php'] );

		$result = \puck_bootstrap_validate_zip( $this->create_zip( 'no-provider.zip', $entries ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_bootstrap_not_puck', $result->get_error_code() );
	}

	public function test_archive_with_extra_root_folder_is_rejected(): void {
		$entries                     = $this->canonical_entries();
		$entries['other/readme.txt'] = 'not part of Puck';

		$result = \puck_bootstrap_validate_zip( $this->create_zip( 'two-roots.zip', $entries ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_bootstrap_not_puck', $result->get_error_code() );
	}

	public function test_archive_with_traversal_entry_is_rejected(): void {
		$entries = $this->canonical_entries();
		$entries['puck-push-pull/../../evil.php'] = '<?php';

		$result = \puck_bootstrap_validate_zip( $this->create_zip( 'traversal.zip', $entries ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_bootstrap_zip_unsafe_entry', $result->get_error_code() );
	}

	public function test_archive_with_symlink_entry_is_rejected(): void {
		$path = $this->create_zip(
			'symlink.zip',
			$this->canonical_entries(),
			array( 'puck-push-pull/link' => '../outside' )
		);

		$result = \puck_bootstrap_validate_zip( $path );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_bootstrap_zip_symlink', $result->get_error_code() );
	}

	public function test_unreadable_archive_is_rejected(): void {
		$path = $this->tmp_dir . '/broken.zip';
		file_put_contents( $path, 'not a zip' );

		$result = \puck_bootstrap_validate_zip( $path );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_bootstrap_zip_invalid', $result->get_error_code() );
	}

	public function test_capture_error_returns_result_and_stores_wp_error(): void {
		$GLOBALS['puck_bootstrap_captured_error'] = null;
		$error                                    = new \WP_Error( 'upgrader_failed', 'The upgrader failed.' );

		$this->assertSame( $error, \puck_bootstrap_capture_error( $error ) );
		$this->assertSame( $error, $GLOBALS['puck_bootstrap_captured_error'] );
	}

	public function test_capture_error_leaves_non_error_result_untouched(): void {
		$GLOBALS['puck_bootstrap_captured_error'] = null;

		$this->assertTrue( \puck_bootstrap_capture_error( true ) );
		$this->assertNull( $GLOBALS['puck_bootstrap_captured_error'] );
	}

	/**
	 * @return array<string, string>
	 */
	private function canonical_entries(): array {
		return array(
			'puck-push-pull/puck-push-pull.php'                   => $this->plugin_header( 'Puck Push & Pull' ),
			'puck-push-pull/includes/class-puck-plugin.php'       => "<?php\n",
			'puck-push-pull/providers/interface-puck-provider.php' => "<?php\n",
		);
	}

	private function plugin_header( string $name, string $domain = 'puck-push-pull' ): string {
		return "<?php\n/**\n * Plugin Name: {$name}\n * Text Domain: {$domain}\n * Version: 1.1.1\n */\n";
	}

	/**
	 * @param array<string, string> $entries   Entry name => contents.
	 * @param array<string, string> $symlinks  Entry name => link target.
	 * @return string Absolute path to the archive.
	 */
	private function create_zip( string $filename, array $entries, array $symlinks = array() ): string {
		$path = $this->tmp_dir . '/' . $filename;
		$zip  = new \ZipArchive();
		$this->assertTrue( true === $zip->open( $path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) );

		foreach ( $entries as $name => $contents ) {
			$this->assertTrue( $zip->addFromString( $name, $contents ) );
		}

		foreach ( $symlinks as $name => $target ) {
			$this->assertTrue( $zip->addFromString( $name, $target ) );
			$this->assertTrue(
				$zip->setExternalAttributesName( $name, \ZipArchive::OPSYS_UNIX, ( 0120000 | 0777 ) << 16 )
			);
		}

		$this->assertTrue( $zip->close() );

		return $path;
	}

	private function remove_dir( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}

		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \RecursiveDirectoryIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $items as $item ) {
			if ( $item->isDir() ) {
				rmdir( $item->getPathname() );
			} else {
				unlink( $item->getPathname() );
			}
		}

		rmdir( $dir );
	}
}
