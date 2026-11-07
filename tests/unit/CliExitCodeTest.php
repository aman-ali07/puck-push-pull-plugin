<?php
/**
 * WP-CLI exit code tests.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Unit;

use Puck\Tests\TestCase;

/**
 * Pins the contract that makes `wp puck` usable as a pipeline gate: exit 2
 * means "you asked wrong", exit 3 means "the tree diverges", exit 1 means
 * "something broke". Previously every failure exited 1, so a CI job could not
 * tell a typo'd slug from an unreachable provider.
 */
final class CliExitCodeTest extends TestCase {

	/**
	 * Command under test.
	 *
	 * @var \Puck_CLI
	 */
	private $cli;

	/**
	 * Container state saved so mutations do not leak between tests.
	 *
	 * @var array<string, mixed>
	 */
	private $original = array();

	/**
	 * Loads the CLI class (the plugin only loads it when WP_CLI is defined) and
	 * snapshots the singleton it resolves through.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		require_once PUCK_PLUGIN_DIR . 'includes/class-puck-cli.php';

		\WP_CLI::reset();

		$plugin = \puck_push_pull();

		$this->original = array(
			'registry'        => $plugin->registry,
			'push_manager'    => $plugin->push_manager,
			'silent_upgrader' => $plugin->silent_upgrader,
			'backup_manager'  => $plugin->backup_manager,
			'providers'       => $this->read_providers( $plugin ),
		);

		$this->cli = new \Puck_CLI();
	}

	/**
	 * Restores the singleton.
	 *
	 * The CLI resolves its collaborators through the global `puck_push_pull()`,
	 * which the bootstrap defines before Patchwork loads — so it cannot be
	 * stubbed and the real container has to be injected into instead.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		$plugin = \puck_push_pull();

		foreach ( array( 'registry', 'push_manager', 'silent_upgrader', 'backup_manager' ) as $key ) {
			$plugin->$key = $this->original[ $key ];
		}

		$this->write_providers( $plugin, $this->original['providers'] );

		parent::tearDown();
	}

	/**
	 * Reads the protected provider map.
	 *
	 * @param object $plugin Container.
	 * @return array
	 */
	private function read_providers( $plugin ) {
		$property = new \ReflectionProperty( $plugin, 'providers' );
		$property->setAccessible( true );

		return (array) $property->getValue( $plugin );
	}

	/**
	 * Writes the protected provider map.
	 *
	 * @param object $plugin    Container.
	 * @param array  $providers Provider map.
	 * @return void
	 */
	private function write_providers( $plugin, array $providers ) {
		$property = new \ReflectionProperty( $plugin, 'providers' );
		$property->setAccessible( true );
		$property->setValue( $plugin, $providers );
	}

	/**
	 * Injects collaborators into the real container.
	 *
	 * @param array $parts Properties to assign; `provider` is registered under
	 *                     the `github` id.
	 * @return object
	 */
	private function plugin( array $parts ) {
		$plugin = \puck_push_pull();

		foreach ( $parts as $key => $value ) {
			if ( 'provider' === $key ) {
				$this->write_providers( $plugin, array( 'github' => $value ) );
				continue;
			}

			$plugin->$key = $value;
		}

		return $plugin;
	}

	/**
	 * Registry double returning a fixed repository.
	 *
	 * @param array|null $repo Repository record, or null for "not found".
	 * @return object
	 */
	private function registry( $repo ) {
		return new class( $repo ) {
			/**
			 * @var array|null
			 */
			private $repo;

			/**
			 * @param array|null $repo Repository record.
			 */
			public function __construct( $repo ) {
				$this->repo = $repo;
			}

			/**
			 * @return array
			 */
			public function get_all() {
				return null === $this->repo ? array() : array( $this->repo['id'] => $this->repo );
			}

			/**
			 * @param string      $slug Slug.
			 * @param string|null $type Entity type.
			 * @return array|null
			 */
			public function get_by_slug( $slug, $type = null ) {
				return $this->repo;
			}

			/**
			 * @param array $repo Repository.
			 * @return string
			 */
			public function get_decrypted_token( $repo ) {
				return 'token';
			}

			/**
			 * @param mixed ...$args Ignored.
			 * @return bool
			 */
			public function update_status( ...$args ) {
				return true;
			}

			/**
			 * @param array $repo Repository.
			 * @return string
			 */
			public function get_entity_path( $repo ) {
				return '';
			}
		};
	}

	/**
	 * Push manager double.
	 *
	 * @param mixed $diff Value returned by get_diff().
	 * @param mixed $push Value returned by execute_push().
	 * @return object
	 */
	private function push_manager( $diff, $push = null ) {
		return new class( $diff, $push ) {
			/**
			 * @var mixed
			 */
			private $diff;

			/**
			 * @var mixed
			 */
			private $push;

			/**
			 * @param mixed $diff Diff result.
			 * @param mixed $push Push result.
			 */
			public function __construct( $diff, $push ) {
				$this->diff = $diff;
				$this->push = $push;
			}

			/**
			 * @param mixed $id Repository id.
			 * @return mixed
			 */
			public function get_diff( $id ) {
				return $this->diff;
			}

			/**
			 * @param mixed ...$args Ignored.
			 * @return mixed
			 */
			public function execute_push( ...$args ) {
				return $this->push;
			}
		};
	}

	/**
	 * Drift must be distinguishable from both success and a crash; this is the
	 * one exit code a pipeline should branch on.
	 */
	public function test_diff_with_changes_exits_divergence(): void {
		$this->plugin(
			array(
				'registry'     => $this->registry( array( 'id' => 1, 'slug' => 'demo' ) ),
				'push_manager' => $this->push_manager(
					array(
						'total_changes' => 2,
						'modified'      => array( 'a.php' ),
						'added'         => array(),
						'deleted'       => array(),
					)
				),
			)
		);

		$this->expectException( \Puck_Test_Cli_Halt::class );
		$this->expectExceptionCode( \Puck_CLI::EXIT_DIVERGENCE );

		$this->cli->diff( array( 'demo' ), array() );
	}

	/**
	 * A clean tree is success — no halt at all.
	 */
	public function test_diff_without_changes_exits_success(): void {
		$this->plugin(
			array(
				'registry'     => $this->registry( array( 'id' => 1, 'slug' => 'demo' ) ),
				'push_manager' => $this->push_manager(
					array(
						'total_changes' => 0,
						'modified'      => array(),
						'added'         => array(),
						'deleted'       => array(),
					)
				),
			)
		);

		$this->cli->diff( array( 'demo' ), array() );

		$this->assertNull( \WP_CLI::$exit_code, 'A clean diff must exit 0, not signal a failure.' );
	}

	/**
	 * A bad slug is the caller's mistake and will fail identically if repeated.
	 */
	public function test_unknown_slug_exits_usage(): void {
		$this->plugin( array( 'registry' => $this->registry( null ) ) );

		$this->expectException( \Puck_Test_Cli_Halt::class );
		$this->expectExceptionCode( \Puck_CLI::EXIT_USAGE );

		$this->cli->status( array( 'nope' ), array() );
	}

	/**
	 * A missing provider driver is configuration, not a runtime fault.
	 */
	public function test_push_with_missing_provider_exits_usage(): void {
		$this->plugin(
			array(
				'registry'     => $this->registry( array( 'id' => 1, 'slug' => 'demo', 'provider' => 'ghost' ) ),
				'push_manager' => $this->push_manager( null, new \WP_Error( 'puck_provider_not_found', 'Provider driver not found.' ) ),
			)
		);

		$this->expectException( \Puck_Test_Cli_Halt::class );
		$this->expectExceptionCode( \Puck_CLI::EXIT_USAGE );

		$this->cli->push( array( 'demo' ), array( 'message' => 'msg' ) );
	}

	/**
	 * A provider rejection is a system failure: retrying later may work.
	 */
	public function test_push_failure_exits_failure(): void {
		$this->plugin(
			array(
				'registry'     => $this->registry( array( 'id' => 1, 'slug' => 'demo', 'provider' => 'github' ) ),
				'push_manager' => $this->push_manager( null, new \WP_Error( 'puck_push_rejected', 'Remote rejected the push.' ) ),
			)
		);

		$this->expectException( \Puck_Test_Cli_Halt::class );
		$this->expectExceptionCode( \Puck_CLI::EXIT_FAILURE );

		$this->cli->push( array( 'demo' ), array( 'message' => 'msg' ) );
	}

	/**
	 * Nothing to roll back to is a state divergence, not a crash.
	 */
	public function test_rollback_without_snapshot_exits_divergence(): void {
		$empty = sys_get_temp_dir() . '/puck-nosnap-' . bin2hex( random_bytes( 4 ) );
		mkdir( $empty, 0777, true );

		$backups = new class( $empty ) {
			/**
			 * @var string
			 */
			private $dir;

			/**
			 * @param string $dir Directory.
			 */
			public function __construct( $dir ) {
				$this->dir = $dir;
			}

			/**
			 * @return string
			 */
			public function get_backup_dir() {
				return $this->dir;
			}

			/**
			 * @param mixed ...$args Ignored.
			 * @return bool
			 */
			public function restore_snapshot( ...$args ) {
				return true;
			}
		};

		$this->plugin(
			array(
				'registry'       => $this->registry( array( 'id' => 1, 'slug' => 'demo' ) ),
				'backup_manager' => $backups,
			)
		);

		try {
			$this->expectException( \Puck_Test_Cli_Halt::class );
			$this->expectExceptionCode( \Puck_CLI::EXIT_DIVERGENCE );

			$this->cli->rollback( array( 'demo' ), array() );
		} finally {
			rmdir( $empty );
		}
	}

	/**
	 * A failed connectivity check is a system failure.
	 */
	public function test_failed_connection_test_exits_failure(): void {
		$provider = new class() {
			/**
			 * @param array $config Config.
			 * @return array
			 */
			public function test_connection( $config ) {
				return array(
					'success' => false,
					'message' => 'HTTP 401',
				);
			}
		};

		$this->plugin(
			array(
				'registry' => $this->registry( array( 'id' => 1, 'slug' => 'demo', 'provider' => 'github' ) ),
				'provider' => $provider,
			)
		);

		$this->expectException( \Puck_Test_Cli_Halt::class );
		$this->expectExceptionCode( \Puck_CLI::EXIT_FAILURE );

		$this->cli->test( array( 'demo' ), array() );
	}
}
