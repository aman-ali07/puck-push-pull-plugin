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
 * Sanitizes file payloads and delegates commits to the configured provider.
 *
 * @package Puck_Push_Pull
 */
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

	/**
	 * Constructor.
	 *
	 * @param Puck_Repository_Registry $registry Repository registry.
	 * @param Puck_Manifest_Scanner    $scanner  Manifest scanner.
	 */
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

		// Serialize per target: a push and a deploy of the same slug mutate the same
		// files and the same baseline manifest, and interleaving them lets a push
		// commit a tree that a concurrent deploy is halfway through replacing.
		$lock = Puck_Operation_Lock::acquire( $repo_id, 'push' );
		if ( is_wp_error( $lock ) ) {
			Puck_Audit_Logger::log( $repo_id, Puck_Audit_Logger::ACTION_PUSH, Puck_Audit_Logger::STATUS_SKIPPED, 'Push skipped: ' . $lock->get_error_message() );

			return $lock;
		}

		try {
			return $this->push_locked( $repo, $repo_id, $message, $branch, $force );
		} finally {
			Puck_Operation_Lock::release( $repo_id, $lock );
		}
	}

	/**
	 * Runs the push while the target lock is held.
	 *
	 * @param array  $repo    Repository record.
	 * @param string $repo_id Repository ID.
	 * @param string $message Commit message.
	 * @param string $branch   Target branch.
	 * @param bool   $force    Bypass divergence check.
	 * @return array|WP_Error
	 */
	protected function push_locked( array $repo, $repo_id, $message, $branch, $force ) {
		if ( empty( $branch ) ) {
			$branch = ! empty( $repo['branch'] ) ? $repo['branch'] : 'main';
		}

		$provider = puck_push_pull()->get_provider( $repo['provider'] );
		if ( ! $provider ) {
			return new WP_Error( 'puck_provider_not_found', 'Provider driver not found.' );
		}

		$dir = $this->registry->get_entity_path( $repo );

		// A missing directory scans as an empty tree, so every path in the stored
		// manifest would be classified "deleted" and the commit would empty the
		// remote repository. Fail closed here: get_diff() guards its own scan, but
		// the CLI and REST surfaces call this method directly, and a renamed or
		// removed theme/plugin folder is an ordinary accident.
		if ( ! is_dir( $dir ) ) {
			return new WP_Error(
				'puck_dir_not_found',
				'Target directory does not exist, so a push would delete every tracked file. Aborted.'
			);
		}

		// 1. Check for remote divergence unless force is specified.
		//
		// Divergence compares what the provider reports as the branch head against
		// the last SHA *this install* pushed. Comparing against a field that also
		// recorded deploys meant a deploy could make the next push look divergent.
		if ( ! $force ) {
			$remote_commit = $provider->get_branch_commit( $repo, $branch );
			if ( ! is_wp_error( $remote_commit ) && ! empty( $remote_commit['sha'] ) ) {
				$last_known = ! empty( $repo['last_pushed_sha'] ) ? $repo['last_pushed_sha'] : '';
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

		// Deleting every tracked file is not a routine push: it is what an empty or
		// unreadable entity looks like. Refuse it rather than emptying the remote
		// repository, which no automated path can undo. $force covers divergence,
		// not data loss, so it deliberately does not bypass this.
		if ( empty( $current_tree ) && ! empty( $baseline_tree ) ) {
			return new WP_Error(
				'puck_push_would_empty_repository',
				'Refusing to push: the entity directory contains no files, so the commit would delete every tracked file. Restore the files, or empty the repository at the provider.'
			);
		}

		if ( 0 === $delta['total_changes'] ) {
			return new WP_Error( 'puck_no_changes', 'No local file changes detected to commit.' );
		}

		// 3. Refuse oversized files before any content is read into memory.
		$to_send   = array_merge( $delta['modified'], $delta['added'] );
		$oversized = $this->scanner->find_oversized_files( $current_tree, $to_send );

		if ( ! empty( $oversized ) ) {
			$error_message = sprintf(
				'Cannot push files larger than 15 MB: %s. Remove them or commit them outside Puck Push & Pull.',
				implode( ', ', $oversized )
			);

			Puck_Audit_Logger::log( $repo_id, Puck_Audit_Logger::ACTION_PUSH, Puck_Audit_Logger::STATUS_FAILED, $error_message );

			return new WP_Error( 'puck_file_too_large', $error_message, array( 'files' => $oversized ) );
		}

		// 4. Assemble changes payload.
		$files_payload = array();

		// Add modified and added files.
		foreach ( $to_send as $rel_path ) {
			$abs_path = trailingslashit( $dir ) . $rel_path;
			if ( ! file_exists( $abs_path ) ) {
				continue;
			}

			$action = in_array( $rel_path, $delta['added'], true ) ? 'create' : 'update';

			$files_payload[] = array(
				'path'    => $rel_path,
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads a local entity file; wp_remote_get() is for remote URLs only.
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

		// 5. Dispatch commit to provider.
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

		// 6. Update local state (.gitcommit, DB manifest, and registry status).
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- writes a plain stamp file next to the synced entity; WP_Filesystem adds no capability handling for plugin-owned paths.
		$stamp_written = file_put_contents( trailingslashit( $dir ) . '.gitcommit', $new_sha );
		if ( false === $stamp_written ) {
			Puck_Audit_Logger::log(
				$repo_id,
				Puck_Audit_Logger::ACTION_PUSH,
				Puck_Audit_Logger::STATUS_SKIPPED,
				'Push succeeded but the local .gitcommit stamp could not be written; next scan may re-detect the same delta.'
			);
		}
		$this->scanner->save_manifest( $repo_id, $new_sha, $current_tree );
		$this->registry->record_revisions(
			$repo_id,
			array(
				'remote_head' => $new_sha,
				'pushed'      => $new_sha,
				// Pushing leaves the local tree identical to the pushed commit, so
				// the deployed revision is now the same one. Recording it stops the
				// update manager from offering this install its own commit.
				'deployed'    => $new_sha,
			)
		);
		$this->registry->update_status( $repo_id, 'in_sync', sprintf( 'Pushed %d changes', $delta['total_changes'] ) );

		// Flush transients.
		delete_transient( 'puck_update_' . $repo_id );

		Puck_Audit_Logger::log(
			$repo_id,
			Puck_Audit_Logger::ACTION_PUSH,
			Puck_Audit_Logger::STATUS_SUCCESS,
			sprintf( 'Pushed %d changes to %s: "%s"', $delta['total_changes'], $branch, $message ),
			$new_sha,
			array(
				'changes' => $delta['total_changes'],
				'branch'  => $branch,
			)
		);

		return array(
			'success'        => true,
			'new_commit_sha' => $new_sha,
			'files_count'    => $delta['total_changes'],
		);
	}
}
