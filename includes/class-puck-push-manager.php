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
	 * Maximum files carried by one commit request.
	 *
	 * Providers take the whole change set in a single call, so a first push of a
	 * large plugin put every file in one request body and could exceed the
	 * provider's body limit or the 35-second HTTP timeout, failing an otherwise
	 * valid push with an opaque transport error.
	 *
	 * @var int
	 */
	const MAX_FILES_PER_COMMIT = 100;

	/**
	 * Maximum bytes of file content carried by one commit request.
	 *
	 * Ten megabytes of content plus base64/multipart overhead, which is well
	 * inside the documented limits of every supported provider. A single file
	 * larger than this is still pushed on its own rather than dropped: the
	 * scanner already refuses anything over 15 MB.
	 *
	 * @var int
	 */
	const MAX_BYTES_PER_COMMIT = 10485760;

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
	 * @param string $repo_id    Repository ID.
	 * @param string $message    Commit message.
	 * @param string $branch     Target branch (optional, defaults to repo branch).
	 * @param bool   $force      Bypass divergence check.
	 * @param array  $only_paths Optional paths to limit the push to (e.g. a config file).
	 * @return array|WP_Error
	 */
	public function execute_push( $repo_id, $message, $branch = '', $force = false, array $only_paths = array() ) {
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
			return $this->push_locked( $repo, $repo_id, $message, $branch, $force, $only_paths );
		} finally {
			Puck_Operation_Lock::release( $repo_id, $lock );
		}
	}

	/**
	 * Splits a change set into commit-sized batches.
	 *
	 * Two budgets apply, files and bytes, because they fail differently: a
	 * provider can reject a request for too many entries, or spend the HTTP
	 * timeout streaming a body that is too large. Deletes carry no content, so
	 * they only consume the file budget.
	 *
	 * A batch always holds at least one file, so a single file larger than the
	 * byte budget is pushed alone instead of being skipped. The per-file 15 MB
	 * refusal in push_locked() bounds how large that can be.
	 *
	 * @param array<int, array{path: string, content: string, action: string}> $files Change payload.
	 * @return array<int, array<int, array{path: string, content: string, action: string}>> Batches, in order.
	 */
	protected function batch_payload( array $files ) {
		$batches = array();
		$batch   = array();
		$bytes   = 0;

		foreach ( $files as $file ) {
			$size = isset( $file['content'] ) && is_string( $file['content'] ) ? strlen( $file['content'] ) : 0;

			$full = ! empty( $batch )
				&& ( count( $batch ) >= self::MAX_FILES_PER_COMMIT || ( $bytes + $size ) > self::MAX_BYTES_PER_COMMIT );

			if ( $full ) {
				$batches[] = $batch;
				$batch     = array();
				$bytes     = 0;
			}

			$batch[] = $file;
			$bytes  += $size;
		}

		if ( ! empty( $batch ) ) {
			$batches[] = $batch;
		}

		return $batches;
	}

	/**
	 * Records a failed push on the status and in the audit log, once per reason.
	 *
	 * A scheduled push that keeps failing for the same reason must leave one row,
	 * not one per interval: the log then records the start of the outage and the
	 * first success records its end, and neither is buried. So the reason is
	 * compared with the one already on record and a repeat is a no-op.
	 *
	 * This is also why the structural guards that abort before the provider is
	 * called are recorded here instead of staying silent. Silence made a
	 * repository that can never push — divergence, a renamed folder, an emptied
	 * directory — indistinguishable from one with nothing to push, and
	 * `wp puck logs` could not explain why auto-push never succeeded (ISSUE-34).
	 * The `status` field alone hid that from the log, and a row per interval would
	 * have buried the one that mattered.
	 *
	 * @param array  $repo    Repository record as read before the push attempt.
	 * @param string $repo_id Repository ID.
	 * @param string $message Failure reason, without a per-run timestamp.
	 * @return void
	 */
	private function record_push_failure( array $repo, $repo_id, $message ) {
		$already_current = isset( $repo['status'], $repo['status_message'] )
			&& 'error' === (string) $repo['status']
			&& (string) $repo['status_message'] === $message;

		if ( $already_current ) {
			return;
		}

		Puck_Audit_Logger::log( $repo_id, Puck_Audit_Logger::ACTION_PUSH, Puck_Audit_Logger::STATUS_FAILED, $message );
		$this->registry->update_status( $repo_id, 'error', $message );
	}

	/**
	 * Runs the push while the target lock is held.
	 *
	 * @param array  $repo       Repository record.
	 * @param string $repo_id    Repository ID.
	 * @param string $message    Commit message.
	 * @param string $branch     Target branch.
	 * @param bool   $force      Bypass divergence check.
	 * @param array  $only_paths Optional paths to limit the push to (e.g. a config file).
	 * @return array|WP_Error
	 */
	protected function push_locked( array $repo, $repo_id, $message, $branch, $force, array $only_paths = array() ) {
		if ( empty( $branch ) ) {
			$branch = ! empty( $repo['branch'] ) ? $repo['branch'] : 'main';
		}

		$provider = puck_push_pull()->get_provider( $repo['provider'] );
		if ( ! $provider ) {
			$this->record_push_failure( $repo, $repo_id, 'Push failed: the configured provider driver is not registered.' );

			return new WP_Error( 'puck_provider_not_found', 'Provider driver not found.' );
		}

		$dir = $this->registry->get_entity_path( $repo );

		// A missing directory scans as an empty tree, so every path in the stored
		// manifest would be classified "deleted" and the commit would empty the
		// remote repository. Fail closed here: get_diff() guards its own scan, but
		// the CLI and REST surfaces call this method directly, and a renamed or
		// removed theme/plugin folder is an ordinary accident.
		if ( ! is_dir( $dir ) ) {
			$error = new WP_Error(
				'puck_dir_not_found',
				'Target directory does not exist, so a push would delete every tracked file. Aborted.'
			);

			$this->record_push_failure( $repo, $repo_id, 'Push failed: ' . $error->get_error_message() );

			return $error;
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
					$error = new WP_Error(
						'puck_divergence_conflict',
						'Remote branch has newer commits not present locally. Pull/deploy remote changes first or select Force Push.',
						array( 'remote_sha' => $remote_commit['sha'] )
					);

					$this->record_push_failure( $repo, $repo_id, 'Push failed: ' . $error->get_error_message() );

					return $error;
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
		// not data loss, so it deliberately does not bypass this. A path-filtered
		// push cannot empty the repository — even with no matches it leaves every
		// tracked path untouched — so the guard does not apply to it.
		if ( empty( $only_paths ) && empty( $current_tree ) && ! empty( $baseline_tree ) ) {
			$error = new WP_Error(
				'puck_push_would_empty_repository',
				'Refusing to push: the entity directory contains no files, so the commit would delete every tracked file. Restore the files, or empty the repository at the provider.'
			);

			$this->record_push_failure( $repo, $repo_id, 'Push failed: ' . $error->get_error_message() );

			return $error;
		}

		// A caller that only wants to push the config file narrows the change set
		// here, after the delta is known but before any file is read or committed.
		// Paths are reduced to their basename because the manifest scanner keys
		// files relative to the entity root and the config file lives there.
		if ( ! empty( $only_paths ) ) {
			$allowed = array();
			foreach ( $only_paths as $path ) {
				$allowed[] = ltrim( basename( str_replace( '\\', '/', (string) $path ) ), '/' );
			}
			$allowed = array_values( array_unique( $allowed ) );

			$delta['added']         = array_values( array_intersect( $delta['added'], $allowed ) );
			$delta['modified']      = array_values( array_intersect( $delta['modified'], $allowed ) );
			$delta['deleted']       = array_values( array_intersect( $delta['deleted'], $allowed ) );
			$delta['total_changes'] = count( $delta['added'] ) + count( $delta['modified'] ) + count( $delta['deleted'] );

			if ( 0 === $delta['total_changes'] ) {
				return new WP_Error( 'puck_no_changes', 'No config changes to push.' );
			}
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

			$this->record_push_failure( $repo, $repo_id, 'Push failed: ' . $error_message );

			return new WP_Error( 'puck_file_too_large', $error_message, array( 'files' => $oversized ) );
		}

		// 4. Assemble changes payload.
		$files_payload = array();
		$unreadable    = array();

		// Add modified and added files.
		foreach ( $to_send as $rel_path ) {
			$abs_path = trailingslashit( $dir ) . $rel_path;
			if ( ! file_exists( $abs_path ) ) {
				continue;
			}

			// A file that exists but cannot be read must abort the push, not be
			// sent. The scan records an unreadable file as `HASH_ERROR`, which
			// differs from its previous hash and so arrives here classified as a
			// modification; `file_get_contents()` then returns false,
			// `base64_encode( false )` is '', and the driver commits a zero-byte
			// blob over content the user never edited. The scanner cannot guard
			// this on its own, because the delta decides which paths get read.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads a local entity file; wp_remote_get() is for remote URLs only.
			$content = is_readable( $abs_path ) ? file_get_contents( $abs_path ) : false;

			if ( ! is_string( $content ) ) {
				$unreadable[] = $rel_path;
				continue;
			}

			$action = in_array( $rel_path, $delta['added'], true ) ? 'create' : 'update';

			$files_payload[] = array(
				'path'    => $rel_path,
				'content' => $content,
				'action'  => $action,
			);
		}

		if ( ! empty( $unreadable ) ) {
			$error_message = sprintf(
				'Cannot read %d tracked file(s), so the push was aborted instead of committing them empty: %s. Fix the permissions and push again.',
				count( $unreadable ),
				implode( ', ', $unreadable )
			);

			$this->record_push_failure( $repo, $repo_id, 'Push failed: ' . $error_message );

			return new WP_Error( 'puck_file_unreadable', $error_message, array( 'files' => $unreadable ) );
		}

		// Add deleted files.
		foreach ( $delta['deleted'] as $rel_path ) {
			$files_payload[] = array(
				'path'    => $rel_path,
				'content' => '',
				'action'  => 'delete',
			);
		}

		// 5. Dispatch the changes, one bounded commit at a time.
		//
		// A push that spans several commits is not atomic: if a later batch is
		// rejected, the earlier commits are already on the remote branch. Nothing
		// local is advanced in that case, so the branch head no longer matches
		// last_pushed_sha and the next push refuses on divergence until the
		// operator pulls those commits. That is the safe failure: it stops the
		// next attempt from replaying creates for files that now exist remotely.
		$batches     = $this->batch_payload( $files_payload );
		$batch_count = count( $batches );
		$new_sha     = '';

		foreach ( $batches as $index => $batch ) {
			$batch_message = 1 === $batch_count
				? $message
				: sprintf( '%s (part %d/%d)', $message, $index + 1, $batch_count );

			$push_result = $provider->push_commit( $repo, $batch, $batch_message, $branch );

			if ( is_wp_error( $push_result ) ) {
				$partial = $index > 0;

				$this->record_push_failure(
					$repo,
					$repo_id,
					$partial
						? sprintf(
							'Push stopped at part %d of %d: %s. Parts 1-%d are already on %s; pull/deploy that revision before pushing again.',
							$index + 1,
							$batch_count,
							$push_result->get_error_message(),
							$index,
							$branch
						)
						: 'Push failed: ' . $push_result->get_error_message()
				);

				if ( ! $partial ) {
					return $push_result;
				}

				return new WP_Error(
					'puck_push_partial',
					sprintf(
						'Pushed %d of %d commits, then the provider rejected part %d: %s. Pull/deploy %s to bring the local baseline up to the remote branch, then push the remainder.',
						$index,
						$batch_count,
						$index + 1,
						$push_result->get_error_message(),
						$branch
					),
					array(
						'cause'       => $push_result->get_error_code(),
						'committed'   => $index,
						'total'       => $batch_count,
						'remote_head' => $new_sha,
					)
				);
			}

			if ( ! empty( $push_result['new_commit_sha'] ) ) {
				$new_sha = $push_result['new_commit_sha'];
			}
		}

		if ( '' === $new_sha ) {
			$new_sha = 'pushed';
		}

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
		// The manifest is the baseline every later diff is measured against.
		// Advancing revisions without it would make the next push see the same
		// changes again and re-commit them, so fail loudly instead.
		$manifest_saved = $this->scanner->save_manifest( $repo_id, $new_sha, $current_tree );
		if ( false === $manifest_saved ) {
			Puck_Audit_Logger::log(
				$repo_id,
				Puck_Audit_Logger::ACTION_PUSH,
				Puck_Audit_Logger::STATUS_FAILED,
				'The changes reached the remote but the manifest baseline could not be saved; revision state was left unchanged to prevent a duplicate commit.'
			);

			return new WP_Error(
				'puck_manifest_write_failed',
				'The changes were pushed, but the local manifest could not be saved. No revision state was advanced; resolve the database error before pushing again.'
			);
		}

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
