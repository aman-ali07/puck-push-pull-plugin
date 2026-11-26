<?php
/**
 * Fatal-error rollback guard tests.
 *
 * The guard is the last line of defence for a deploy that kills the request: it
 * restores the pre-deployment snapshot after a fatal error. It had no test at
 * all, and it recorded `success` whenever it *attempted* a restore — including
 * when the restore itself failed, so the audit log claimed a recovery on the
 * one path where an operator has nothing else to go on.
 *
 * The shutdown entry point is exercised separately from the decision, because a
 * test cannot install a real fatal error without ending the process.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Unit;

use Brain\Monkey\Functions;
use Puck\Tests\Support\WpdbStub;
use Puck\Tests\TestCase;

final class ShutdownRollbackGuardTest extends TestCase {

	/** @var WpdbStub */
	private $wpdb;

	/** @var string */
	private $base;

	/**
	 * Stubs the WordPress helpers the guard and the audit logger call.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->wpdb      = new WpdbStub();
		$GLOBALS['wpdb'] = $this->wpdb;

		$this->base = sys_get_temp_dir() . '/puck-guard-' . uniqid();
		mkdir( $this->base, 0777, true );

		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_textarea_field' )->returnArg();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'current_time' )->justReturn( '2026-11-06 12:00:00' );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		// A successful fatal rollback re-baselines the restored tree through the
		// container's registry; with no repositories the lookup is a no-op.
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'wp_normalize_path' )->alias(
			static function ( $value ) {
				return str_replace( '\\', '/', (string) $value );
			}
		);
	}

	protected function tearDown(): void {
		$this->arm( null );
		$this->delete_tree( $this->base );
		parent::tearDown();
	}

	/**
	 * Arms the guard with an upgrade record, as create_snapshot() would.
	 *
	 * @param array{slug: string, type: string, source_dir: string, backup_path: string}|null $record Upgrade record, or null to clear.
	 * @return void
	 */
	private function arm( ?array $record ): void {
		$property = new \ReflectionProperty( \Puck_Backup_Manager::class, 'active_upgrade' );
		$property->setAccessible( true );
		$property->setValue( null, $record );
	}

	private function delete_tree( string $path ): void {
		if ( ! is_dir( $path ) ) {
			return;
		}

		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $path, \RecursiveDirectoryIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $items as $item ) {
			$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
		}

		rmdir( $path );
	}

	/**
	 * A fatal error outside the deployed entity must not roll anything back.
	 */
	public function test_a_fatal_error_outside_the_entity_is_ignored(): void {
		$dir = $this->base . '/demo-theme';
		mkdir( $dir, 0777, true );

		$this->arm(
			array(
				'slug'        => 'demo-theme',
				'type'        => 'theme',
				'source_dir'  => $dir,
				'backup_path' => $this->base . '/snapshot.zip',
			)
		);

		\Puck_Backup_Manager::handle_fatal(
			array(
				'type'    => E_ERROR,
				'message' => 'Uncaught TypeError',
				'file'    => $this->base . '/some-other-theme/functions.php',
				'line'    => 42,
			)
		);

		$this->assertCount( 0, $this->wpdb->inserts, 'An unrelated crash must not touch the entity.' );
	}

	/**
	 * A slug that merely prefixes another entity's directory must not match.
	 * `strpos( $file, 'my-plugin' )` is true for `my-plugin-extra/functions.php`,
	 * so the old check could roll back an entity that was never running.
	 */
	public function test_a_slug_prefix_of_another_entity_does_not_match(): void {
		$dir = $this->base . '/my-plugin';
		mkdir( $dir, 0777, true );

		$this->arm(
			array(
				'slug'        => 'my-plugin',
				'type'        => 'plugin',
				'source_dir'  => $dir,
				'backup_path' => $this->base . '/snapshot.zip',
			)
		);

		\Puck_Backup_Manager::handle_fatal(
			array(
				'type'    => E_ERROR,
				'message' => 'Uncaught Error',
				'file'    => $this->base . '/my-plugin-extra/functions.php',
				'line'    => 3,
			)
		);

		$this->assertCount( 0, $this->wpdb->inserts );
	}

	/**
	 * Non-fatal notices are not a reason to replace a live entity.
	 */
	public function test_a_non_fatal_error_is_ignored(): void {
		$dir = $this->base . '/demo-theme';
		mkdir( $dir, 0777, true );

		$this->arm(
			array(
				'slug'        => 'demo-theme',
				'type'        => 'theme',
				'source_dir'  => $dir,
				'backup_path' => $this->base . '/snapshot.zip',
			)
		);

		\Puck_Backup_Manager::handle_fatal(
			array(
				'type'    => E_WARNING,
				'message' => 'A warning, not a fatal',
				'file'    => $dir . '/functions.php',
				'line'    => 9,
			)
		);

		$this->assertCount( 0, $this->wpdb->inserts );
	}

	/**
	 * The defect this test exists for: when the restore cannot run — here the
	 * snapshot archive is simply missing — the audit row must say the site was
	 * NOT recovered. It used to say `success` unconditionally.
	 */
	public function test_a_failed_restore_is_audited_as_failed_not_success(): void {
		$dir = $this->base . '/demo-theme';
		mkdir( $dir, 0777, true );
		file_put_contents( $dir . '/functions.php', '<?php // broken' );

		// The snapshot path is never created, so restore_snapshot() returns a
		// WP_Error and the live tree is left as the fatal error left it.
		$this->arm(
			array(
				'slug'        => 'demo-theme',
				'type'        => 'theme',
				'source_dir'  => $dir,
				'backup_path' => $this->base . '/missing-snapshot.zip',
			)
		);

		\Puck_Backup_Manager::handle_fatal(
			array(
				'type'    => E_ERROR,
				'message' => 'Uncaught Error',
				'file'    => $dir . '/functions.php',
				'line'    => 7,
			)
		);

		$this->assertCount( 1, $this->wpdb->inserts );
		$this->assertSame( 'failed', $this->wpdb->inserts[0]['data']['status'] );
		$this->assertStringContainsString( 'rollback failed', strtolower( (string) $this->wpdb->inserts[0]['data']['message'] ) );
		$this->assertStringContainsString(
			'missing-snapshot.zip',
			(string) $this->wpdb->inserts[0]['data']['message'],
			'The row must name the snapshot an operator has to restore by hand.'
		);
	}

	/**
	 * A restore that works must still be recorded as a success, so the fix above
	 * cannot be satisfied by always reporting failure.
	 */
	public function test_a_successful_restore_is_audited_as_success(): void {
		$dir = $this->base . '/demo-theme';
		mkdir( $dir, 0777, true );
		file_put_contents( $dir . '/style.css', 'BROKEN BY FAILED DEPLOY' );

		Functions\when( 'wp_mkdir_p' )->alias(
			static function ( $path ) {
				return is_dir( $path ) || mkdir( $path, 0777, true );
			}
		);

		$snapshot = $this->base . '/snapshot.zip';
		$zip      = new \ZipArchive();
		$this->assertTrue( $zip->open( $snapshot, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) );
		$zip->addFromString( 'style.css', 'ORIGINAL' );
		$zip->close();

		$this->arm(
			array(
				'slug'        => 'demo-theme',
				'type'        => 'theme',
				'source_dir'  => $dir,
				'backup_path' => $snapshot,
			)
		);

		\Puck_Backup_Manager::handle_fatal(
			array(
				'type'    => E_ERROR,
				'message' => 'Uncaught Error',
				'file'    => $dir . '/functions.php',
				'line'    => 7,
			)
		);

		$this->assertSame( 'ORIGINAL', file_get_contents( $dir . '/style.css' ), 'The snapshot must actually be restored.' );

		$this->assertCount( 1, $this->wpdb->inserts );
		$this->assertSame( 'success', $this->wpdb->inserts[0]['data']['status'] );
	}
}
