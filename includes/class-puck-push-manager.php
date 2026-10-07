<?php
/**
 * Push Manager
 *
 * Orchestrates outbound Git synchronization:
 * - Scans local filesystem changes against baseline manifest
 * - Detects divergence against remote branch HEAD
 * - Assembles file change payloads
 * - Dispatches commits via Provider SPI
 * - Updates local manifest and commit stamps
 *
 * @package Puck_Push_Pull
 */

defined( 'ABSPATH' ) || exit;

class Puck_Push_Manager {

	/**
	 * Repository registry.
	 *
	 * @var Puck_Repository_Registry
	 */
	protected $registry;

	/**
	 * Manifest scanner.
	 *
	 * @var Puck_Manifest_Scanner
	 */
	protected $scanner;

	public function __construct( Puck_Repository_Registry $registry, Puck_Manifest_Scanner $scanner ) {
		$this->registry = $registry;
		$this->scanner  = $scanner;
	}

	/**
	 * Performs a differential scan of changes for a repository.
	 *
	 * @param string $repo_id Repository ID.
	 * @return array|WP_Error Array with 'modified', 'added', 'deleted', 'total_changes', 'current_tree'
	 */
	public function get_diff( $repo_id ) {
		$repo = $this->registry->get( $repo_id );
		if ( ! $repo ) {
			return new WP_Error( 'puck_repo_not_found', 'Repository not found.' );
		}

		$dir = $this->registry->get_entity_path( $repo );
		if ( ! is_dir( $dir ) ) {
			return new WP_Error( 'puck_dir_not_found', 'Target directory does not exist.' );
		}

		$current_tree  = $this->scanner->scan_directory( $dir );
		$baseline_tree = $this->scanner->get_manifest( $repo_id );

		$delta                 = $this->scanner->calculate_delta( $current_tree, $baseline_tree );
		$delta['current_tree'] = $current_tree;
		$delta['repo_id']      = $repo_id;
		$delta['repo_name']    = $repo['name'];

		return $delta;
	}

	/**
	 * Executes an outbound commit and push to remote Git provider.
	 *
	 * @param string $repo_id Repository ID.
	 * @param string $message Commit message.
	 * @param string $branch Target branch (optional, defaults to repo branch).
	 * @param bool   $force Bypass divergence check.
	 * @return array|WP_Error
	 */
	public function execute_push( $repo_id, $message, $branch = '', $force = false ) {
		$repo = $this->registry->get( $repo_id );
		if ( ! $repo ) {
			return new WP_Error( 'puck_repo_not_found', 'Repository not found.' );
		}

		if ( empty( $branch ) ) {
			$branch = ! empty( $repo['branch'] ) ? $repo['branch'] : 'main';
		}

		$provider = puck_push_pull()->get_provider( $repo['provider'] );
		if ( ! $provider ) {
			return new WP_Error( 'puck_provider_not_found', 'Provider driver not found.' );
		}

		$dir = $this->registry->get_entity_path( $repo );

		// 1. Check for remote divergence unless force is specified.
		if ( ! $force ) {
			$remote_commit = $provider->get_branch_commit( $repo, $branch );
			if ( ! is_wp_error( $remote_commit ) && ! empty( $remote_commit['sha'] ) ) {
				$last_known = ! empty( $repo['last_commit_sha'] ) ? $repo['last_commit_sha'] : '';
				if ( ! empty( $last_known ) && $remote_commit['sha'] !== $last_known ) {
					return new WP_Error(
						'puck_divergence_conflict',
						'Remote branch has newer commits not present locally. Pull/deploy remote changes first or select Force Push.',
						array( 'remote_sha' => $remote_commit['sha'] )
					);
				}
			}
		}

		// 2. Compute local file diff.
		$current_tree  = $this->scanner->scan_directory( $dir );
		$baseline_tree = $this->scanner->get_manifest( $repo_id );
		$delta         = $this->scanner->calculate_delta( $current_tree, $baseline_tree );

		if ( 0 === $delta['total_changes'] ) {
			return new WP_Error( 'puck_no_changes', 'No local file changes detected to commit.' );
		}

		// 3. Assemble changes payload.
		$files_payload = array();

		// Add modified and added files.
		$to_send = array_merge( $delta['modified'], $delta['added'] );
		foreach ( $to_send as $rel_path ) {
			$abs_path = trailingslashit( $dir ) . $rel_path;
			if ( ! file_exists( $abs_path ) ) {
				continue;
			}

			$action = in_array( $rel_path, $delta['added'], true ) ? 'create' : 'update';

			$files_payload[] = array(
				'path'    => $rel_path,
				'content' => file_get_contents( $abs_path ),
				'action'  => $action,
			);
		}

		// Add deleted files.
		foreach ( $delta['deleted'] as $rel_path ) {
			$files_payload[] = array(
				'path'    => $rel_path,
				'content' => '',
				'action'  => 'delete',
			);
		}

		// 4. Dispatch commit to provider.
		$push_result = $provider->push_commit( $repo, $files_payload, $message, $branch );
		if ( is_wp_error( $push_result ) ) {
			Puck_Audit_Logger::log(
				$repo_id,
				Puck_Audit_Logger::ACTION_PUSH,
				Puck_Audit_Logger::STATUS_FAILED,
				'Push failed: ' . $push_result->get_error_message()
			);
			return $push_result;
		}

		$new_sha = isset( $push_result['new_commit_sha'] ) ? $push_result['new_commit_sha'] : 'pushed';

		// 5. Update local state (.gitcommit, DB manifest, and registry status).
		@file_put_contents( trailingslashit( $dir ) . '.gitcommit', $new_sha );
		$this->scanner->save_manifest( $repo_id, $new_sha, $current_tree );
		$this->registry->update_status( $repo_id, 'in_sync', $new_sha, sprintf( 'Pushed %d changes', $delta['total_changes'] ) );

		// Flush transients.
		delete_transient( 'puck_update_' . $repo_id );

		Puck_Audit_Logger::log(
			$repo_id,
			Puck_Audit_Logger::ACTION_PUSH,
			Puck_Audit_Logger::STATUS_SUCCESS,
			sprintf( 'Pushed %d changes to %s: "%s"', $delta['total_changes'], $branch, $message ),
			$new_sha,
			array( 'changes' => $delta['total_changes'], 'branch' => $branch )
		);

		return array(
			'success'        => true,
			'new_commit_sha' => $new_sha,
			'files_count'    => $delta['total_changes'],
		);
	}
}
