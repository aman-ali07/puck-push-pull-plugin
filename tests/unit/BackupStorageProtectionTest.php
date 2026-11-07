<?php
/**
 * Backup storage protection tests.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Unit;

use Brain\Monkey\Functions;
use Puck\Tests\TestCase;

/**
 * Pins the two independent defences around backup archives: an unguessable
 * directory name (works on every web server) and server guard files (work
 * only where the server honours them). Losing either silently reopens
 * ISSUE-06.
 */
final class BackupStorageProtectionTest extends TestCase {

	/**
	 * Temporary uploads base directory.
	 *
	 * @var string
	 */
	private $base;

	/**
	 * In-memory option store.
	 *
	 * @var array<string, mixed>
	 */
	private $options = array();

	/**
	 * Builds a real temporary uploads directory and stubs the WP helpers.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->base = sys_get_temp_dir() . '/puck-bk-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->base, 0777, true );

		$this->options = array();

		Functions\when( 'wp_upload_dir' )->justReturn(
			array(
				'basedir' => $this->base,
				'baseurl' => 'https://example.test/uploads',
			)
		);

		Functions\when( 'untrailingslashit' )->alias(
			static function ( $value ) {
				return rtrim( (string) $value, '/\\' );
			}
		);

		Functions\when( 'wp_mkdir_p' )->alias(
			static function ( $dir ) {
				return is_dir( $dir ) || mkdir( $dir, 0777, true );
			}
		);

		Functions\when( 'get_option' )->alias(
			function ( $key, $default = false ) {
				return array_key_exists( $key, $this->options ) ? $this->options[ $key ] : $default;
			}
		);

		Functions\when( 'update_option' )->alias(
			function ( $key, $value ) {
				$this->options[ $key ] = $value;

				return true;
			}
		);
	}

	/**
	 * Removes the temporary tree.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		$this->remove_tree( $this->base );
		parent::tearDown();
	}

	/**
	 * Recursive delete helper for the test tree.
	 *
	 * @param string $path Path to remove.
	 * @return void
	 */
	private function remove_tree( $path ) {
		if ( ! is_dir( $path ) ) {
			if ( file_exists( $path ) ) {
				unlink( $path );
			}

			return;
		}

		foreach ( scandir( $path ) as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}

			$this->remove_tree( $path . '/' . $entry );
		}

		rmdir( $path );
	}

	/**
	 * The directory name must carry a random token: `.htaccess` is inert on
	 * nginx and IIS, so an unguessable path is the part that always holds.
	 */
	public function test_backup_directory_name_is_unguessable_and_stable(): void {
		$manager = new \Puck_Backup_Manager();

		$first  = $manager->get_backup_dir();
		$second = $manager->get_backup_dir();

		$this->assertMatchesRegularExpression( '/puck-backups-[a-f0-9]{12}$/', $first );
		$this->assertSame( $first, $second, 'The path must be stable, or retention and restore would never find older archives.' );
		$this->assertNotSame( 'puck-backups', basename( $first ) );
	}

	/**
	 * Apache 2.4 rejects a bare `Deny from all`, which is what the previous
	 * guard shipped. Both spellings must be present and behind IfModule so an
	 * unknown module does not turn the guard into a 500.
	 */
	public function test_htaccess_covers_apache_2_2_and_2_4(): void {
		$manager = new \Puck_Backup_Manager();
		$dir     = $manager->get_backup_dir();

		$htaccess = (string) file_get_contents( $dir . '/.htaccess' );

		$this->assertStringContainsString( 'Require all denied', $htaccess );
		$this->assertStringContainsString( 'Deny from all', $htaccess );
		$this->assertStringContainsString( 'mod_authz_core.c', $htaccess );
		$this->assertStringContainsString( '<IfModule', $htaccess );
	}

	/**
	 * IIS ignores `.htaccess` entirely and needs `web.config`.
	 */
	public function test_web_config_denies_all_users(): void {
		$manager = new \Puck_Backup_Manager();
		$dir     = $manager->get_backup_dir();

		$this->assertFileExists( $dir . '/web.config' );
		$this->assertStringContainsString( '<deny users="*" />', (string) file_get_contents( $dir . '/web.config' ) );
	}

	/**
	 * Directory listing fallback, as WordPress does for `uploads/`.
	 */
	public function test_index_php_is_present(): void {
		$manager = new \Puck_Backup_Manager();
		$dir     = $manager->get_backup_dir();

		$this->assertFileExists( $dir . '/index.php' );
	}

	/**
	 * An operator who tightens the rules must not have them silently replaced
	 * on the next deployment.
	 */
	public function test_existing_guard_files_are_not_overwritten(): void {
		$manager = new \Puck_Backup_Manager();
		$dir     = $manager->get_backup_dir();

		file_put_contents( $dir . '/.htaccess', "# custom\nRequire all denied\n" );

		$manager->get_backup_dir();

		$this->assertSame( "# custom\nRequire all denied\n", (string) file_get_contents( $dir . '/.htaccess' ) );
	}

	/**
	 * A corrupted token must be replaced, not used verbatim — otherwise a
	 * damaged option could quietly restore a predictable path.
	 */
	public function test_corrupted_token_is_regenerated(): void {
		$this->options[ \Puck_Backup_Manager::DIR_TOKEN_OPTION ] = '../../etc';

		$manager = new \Puck_Backup_Manager();
		$dir     = $manager->get_backup_dir();

		$this->assertMatchesRegularExpression( '/puck-backups-[a-f0-9]{12}$/', $dir );
		$this->assertStringNotContainsString( '..', $dir );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{12}$/', (string) $this->options[ \Puck_Backup_Manager::DIR_TOKEN_OPTION ] );
	}
}
