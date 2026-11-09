<?php
/**
 * Schema contract tests.
 *
 * `install_schema()` had no coverage at all: every other test reaches a stubbed
 * `$wpdb`, so a typo in a CREATE TABLE statement would only surface on a real
 * activation — the one moment a broken schema takes the whole plugin down.
 * These cases pin the parts of the statements that `dbDelta()` is known to be
 * silently sensitive to, plus the columns the rest of the code selects.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Unit;

use Brain\Monkey\Functions;
use Puck\Tests\Support\WpdbStub;
use Puck\Tests\TestCase;

/**
 * Pins the activation schema.
 */
final class SchemaTest extends TestCase {

	/**
	 * Database double.
	 *
	 * @var WpdbStub
	 */
	private $wpdb;

	/**
	 * Statements handed to dbDelta().
	 *
	 * @var string[]
	 */
	private $statements = array();

	/**
	 * Captures dbDelta() calls and forces the upgrade path.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->wpdb      = new WpdbStub();
		$GLOBALS['wpdb'] = $this->wpdb;

		$this->statements = array();

		Functions\when( 'dbDelta' )->alias(
			function ( $sql ) {
				$this->statements[] = $sql;

				return array();
			}
		);

		Functions\when( 'get_option' )->justReturn( '0.0.0' );
		Functions\when( 'update_option' )->justReturn( true );
	}

	/**
	 * Returns the statement for one table.
	 *
	 * @param string $suffix Table name without prefix.
	 * @return string
	 */
	private function statement_for( string $suffix ): string {
		foreach ( $this->statements as $sql ) {
			if ( false !== strpos( $sql, 'CREATE TABLE wp_' . $suffix . ' (' ) ) {
				return $sql;
			}
		}

		$this->fail( 'No CREATE TABLE statement for ' . $suffix );
	}

	/**
	 * A stale `puck_db_version` must create every table, under the wpdb prefix.
	 */
	public function test_upgrade_creates_all_three_tables(): void {
		\Puck_Activator::maybe_upgrade();

		$this->assertCount( 3, $this->statements );

		foreach ( array( 'puck_logs', 'puck_manifests', 'puck_webhook_events' ) as $suffix ) {
			$sql = $this->statement_for( $suffix );

			$this->assertStringStartsWith( 'CREATE TABLE wp_' . $suffix, $sql );
		}
	}

	/**
	 * The current version must not re-run the schema on every request.
	 */
	public function test_current_version_skips_the_schema(): void {
		Functions\when( 'get_option' )->justReturn( \PUCK_DB_VERSION );

		\Puck_Activator::maybe_upgrade();

		$this->assertSame( array(), $this->statements, 'maybe_upgrade() must early-return when the stored version is current.' );
	}

	/**
	 * dbDelta() compares the definition textually and requires exactly two
	 * spaces after PRIMARY KEY. With one space it silently skips the index,
	 * leaving an auto-increment column with no key — which MySQL rejects.
	 */
	public function test_primary_keys_use_dbdelta_spacing(): void {
		\Puck_Activator::maybe_upgrade();

		$this->assertStringContainsString( 'PRIMARY KEY  (id)', $this->statement_for( 'puck_logs' ) );
		$this->assertStringContainsString( 'PRIMARY KEY  (repo_id)', $this->statement_for( 'puck_manifests' ) );
		$this->assertStringContainsString( 'PRIMARY KEY  (id)', $this->statement_for( 'puck_webhook_events' ) );

		foreach ( $this->statements as $sql ) {
			$this->assertStringNotContainsString( 'PRIMARY KEY (', $sql, 'A single space after PRIMARY KEY breaks dbDelta silently.' );
		}
	}

	/**
	 * Every statement must carry the charset/collation suffix; without it the
	 * table defaults to the server collation and can differ per installation.
	 */
	public function test_statements_carry_charset_collate(): void {
		\Puck_Activator::maybe_upgrade();

		$expected = $this->wpdb->get_charset_collate();

		foreach ( $this->statements as $sql ) {
			$this->assertStringEndsWith( $expected . ';', $sql );
		}
	}

	/**
	 * The audit table is written by a fixed column list; a missing column would
	 * make every log insert fail, and inserts are how failures get reported.
	 */
	public function test_logs_table_has_the_columns_the_logger_writes(): void {
		\Puck_Activator::maybe_upgrade();

		$sql = $this->statement_for( 'puck_logs' );

		foreach ( array( 'repo_id', 'action', 'status', 'message', 'commit_sha', 'correlation_id', 'created_at' ) as $column ) {
			$this->assertStringContainsString( $column . ' ', $sql, 'puck_logs is missing the ' . $column . ' column.' );
		}

		$this->assertStringContainsString( 'AUTO_INCREMENT', $sql );
		$this->assertStringContainsString( 'KEY created_at (created_at)', $sql );
	}

	/**
	 * The idempotency guarantee is the unique key: if it is missing or named
	 * differently, duplicate webhook deliveries start deploying twice.
	 */
	public function test_webhook_events_enforce_the_unique_payload_key(): void {
		\Puck_Activator::maybe_upgrade();

		$sql = $this->statement_for( 'puck_webhook_events' );

		$this->assertStringContainsString( 'UNIQUE KEY repo_payload (repo_id,payload_hash)', $sql );
		$this->assertMatchesRegularExpression( '/payload_hash char\(64\) NOT NULL/', $sql );
		$this->assertMatchesRegularExpression( '/repo_id varchar\(64\) NOT NULL/', $sql );
	}

	/**
	 * The registry upserts by primary key, so `repo_id` must be the key and the
	 * manifest payload must be able to hold a large tree.
	 */
	public function test_manifests_table_is_keyed_by_repo_id(): void {
		\Puck_Activator::maybe_upgrade();

		$sql = $this->statement_for( 'puck_manifests' );

		$this->assertStringContainsString( 'PRIMARY KEY  (repo_id)', $sql );
		$this->assertStringContainsString( 'file_tree longtext NOT NULL', $sql );
		$this->assertStringContainsString( 'manifest_hash varchar(64) NOT NULL', $sql );
	}

	/**
	 * Activation must never invent a tracked repository.
	 *
	 * A fresh install used to map the active theme to a hardcoded third-party
	 * GitHub repository with auto-deploy enabled, which let the update manager
	 * offer a stranger's commits as an update for the live theme.
	 */
	public function test_activation_does_not_seed_a_repository(): void {
		$updated = array();

		Functions\when( 'get_option' )->justReturn( false );
		Functions\when( 'add_option' )->justReturn( true );
		Functions\when( 'update_option' )->alias(
			static function ( $key, $value ) use ( &$updated ) {
				$updated[ $key ] = $value;
				return true;
			}
		);

		\Puck_Activator::activate();

		$this->assertArrayNotHasKey( 'puck_repositories', $updated, 'Activation must not create a repository the operator did not configure.' );
	}
}
