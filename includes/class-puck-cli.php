<?php
/**
 * WP-CLI Commands Suite
 *
 * Implements the "wp puck" CLI namespace for command-line management of
 * bidirectional Git operations, connection testing, and deployments.
 *
 * This file is part of Puck Push & Pull.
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
 * @package Puck_Push_Pull
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers the wp puck WP-CLI command suite (status, diff, test, logs).
 *
 * @package Puck_Push_Pull
 */
class Puck_CLI {

	/**
	 * Exit code: system or provider failure — network, authentication,
	 * extraction. Retrying may work.
	 */
	const EXIT_FAILURE = 1;

	/**
	 * Exit code: the request itself was wrong — unknown slug, missing provider
	 * driver, missing target directory. Repeating it will fail identically.
	 */
	const EXIT_USAGE = 2;

	/**
	 * Exit code: tracked state diverges from expectation — uncommitted drift
	 * reported by `diff`, or a rollback with no snapshot to restore. This is
	 * the code a pipeline should branch on.
	 */
	const EXIT_DIVERGENCE = 3;

	/**
	 * Reports an error and exits with a specific code.
	 *
	 * `WP_CLI::error()` always exits 1, which collapses "you passed a bad slug"
	 * and "the provider is unreachable" into the same signal. The message is
	 * therefore printed without exiting, and the code is chosen by the caller.
	 *
	 * @param string $message Message to print.
	 * @param int    $code    Exit code.
	 * @return void
	 */
	private function fail( $message, $code = self::EXIT_FAILURE ) {
		WP_CLI::error( $message, false );
		WP_CLI::halt( $code );
	}

	/**
	 * Reports a WP_Error, deriving the exit code from its error code.
	 *
	 * @param string   $message Message prefix.
	 * @param WP_Error $error   Error to report.
	 * @return void
	 */
	private function fail_wp_error( $message, $error ) {
		$usage_codes = array( 'puck_repo_not_found', 'puck_provider_not_found', 'puck_dir_not_found' );

		$code = in_array( $error->get_error_code(), $usage_codes, true ) ? self::EXIT_USAGE : self::EXIT_FAILURE;

		$this->fail( $message . $error->get_error_message(), $code );
	}

	/**
	 * Displays synchronization status of tracked repositories.
	 *
	 * ## OPTIONS
	 *
	 * [<slug>]
	 * : Optional entity slug (e.g. harsh-trivedi).
	 *
	 * [--format=<format>]
	 * : Render output format (table, json, csv, yaml).
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp puck status
	 *     wp puck status harsh-trivedi --format=json
	 *
	 * @when after_wp_load
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function status( $args, $assoc_args ) {
		$registry = puck_push_pull()->registry;
		$all      = $registry->get_all();

		if ( ! empty( $args[0] ) ) {
			$repo = $registry->get_by_slug( $args[0] );
			if ( ! $repo ) {
				$this->fail( sprintf( 'No repository found for slug "%s".', $args[0] ), self::EXIT_USAGE );
			}
			$all = array( $repo['id'] => $repo );
		}

		if ( empty( $all ) ) {
			WP_CLI::line( 'No repositories currently tracked by Puck Push & Pull.' );
			return;
		}

		$rows = array();
		foreach ( $all as $repo ) {
			$update = puck_push_pull()->update_manager->check_entity_update( $repo );
			$status = ( $update && ! empty( $update['has_update'] ) ) ? 'Update Available' : 'In Sync';

			$rows[] = array(
				'ID'         => $repo['id'],
				'Type'       => ucfirst( $repo['type'] ),
				'Slug'       => $repo['slug'],
				'Provider'   => ucfirst( $repo['provider'] ),
				'Branch'     => $repo['branch'],
				'Version'    => puck_push_pull()->update_manager->detect_installed_version( $repo ),
				'Commit'     => substr( puck_push_pull()->update_manager->detect_installed_commit( $repo ), 0, 8 ),
				'Status'     => $status,
				'AutoDeploy' => ! empty( $repo['auto_deploy'] ) ? 'Yes' : 'No',
				'AutoPush'   => ! empty( $repo['auto_push'] ) ? 'Yes' : 'No',
			);
		}

		WP_CLI\Utils\format_items( $assoc_args['format'], $rows, array( 'ID', 'Type', 'Slug', 'Provider', 'Branch', 'Version', 'Commit', 'Status', 'AutoDeploy', 'AutoPush' ) );
	}

	/**
	 * Pulls and deploys the latest remote commit for a theme or plugin.
	 *
	 * ## OPTIONS
	 *
	 * <slug>
	 * : Directory slug of the tracked repository.
	 *
	 * [--type=<type>]
	 * : Entity type ('theme' or 'plugin').
	 * ---
	 * default: theme
	 * options:
	 *   - theme
	 *   - plugin
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp puck pull harsh-trivedi
	 *     wp puck pull my-plugin --type=plugin
	 *
	 * @when after_wp_load
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function pull( $args, $assoc_args ) {
		$slug = $args[0];
		$type = isset( $assoc_args['type'] ) ? $assoc_args['type'] : 'theme';

		$registry = puck_push_pull()->registry;
		$repo     = $registry->get_by_slug( $slug, $type );

		if ( ! $repo ) {
			$this->fail( sprintf( 'Repository "%s" not found in registry.', $slug ), self::EXIT_USAGE );
		}

		WP_CLI::line( sprintf( 'Deploying latest remote version of %s (%s)...', $slug, $type ) );

		// Flush transient.
		delete_transient( 'puck_update_' . $repo['id'] );
		delete_site_transient( 'update_themes' );
		delete_site_transient( 'update_plugins' );

		$result = puck_push_pull()->silent_upgrader->upgrade( $slug, $type );
		if ( is_wp_error( $result ) ) {
			$this->fail_wp_error( 'Deployment failed: ', $result );
		}

		$registry->update_status( $repo['id'], 'in_sync', 'CLI Pull & Deploy' );
		WP_CLI::success( sprintf( 'Successfully deployed %s!', $slug ) );
	}

	/**
	 * Scans and displays differential changes against baseline manifest.
	 *
	 * ## OPTIONS
	 *
	 * <slug>
	 * : Directory slug.
	 *
	 * ## EXAMPLES
	 *
	 *     wp puck diff harsh-trivedi
	 *
	 * @when after_wp_load
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments (unused).
	 */
	public function diff( $args, $assoc_args ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- signature mandated by the WP-CLI command callback (args, assoc_args).
		$slug     = $args[0];
		$registry = puck_push_pull()->registry;
		$repo     = $registry->get_by_slug( $slug );

		if ( ! $repo ) {
			$this->fail( sprintf( 'Repository "%s" not found.', $slug ), self::EXIT_USAGE );
		}

		$delta = puck_push_pull()->push_manager->get_diff( $repo['id'] );
		if ( is_wp_error( $delta ) ) {
			$this->fail_wp_error( '', $delta );
		}

		WP_CLI::line( sprintf( 'Differential Scan for %s (Total changes: %d):', $slug, $delta['total_changes'] ) );

		if ( ! empty( $delta['modified'] ) ) {
			WP_CLI::line( WP_CLI::colorize( '%YModified files:%n' ) );
			foreach ( $delta['modified'] as $f ) {
				WP_CLI::line( '  ~ ' . $f );
			}
		}

		if ( ! empty( $delta['added'] ) ) {
			WP_CLI::line( WP_CLI::colorize( '%GAdded files:%n' ) );
			foreach ( $delta['added'] as $f ) {
				WP_CLI::line( '  + ' . $f );
			}
		}

		if ( ! empty( $delta['deleted'] ) ) {
			WP_CLI::line( WP_CLI::colorize( '%RDeleted files:%n' ) );
			foreach ( $delta['deleted'] as $f ) {
				WP_CLI::line( '  - ' . $f );
			}
		}

		if ( 0 === $delta['total_changes'] ) {
			WP_CLI::line( '  No changes detected.' );

			return;
		}

		// Drift exists. Exiting 0 here is why `wp puck diff` could never gate a
		// pipeline; the whole point of the command is to answer "is the tree clean?".
		WP_CLI::halt( self::EXIT_DIVERGENCE );
	}

	/**
	 * Commits and pushes local file modifications to the remote repository.
	 *
	 * ## OPTIONS
	 *
	 * <slug>
	 * : Directory slug.
	 *
	 * --message=<msg>
	 * : Commit message.
	 *
	 * [--branch=<branch>]
	 * : Target remote branch.
	 *
	 * [--force]
	 * : Bypass divergence check.
	 *
	 * ## EXAMPLES
	 *
	 *     wp puck push harsh-trivedi --message="Updated layout templates"
	 *     wp puck push harsh-trivedi --message="Hotfix" --force
	 *
	 * @when after_wp_load
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function push( $args, $assoc_args ) {
		$slug    = $args[0];
		$message = $assoc_args['message'];
		$branch  = isset( $assoc_args['branch'] ) ? $assoc_args['branch'] : '';
		$force   = isset( $assoc_args['force'] );

		$registry = puck_push_pull()->registry;
		$repo     = $registry->get_by_slug( $slug );

		if ( ! $repo ) {
			$this->fail( sprintf( 'Repository "%s" not found.', $slug ), self::EXIT_USAGE );
		}

		WP_CLI::line( sprintf( 'Scanning and pushing changes for %s...', $slug ) );

		$result = puck_push_pull()->push_manager->execute_push( $repo['id'], $message, $branch, $force );
		if ( is_wp_error( $result ) ) {
			$this->fail_wp_error( 'Push failed: ', $result );
		}

		WP_CLI::success( sprintf( 'Successfully pushed %d file(s) with commit %s!', $result['files_count'], substr( $result['new_commit_sha'], 0, 8 ) ) );
	}

	/**
	 * Tests connection to a repository's Git provider.
	 *
	 * ## OPTIONS
	 *
	 * <slug>
	 * : Directory slug.
	 *
	 * ## EXAMPLES
	 *
	 *     wp puck test harsh-trivedi
	 *
	 * @when after_wp_load
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments (unused).
	 */
	public function test( $args, $assoc_args ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- signature mandated by the WP-CLI command callback (args, assoc_args).
		$slug     = $args[0];
		$registry = puck_push_pull()->registry;
		$repo     = $registry->get_by_slug( $slug );

		if ( ! $repo ) {
			$this->fail( sprintf( 'Repository "%s" not found.', $slug ), self::EXIT_USAGE );
		}

		$provider = puck_push_pull()->get_provider( $repo['provider'] );
		if ( ! $provider ) {
			$this->fail( 'Provider driver not found.', self::EXIT_USAGE );
		}

		$config          = $repo;
		$config['token'] = $registry->get_decrypted_token( $repo );

		$result = $provider->test_connection( $config );
		if ( empty( $result['success'] ) ) {
			$this->fail( 'Connection test failed: ' . $result['message'] );
		}

		WP_CLI::success( $result['message'] );
	}

	/**
	 * Restores previous backup snapshot for an entity.
	 *
	 * ## OPTIONS
	 *
	 * <slug>
	 * : Directory slug.
	 *
	 * ## EXAMPLES
	 *
	 *     wp puck rollback harsh-trivedi
	 *
	 * @when after_wp_load
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments (unused).
	 */
	public function rollback( $args, $assoc_args ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- signature mandated by the WP-CLI command callback (args, assoc_args).
		$slug     = $args[0];
		$registry = puck_push_pull()->registry;
		$repo     = $registry->get_by_slug( $slug );

		if ( ! $repo ) {
			$this->fail( sprintf( 'Repository "%s" not found.', $slug ), self::EXIT_USAGE );
		}

		$backup_dir = puck_push_pull()->backup_manager->get_backup_dir();
		$files      = glob( trailingslashit( $backup_dir ) . $repo['slug'] . '-*.zip' );

		if ( ! is_array( $files ) || empty( $files ) ) {
			$this->fail( 'No backup snapshot found for rollback.', self::EXIT_DIVERGENCE );
		}

		rsort( $files );
		$latest_zip = $files[0];
		$target_dir = $registry->get_entity_path( $repo );

		$res = puck_push_pull()->backup_manager->restore_snapshot( $latest_zip, $target_dir );
		if ( is_wp_error( $res ) ) {
			$this->fail_wp_error( '', $res );
		}

		// Keep the manifest in step with the restored tree, or the next scheduled
		// push would commit the rollback to the branch it was rolled back from.
		$rebaselined = $registry->rebaseline_after_rollback( $repo['id'] );

		WP_CLI::success(
			sprintf(
				'Rolled back %s to snapshot %s!%s',
				$slug,
				basename( $latest_zip ),
				$rebaselined ? ' Manifest baseline refreshed.' : ' Manifest baseline left unchanged.'
			)
		);
	}

	/**
	 * Displays recent sync and deployment audit logs.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<limit>]
	 * : Number of logs to retrieve.
	 * ---
	 * default: 20
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp puck logs --limit=10
	 *
	 * @when after_wp_load
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function logs( $args, $assoc_args ) {
		$limit = isset( $assoc_args['limit'] ) ? (int) $assoc_args['limit'] : 20;
		$logs  = Puck_Audit_Logger::get_recent( $limit );

		if ( empty( $logs ) ) {
			WP_CLI::line( 'No audit logs recorded.' );
			return;
		}

		$rows = array();
		foreach ( $logs as $l ) {
			$rows[] = array(
				'Date'      => $l['created_at'],
				'Repo'      => $l['repo_id'],
				'Action'    => strtoupper( $l['action'] ),
				'Status'    => ucfirst( $l['status'] ),
				'Operation' => isset( $l['correlation_id'] ) ? substr( $l['correlation_id'], 0, 8 ) : '',
				'Commit'    => substr( $l['commit_sha'], 0, 8 ),
				'Message'   => $l['message'],
			);
		}

		WP_CLI\Utils\format_items( $assoc_args['format'], $rows, array( 'Date', 'Repo', 'Action', 'Status', 'Operation', 'Commit', 'Message' ) );
	}

	/**
	 * Shows the background deployment queue.
	 *
	 * Webhook deploys answer `202` before the upgrade runs, so this is the only
	 * place an operator can see whether a queued deployment actually completed.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Render output in a particular format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp puck jobs
	 *     wp puck jobs --format=json
	 *
	 * @subcommand jobs
	 * @when after_wp_load
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function jobs( $args, $assoc_args ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- signature mandated by the WP-CLI command callback (args, assoc_args).
		$jobs = Puck_Deploy_Queue::jobs();

		if ( empty( $jobs ) ) {
			WP_CLI::line( 'The deployment queue is empty.' );
			return;
		}

		$rows = array();
		foreach ( $jobs as $job ) {
			$rows[] = array(
				'Repo'     => $job['repo_id'],
				'Status'   => $job['status'],
				'Target'   => substr( (string) $job['target_sha'], 0, 8 ),
				'Attempts' => $job['attempts'],
				'Queued'   => $job['queued_at'],
				'Ended'    => $job['ended_at'],
				'Error'    => $job['error'],
			);
		}

		WP_CLI\Utils\format_items( $assoc_args['format'], $rows, array( 'Repo', 'Status', 'Target', 'Attempts', 'Queued', 'Ended', 'Error' ) );
	}
}

WP_CLI::add_command( 'puck', 'Puck_CLI' );
