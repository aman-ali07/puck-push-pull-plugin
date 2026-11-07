<?php
/**
 * WP-CLI Commands Suite
 *
 * Implements the "wp puck" CLI namespace for command-line management of
 * bidirectional Git operations, connection testing, and deployments.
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
				WP_CLI::error( sprintf( 'No repository found for slug "%s".', $args[0] ) );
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
			);
		}

		WP_CLI\Utils\format_items( $assoc_args['format'], $rows, array( 'ID', 'Type', 'Slug', 'Provider', 'Branch', 'Version', 'Commit', 'Status', 'AutoDeploy' ) );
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
			WP_CLI::error( sprintf( 'Repository "%s" not found in registry.', $slug ) );
		}

		WP_CLI::line( sprintf( 'Deploying latest remote version of %s (%s)...', $slug, $type ) );

		// Flush transient.
		delete_transient( 'puck_update_' . $repo['id'] );
		delete_site_transient( 'update_themes' );
		delete_site_transient( 'update_plugins' );

		$result = puck_push_pull()->silent_upgrader->upgrade( $slug, $type );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( 'Deployment failed: ' . $result->get_error_message() );
		}

		$registry->update_status( $repo['id'], 'in_sync', '', 'CLI Pull & Deploy' );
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
			WP_CLI::error( sprintf( 'Repository "%s" not found.', $slug ) );
		}

		$delta = puck_push_pull()->push_manager->get_diff( $repo['id'] );
		if ( is_wp_error( $delta ) ) {
			WP_CLI::error( $delta->get_error_message() );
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
		}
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
			WP_CLI::error( sprintf( 'Repository "%s" not found.', $slug ) );
		}

		WP_CLI::line( sprintf( 'Scanning and pushing changes for %s...', $slug ) );

		$result = puck_push_pull()->push_manager->execute_push( $repo['id'], $message, $branch, $force );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( 'Push failed: ' . $result->get_error_message() );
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
			WP_CLI::error( sprintf( 'Repository "%s" not found.', $slug ) );
		}

		$provider = puck_push_pull()->get_provider( $repo['provider'] );
		if ( ! $provider ) {
			WP_CLI::error( 'Provider driver not found.' );
		}

		$config          = $repo;
		$config['token'] = $registry->get_decrypted_token( $repo );

		$result = $provider->test_connection( $config );
		if ( empty( $result['success'] ) ) {
			WP_CLI::error( 'Connection test failed: ' . $result['message'] );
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
			WP_CLI::error( sprintf( 'Repository "%s" not found.', $slug ) );
		}

		$backup_dir = puck_push_pull()->backup_manager->get_backup_dir();
		$files      = glob( trailingslashit( $backup_dir ) . $repo['slug'] . '-*.zip' );

		if ( ! is_array( $files ) || empty( $files ) ) {
			WP_CLI::error( 'No backup snapshot found for rollback.' );
		}

		rsort( $files );
		$latest_zip = $files[0];
		$target_dir = $registry->get_entity_path( $repo );

		$res = puck_push_pull()->backup_manager->restore_snapshot( $latest_zip, $target_dir );
		if ( is_wp_error( $res ) ) {
			WP_CLI::error( $res->get_error_message() );
		}

		WP_CLI::success( sprintf( 'Rolled back %s to snapshot %s!', $slug, basename( $latest_zip ) ) );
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
}

WP_CLI::add_command( 'puck', 'Puck_CLI' );
