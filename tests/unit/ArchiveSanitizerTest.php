<?php
/**
 * Unit tests for Puck_Archive_Sanitizer and its upgrader hook.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use Puck\Tests\TestCase;

final class ArchiveSanitizerTest extends TestCase {

	/** @var string */
	private $tmp_dir;

	protected function setUp(): void {
		parent::setUp();

		$this->tmp_dir = sys_get_temp_dir() . '/puck-archive-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->tmp_dir, 0777, true );
	}

	protected function tearDown(): void {
		$this->remove_dir( $this->tmp_dir );
		parent::tearDown();
	}

	public function test_valid_archive_passes_validation(): void {
		$path = $this->create_zip( 'valid.zip', array( 'demo-theme/style.css' => 'body {}' ) );

		$this->assertTrue( \Puck_Archive_Sanitizer::validate( $path ) );
	}

	public function test_missing_archive_returns_error(): void {
		$result = \Puck_Archive_Sanitizer::validate( $this->tmp_dir . '/missing.zip' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_zip_missing', $result->get_error_code() );
	}

	public function test_archive_with_traversal_entry_is_rejected(): void {
		$path = $this->create_zip( 'traversal.zip', array( '../../evil.php' => '<?php' ) );

		$result = \Puck_Archive_Sanitizer::validate( $path );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_zip_unsafe_entry', $result->get_error_code() );
		$this->assertSame( '../../evil.php', $result->get_error_data()['entry'] );
	}

	#[DataProvider( 'unsafe_paths' )]
	public function test_is_entry_path_safe_rejects_unsafe_names( string $name ): void {
		$this->assertFalse( \Puck_Archive_Sanitizer::is_entry_path_safe( $name ) );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function unsafe_paths(): array {
		return array(
			'parent traversal'   => array( '../wp-config.php' ),
			'nested traversal'   => array( 'theme/../../wp-config.php' ),
			'backslash traversal' => array( 'theme\\..\\wp-config.php' ),
			'absolute posix'     => array( '/etc/passwd' ),
			'windows drive'      => array( 'C:/Windows/system32/file.php' ),
			'null byte'          => array( "theme/file.php\0.jpg" ),
		);
	}

	#[DataProvider( 'safe_paths' )]
	public function test_is_entry_path_safe_accepts_normal_names( string $name ): void {
		$this->assertTrue( \Puck_Archive_Sanitizer::is_entry_path_safe( $name ) );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function safe_paths(): array {
		return array(
			'file'        => array( 'style.css' ),
			'nested file' => array( 'demo-theme/includes/class-demo.php' ),
			'dot file'    => array( 'demo-theme/.gitignore' ),
			'dot segment' => array( 'demo-theme/./style.css' ),
			'empty'       => array( '' ),
		);
	}

	public function test_upgrader_filter_ignores_paths_outside_a_puck_upgrade(): void {
		$upgrader = new \Puck_Silent_Upgrader( new \Puck_Repository_Registry(), new \Puck_Backup_Manager() );
		$path     = $this->create_zip( 'plain.zip', array( '../../evil.php' => '<?php' ) );

		$this->assertSame( $path, $upgrader->validate_downloaded_package( $path ) );
	}

	public function test_upgrader_filter_rejects_unsafe_package_during_upgrade(): void {
		$upgrader = new \Puck_Silent_Upgrader( new \Puck_Repository_Registry(), new \Puck_Backup_Manager() );

		$flag = new \ReflectionProperty( \Puck_Silent_Upgrader::class, 'validate_downloads' );
		$flag->setAccessible( true );
		$flag->setValue( $upgrader, true );

		$path   = $this->create_zip( 'unsafe.zip', array( '../../../evil.php' => '<?php' ) );
		$result = $upgrader->validate_downloaded_package( $path );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_zip_unsafe_entry', $result->get_error_code() );
	}

	/**
	 * WordPress applies upgrader_pre_download only before the HTTP fetch. A
	 * Puck upgrade must fetch and validate the archive itself, or an unsafe
	 * package is extracted without ever reaching the sanitizer.
	 */
	public function test_upgrader_filter_validates_an_http_download_before_extraction(): void {
		$upgrader = new \Puck_Silent_Upgrader( new \Puck_Repository_Registry(), new \Puck_Backup_Manager() );

		$flag = new \ReflectionProperty( \Puck_Silent_Upgrader::class, 'validate_downloads' );
		$flag->setAccessible( true );
		$flag->setValue( $upgrader, true );

		$path = $this->create_zip( 'downloaded.zip', array( '../../evil.php' => '<?php' ) );
		Functions\when( 'download_url' )->justReturn( $path );

		$result = $upgrader->validate_downloaded_package( false, 'https://example.test/package.zip' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_zip_unsafe_entry', $result->get_error_code() );
		$this->assertFileDoesNotExist( $path, 'A rejected package must not stay on disk for core to extract.' );
	}

	/**
	 * A local package path is also an installable archive; it must go through
	 * the same checks as a downloaded one.
	 */
	public function test_upgrader_filter_validates_a_local_package_path(): void {
		$upgrader = new \Puck_Silent_Upgrader( new \Puck_Repository_Registry(), new \Puck_Backup_Manager() );

		$flag = new \ReflectionProperty( \Puck_Silent_Upgrader::class, 'validate_downloads' );
		$flag->setAccessible( true );
		$flag->setValue( $upgrader, true );

		$path = $this->create_zip( 'local-package.zip', array( '../../evil.php' => '<?php' ) );

		$result = $upgrader->validate_downloaded_package( false, $path );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'puck_zip_unsafe_entry', $result->get_error_code() );
	}

	/**
	 * A clean HTTP download is handed back as a local path so WordPress skips
	 * its own fetch and installs the archive that was actually validated.
	 */
	public function test_upgrader_filter_returns_a_validated_http_download(): void {
		$upgrader = new \Puck_Silent_Upgrader( new \Puck_Repository_Registry(), new \Puck_Backup_Manager() );

		$flag = new \ReflectionProperty( \Puck_Silent_Upgrader::class, 'validate_downloads' );
		$flag->setAccessible( true );
		$flag->setValue( $upgrader, true );

		$path = $this->create_zip( 'good-download.zip', array( 'demo-theme/style.css' => 'body {}' ) );
		Functions\when( 'download_url' )->justReturn( $path );

		$this->assertSame( $path, $upgrader->validate_downloaded_package( false, 'https://example.test/package.zip' ) );
	}

	/**
	 * Creates a ZIP archive with the given entry names.
	 *
	 * @param string                $filename Archive filename.
	 * @param array<string, string> $entries  Entry name => contents.
	 * @return string Absolute path.
	 */
	private function create_zip( string $filename, array $entries ): string {
		$path = $this->tmp_dir . '/' . $filename;
		$zip  = new \ZipArchive();
		$this->assertTrue( true === $zip->open( $path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) );

		foreach ( $entries as $name => $contents ) {
			$this->assertTrue( $zip->addFromString( $name, $contents ) );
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
