<?php
/**
 * Repository Registry
 *
 * Manages tracked WordPress themes and plugins, persistence in wp_options,
 * status states, and secure retrieval of decrypted credentials.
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
 * Persists tracked repository configuration as a sanitized option array.
 *
 * @package Puck_Push_Pull
 */
class Puck_Repository_Registry {

	/**
	 * Option key where repository configs are stored.
	 */
	const OPTION_REPOSITORIES = 'puck_repositories';

	/**
	 * In-memory repository cache.
	 *
	 * @var array|null
	 */
	private $repositories = null;

	/**
	 * Manifest scanner, used to purge the baseline that belongs to a repository
	 * when that repository is deleted or re-pointed at a different target.
	 *
	 * Optional so the registry stays constructible without the database layer.
	 *
	 * @var Puck_Manifest_Scanner|null
	 */
	private $scanner;

	/**
	 * Constructor.
	 *
	 * @param Puck_Manifest_Scanner|null $scanner Manifest scanner.
	 */
	public function __construct( $scanner = null ) {
		$this->scanner = $scanner;
	}

	/**
	 * Loads all registered repositories.
	 *
	 * @return array<string, array>
	 */
	public function get_all() {
		if ( null !== $this->repositories ) {
			return $this->repositories;
		}

		$data = get_option( self::OPTION_REPOSITORIES, array() );
		if ( ! is_array( $data ) ) {
			$data = array();
		}

		$this->repositories = $data;
		return $this->repositories;
	}

	/**
	 * Retrieves a repository by ID.
	 *
	 * @param string $id Unique repository ID.
	 * @return array|null
	 */
	public function get( $id ) {
		$all = $this->get_all();
		return isset( $all[ $id ] ) ? $all[ $id ] : null;
	}

	/**
	 * Retrieves a repository by its theme or plugin slug.
	 *
	 * @param string $slug Theme or plugin directory slug.
	 * @param string $type Optional entity type ('theme' or 'plugin').
	 * @return array|null
	 */
	public function get_by_slug( $slug, $type = null ) {
		$all = $this->get_all();
		foreach ( $all as $repo ) {
			if ( $repo['slug'] === $slug ) {
				if ( null === $type || $repo['type'] === $type ) {
					return $repo;
				}
			}
		}
		return null;
	}

	/**
	 * Retrieves all repositories of a given type ('theme' or 'plugin').
	 *
	 * @param string $type 'theme' or 'plugin'.
	 * @return array
	 */
	public function get_by_type( $type ) {
		$all      = $this->get_all();
		$filtered = array();
		foreach ( $all as $id => $repo ) {
			if ( isset( $repo['type'] ) && $repo['type'] === $type ) {
				$filtered[ $id ] = $repo;
			}
		}
		return $filtered;
	}

	/**
	 * Saves or updates a repository.
	 *
	 * @param array $repo Repository data array.
	 * @return bool|WP_Error True on success, WP_Error when the target is already mapped.
	 */
	public function save( array $repo ) {
		if ( empty( $repo['id'] ) ) {
			$repo['id'] = sanitize_key( $repo['type'] . '-' . $repo['slug'] );
		}

		// Sanitize values.
		$id   = sanitize_key( $repo['id'] );
		$type = in_array( $repo['type'], array( 'theme', 'plugin' ), true ) ? $repo['type'] : 'theme';
		$slug = sanitize_file_name( $repo['slug'] );

		// One target may only be mapped once; two configs racing for the same
		// directory would make deployments and update transients ambiguous.
		$all = $this->get_all();
		foreach ( $all as $existing_id => $existing ) {
			if ( $existing_id === $id ) {
				continue;
			}
			if ( isset( $existing['type'], $existing['slug'] ) && $existing['type'] === $type && $existing['slug'] === $slug ) {
				return new WP_Error(
					'puck_duplicate_target',
					sprintf( 'A %s repository is already mapped to "%s".', $type, $slug )
				);
			}
		}

		$existing = isset( $all[ $id ] ) && is_array( $all[ $id ] ) ? $all[ $id ] : array();

		// A partial update — the admin form deliberately does not resend the
		// stored token or webhook secret — must not erase what it does not carry.
		// Merge the incoming fields over the stored record so omitted keys keep
		// their previous value.
		$merged = array_merge( $existing, $repo );

		// Encrypt token if provided in plaintext or newly updated.
		$encrypted_token = isset( $merged['encrypted_token'] ) ? $merged['encrypted_token'] : '';
		if ( ! empty( $repo['token'] ) ) {
			$encrypted_token = Puck_Secret_Vault::encrypt( trim( $repo['token'] ) );
		}

		// Generate a random 64-char webhook secret only when none is stored yet.
		// It is a bearer credential for the unauthenticated webhook route, so it
		// is encrypted at rest exactly like a provider token. Legacy plaintext
		// records are encrypted on their next save.
		$webhook_secret = ! empty( $merged['webhook_secret'] ) ? (string) $merged['webhook_secret'] : bin2hex( random_bytes( 32 ) );
		if ( ! self::is_encrypted_payload( $webhook_secret ) ) {
			$webhook_secret = Puck_Secret_Vault::encrypt( $webhook_secret );
		}

		// Provider-specific settings are additive: an edit that only changes the
		// branch must not drop an enterprise URL, project, or region. Only the
		// keys the drivers actually consume survive: `enterprise_url` decides
		// where a bearer token is sent, so an unvalidated value here would turn a
		// saved repository into a credential-exfiltration primitive.
		$metadata = isset( $existing['metadata'] ) && is_array( $existing['metadata'] ) ? $existing['metadata'] : array();
		if ( isset( $repo['metadata'] ) && is_array( $repo['metadata'] ) ) {
			$metadata = array_merge( $metadata, $repo['metadata'] );
		}
		$metadata = $this->sanitize_metadata( $metadata );

		//
		// Revision state is split three ways because the tool was conflating facts:
		// `last_commit_sha` was written both when this install pushed and when a
		// remote commit was deployed, so "remote is ahead" and "we are out of date"
		// could produce the same stored value. Legacy records only ever had one SHA,
		// so it seeds every new field; from the next update onwards each state
		// records only its own fact.
		//
		// The stored record is consulted as well as the incoming array: callers that
		// update an existing repository do not always pass the legacy field back, and
		// seeding from the input alone would silently blank the state on the first
		// edit after upgrading.
		//
		$legacy_sha = ! empty( $merged['last_commit_sha'] ) ? sanitize_text_field( $merged['last_commit_sha'] ) : '';

		$normalized = array(
			'id'                => $id,
			'type'              => $type,
			'slug'              => $slug,
			'file'              => ! empty( $merged['file'] ) ? sanitize_text_field( $merged['file'] ) : '',
			'name'              => ! empty( $merged['name'] ) ? sanitize_text_field( $merged['name'] ) : $merged['slug'],
			'provider'          => ! empty( $merged['provider'] ) ? sanitize_key( $merged['provider'] ) : 'github',
			'repo_url'          => ! empty( $merged['repo_url'] ) ? esc_url_raw( $merged['repo_url'] ) : '',
			'owner'             => ! empty( $merged['owner'] ) ? sanitize_text_field( $merged['owner'] ) : '',
			'repo_name'         => ! empty( $merged['repo_name'] ) ? sanitize_text_field( $merged['repo_name'] ) : '',
			'branch'            => ! empty( $merged['branch'] ) ? sanitize_text_field( $merged['branch'] ) : 'main',
			'channel'           => ( isset( $merged['channel'] ) && 'release' === $merged['channel'] ) ? 'release' : 'branch',
			'encrypted_token'   => $encrypted_token,
			'webhook_secret'    => $webhook_secret,
			'auto_deploy'       => ! empty( $merged['auto_deploy'] ),
			'auto_push'         => ! empty( $merged['auto_push'] ),
			'remote_head_sha'   => ! empty( $merged['remote_head_sha'] ) ? sanitize_text_field( $merged['remote_head_sha'] ) : $legacy_sha,
			'last_pushed_sha'   => ! empty( $merged['last_pushed_sha'] ) ? sanitize_text_field( $merged['last_pushed_sha'] ) : $legacy_sha,
			'last_deployed_sha' => ! empty( $merged['last_deployed_sha'] ) ? sanitize_text_field( $merged['last_deployed_sha'] ) : $legacy_sha,
			// Deprecated: retained so older records and third-party readers keep
			// working. It is seeded once into the split fields above and never
			// written again, so new records can never re-conflate the states.
			'last_commit_sha'   => $legacy_sha,
			'last_synced_at'    => ! empty( $merged['last_synced_at'] ) ? sanitize_text_field( $merged['last_synced_at'] ) : '',
			'status'            => ! empty( $merged['status'] ) ? sanitize_key( $merged['status'] ) : 'in_sync',
			'status_message'    => ! empty( $merged['status_message'] ) ? sanitize_text_field( $merged['status_message'] ) : '',
			'metadata'          => $metadata,
		);

		$all[ $id ] = $normalized;

		$this->repositories = $all;
		$saved              = update_option( self::OPTION_REPOSITORIES, $all );

		// `update_option()` returns false when the stored value is byte-identical,
		// which is the normal result of saving an edit that changed nothing. That
		// is success, not a database failure; reporting it as one made the admin
		// UI show HTTP 500 for a no-op save.
		if ( ! $saved && get_option( self::OPTION_REPOSITORIES ) === $all ) {
			$saved = true;
		}

		// The manifest records what this install last pushed for one target. A new
		// record cannot have one, and an edit that changes the entity or its remote
		// makes the stored tree describe somewhere else — either way the row must
		// go, or the next push compares new files against a foreign baseline and
		// reports "No local file changes detected" for a repository that is empty.
		if ( $saved && ( empty( $existing ) || $this->target_identity( $existing ) !== $this->target_identity( $normalized ) ) ) {
			$this->purge_manifest( $id );
		}

		return $saved;
	}

	/**
	 * Whether a stored value already has a vault envelope.
	 *
	 * @param string $value Stored value.
	 * @return bool
	 */
	private static function is_encrypted_payload( $value ) {
		if ( ! is_string( $value ) || '' === $value ) {
			return false;
		}

		return 0 === strpos( $value, 'GCM:' ) || 0 === strpos( $value, 'CBC:' );
	}

	/**
	 * Keeps only the provider settings a driver consumes, validated.
	 *
	 * Unknown keys are dropped deliberately: any future destination-bearing
	 * setting must be added here, so a caller cannot smuggle a new URL into an
	 * existing record and receive a stored token at it.
	 *
	 * @param array $metadata Raw metadata.
	 * @return array Sanitised metadata.
	 */
	private function sanitize_metadata( array $metadata ) {
		$clean = array();

		if ( ! empty( $metadata['enterprise_url'] ) ) {
			$url   = untrailingslashit( esc_url_raw( trim( (string) $metadata['enterprise_url'] ) ) );
			$parts = wp_parse_url( $url );

			if ( is_array( $parts ) && ! empty( $parts['host'] ) && empty( $parts['user'] ) && empty( $parts['pass'] ) ) {
				$scheme = isset( $parts['scheme'] ) ? strtolower( (string) $parts['scheme'] ) : '';
				if ( in_array( $scheme, array( 'http', 'https' ), true ) ) {
					$clean['enterprise_url'] = $url;
				}
			}
		}

		if ( ! empty( $metadata['project'] ) ) {
			$clean['project'] = sanitize_text_field( (string) $metadata['project'] );
		}

		// GitLab accepts either a numeric project ID or a namespace path. It is
		// not a destination, but it must still be bounded and character-checked.
		if ( ! empty( $metadata['project_id'] ) ) {
			$project_id = sanitize_text_field( (string) $metadata['project_id'] );
			if ( 1 === preg_match( '#^[A-Za-z0-9_.\-/]{1,255}$#', $project_id ) ) {
				$clean['project_id'] = $project_id;
			}
		}

		if ( ! empty( $metadata['region'] ) ) {
			$region = sanitize_text_field( (string) $metadata['region'] );
			if ( 1 === preg_match( '/^[a-z]{2}(?:-[a-z]+)+-\d+$/', $region ) ) {
				$clean['region'] = $region;
			}
		}

		if ( ! empty( $metadata['sns_topic_arn'] ) ) {
			$arn = sanitize_text_field( (string) $metadata['sns_topic_arn'] );
			if ( 1 === preg_match( '/^arn:aws(?:-cn|-us-gov)?:sns:[a-z0-9-]+:\d{12}:[A-Za-z0-9_-]+(?:\.fifo)?$/', $arn ) ) {
				$clean['sns_topic_arn'] = $arn;
			}
		}

		return $clean;
	}

	/**
	 * Deletes a repository from registry.
	 *
	 * @param string $id Repository ID.
	 * @return bool
	 */
	public function delete( $id ) {
		$all     = $this->get_all();
		$existed = isset( $all[ $id ] );
		$saved   = false;

		if ( $existed ) {
			unset( $all[ $id ] );
			$this->repositories = $all;
			$saved              = update_option( self::OPTION_REPOSITORIES, $all );
		}

		// Purged even when no option record remains: an orphan left by an earlier
		// delete must still be clearable, and deleting an unknown ID is harmless.
		$this->purge_manifest( $id );

		return $saved;
	}

	/**
	 * Returns the fields that decide which target a manifest describes.
	 *
	 * A baseline is only meaningful for the entity directory and the remote it
	 * was pushed to; changing any of these invalidates it.
	 *
	 * @param array $repo Repository record.
	 * @return array
	 */
	private function target_identity( array $repo ) {
		$metadata = isset( $repo['metadata'] ) && is_array( $repo['metadata'] ) ? $repo['metadata'] : array();
		ksort( $metadata );

		return array(
			isset( $repo['type'] ) ? (string) $repo['type'] : '',
			isset( $repo['slug'] ) ? (string) $repo['slug'] : '',
			isset( $repo['provider'] ) ? (string) $repo['provider'] : '',
			isset( $repo['owner'] ) ? (string) $repo['owner'] : '',
			isset( $repo['repo_name'] ) ? (string) $repo['repo_name'] : '',
			isset( $repo['branch'] ) ? (string) $repo['branch'] : '',
			$metadata,
		);
	}

	/**
	 * Deletes the stored baseline manifest for a repository, when a scanner is
	 * available.
	 *
	 * @param string $id Repository ID.
	 * @return void
	 */
	private function purge_manifest( $id ) {
		if ( null !== $this->scanner ) {
			$this->scanner->delete_manifest( $id );
		}
	}

	/**
	 * Re-baselines the manifest to the tree currently on disk.
	 *
	 * The manifest records the tree this install and its remote agree on. After a
	 * deploy the local tree is the deployed revision, so without this the next
	 * push reports the whole deployed tree as local changes and commits it back.
	 *
	 * When the deployed package's file list is known, only those paths are
	 * recorded. A directory rescan alone would adopt files that were already
	 * local-only when the deploy landed as "already synced", and they would never
	 * be pushed until they changed again — the opposite of the intent.
	 *
	 * An empty result is never saved: that is the "renamed folder" accident, and a
	 * baseline of nothing would make the next push empty the remote.
	 *
	 * @param string             $id    Repository ID.
	 * @param string             $sha   Revision the tree was deployed from.
	 * @param array<int, string> $paths Package paths, when the caller knows them.
	 * @return bool True when a baseline was written.
	 */
	public function refresh_manifest( $id, $sha, array $paths = array() ) {
		if ( null === $this->scanner ) {
			return false;
		}

		$repo = $this->get( $id );
		if ( ! $repo ) {
			return false;
		}

		$dir = $this->get_entity_path( $repo );
		if ( ! is_dir( $dir ) ) {
			return false;
		}

		$tree = $this->scanner->scan_directory( $dir );

		if ( ! empty( $paths ) ) {
			$package_tree = array_intersect_key( $tree, array_flip( $paths ) );

			if ( empty( $package_tree ) ) {
				// The package list matched nothing on disk, which means it described a
				// different layout than the one installed. Falling back to the full scan
				// is the old, looser behaviour: better than leaving a stale baseline
				// that makes the next push re-commit the deployed tree, but worth an
				// audit row so the mismatch is not silent.
				Puck_Audit_Logger::log(
					$id,
					Puck_Audit_Logger::ACTION_PULL,
					Puck_Audit_Logger::STATUS_SKIPPED,
					'Manifest baseline fell back to the deployed directory: the package file list matched none of it.'
				);
			} else {
				$tree = $package_tree;
			}
		}

		if ( empty( $tree ) ) {
			return false;
		}

		if ( ! $this->scanner->save_manifest( $id, (string) $sha, $tree ) ) {
			// A write failure leaves the previous baseline in place while the tree on
			// disk has already moved. The deploy itself succeeded, so this must not
			// fail it — but the next push would then re-commit the deployed tree, and
			// silence here is exactly how that becomes invisible.
			Puck_Audit_Logger::log(
				$id,
				Puck_Audit_Logger::ACTION_PULL,
				Puck_Audit_Logger::STATUS_FAILED,
				'Manifest baseline could not be written; the next push may re-commit the tree that is already on disk.'
			);

			return false;
		}

		return true;
	}

	/**
	 * Re-baselines local state after a snapshot has been restored over the entity.
	 *
	 * A rollback puts the pre-deploy tree back on disk while the baseline still
	 * describes the revision that was just removed. Nothing else repairs that:
	 * the next push classifies the restored tree as local changes, and with
	 * `auto_push` enabled the schedule would commit a revert of the shared
	 * branch unattended.
	 *
	 * The restored tree is recorded against the revision its own `.gitcommit`
	 * stamp names, because that stamp travels inside the snapshot. A snapshot
	 * taken before the plugin ever stamped a deploy carries none, in which case
	 * the tree is still recorded so disk and baseline agree, and the record keeps
	 * the revision it had.
	 *
	 * Files that were local-only when the snapshot was taken are adopted by this
	 * scan. That is deliberate — a rollback is not a push — and the audit row
	 * says so, because the operator has to re-check the diff before pushing them.
	 *
	 * @param string $id Repository ID.
	 * @return bool True when the baseline was written.
	 */
	public function rebaseline_after_rollback( $id ) {
		$repo = $this->get( $id );
		if ( ! $repo ) {
			return false;
		}

		$stamped = $this->read_commit_stamp( $this->get_entity_path( $repo ) );
		$sha     = '' !== $stamped ? $stamped : ( isset( $repo['last_deployed_sha'] ) ? (string) $repo['last_deployed_sha'] : '' );

		$written = $this->refresh_manifest( $id, $sha );

		if ( $written && '' !== $stamped ) {
			$this->record_revisions( $id, array( 'deployed' => $stamped ) );
		}

		Puck_Audit_Logger::log(
			$id,
			Puck_Audit_Logger::ACTION_ROLLBACK,
			$written ? Puck_Audit_Logger::STATUS_SUCCESS : Puck_Audit_Logger::STATUS_FAILED,
			$written
				? ( '' !== $stamped
					? sprintf( 'Manifest re-baselined to the restored snapshot at %s; local-only files in that snapshot are treated as synced.', substr( $stamped, 0, 8 ) )
					: 'Manifest re-baselined to the restored tree; the snapshot carried no .gitcommit stamp.' )
				: 'Rollback restored the snapshot but the manifest baseline could not be written.'
		);

		return $written;
	}

	/**
	 * Reads the `.gitcommit` revision stamp from an entity directory.
	 *
	 * @param string $dir Absolute entity directory.
	 * @return string Revision, or '' when the stamp is absent or empty.
	 */
	private function read_commit_stamp( $dir ) {
		$stamp = trailingslashit( (string) $dir ) . '.gitcommit';

		if ( ! file_exists( $stamp ) ) {
			return '';
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads a local stamp file; wp_remote_get() is for remote URLs only.
		$sha = trim( (string) file_get_contents( $stamp ) );

		return $sha;
	}

	/**
	 * Returns the repositories whose stored token can no longer be opened.
	 *
	 * A payload that will not decrypt is not the same state as no payload: the
	 * ciphertext is intact and the key no longer matches it, which is what
	 * rotating the WordPress salts does. Only these records need the operator to
	 * supply the plaintext again, so listing the rest would ask for tokens that
	 * are already stored and working.
	 *
	 * Unlike `get_decrypted_token()`, this does not write an audit entry: it is
	 * called while rendering the recovery form, and a page view is not an event.
	 *
	 * @return array<string, array> Repositories keyed by ID.
	 */
	public function get_repositories_needing_token() {
		$needing = array();

		foreach ( $this->get_all() as $id => $repo ) {
			if ( empty( $repo['encrypted_token'] ) ) {
				continue;
			}

			if ( '' === Puck_Secret_Vault::decrypt( (string) $repo['encrypted_token'] ) ) {
				$needing[ $id ] = $repo;
			}
		}

		return $needing;
	}

	/**
	 * Gets the decrypted authentication token for a repository.
	 *
	 * @param array|string $repo Repository array or ID.
	 * @return string Decrypted plaintext token.
	 */
	public function get_decrypted_token( $repo ) {
		if ( is_string( $repo ) ) {
			$repo = $this->get( $repo );
		}

		if ( empty( $repo ) || ! is_array( $repo ) || empty( $repo['encrypted_token'] ) ) {
			return '';
		}

		$token = Puck_Secret_Vault::decrypt( (string) $repo['encrypted_token'] );

		//
		// A stored payload that will not decrypt is not "no credentials" — it is
		// "credentials exist but the key changed", which happens when the WordPress
		// salts in wp-config.php are rotated. Both states produce an empty string,
		// so the provider then answers with a bare 401 that tells the operator
		// nothing about the cause. Say it once per repository per hour instead of
		// on every request: the point is a diagnosable failure, not a log flood.
		//
		if ( '' === $token && isset( $repo['id'] ) ) {
			$warning_key = 'puck_decrypt_warning_' . $repo['id'];

			if ( ! get_transient( $warning_key ) ) {
				set_transient( $warning_key, 1, HOUR_IN_SECONDS );

				Puck_Audit_Logger::log(
					$repo['id'],
					Puck_Audit_Logger::ACTION_PUSH,
					Puck_Audit_Logger::STATUS_SKIPPED,
					'The stored access token could not be decrypted, so requests to this repository are unauthenticated. This happens when the WordPress salts in wp-config.php have changed. Re-enter the token for this repository, then run "wp puck test <slug>" to confirm access.'
				);
			}
		}

		return $token;
	}

	/**
	 * Returns a repository's webhook secret as plaintext.
	 *
	 * New records are stored encrypted; records written before that change are
	 * plaintext and are returned unchanged by the vault's legacy path.
	 *
	 * @param array|string $repo Repository record or ID.
	 * @return string Plaintext secret, or '' when none is stored.
	 */
	public function get_decrypted_webhook_secret( $repo ) {
		if ( is_string( $repo ) ) {
			$repo = $this->get( $repo );
		}

		if ( empty( $repo ) || ! is_array( $repo ) || empty( $repo['webhook_secret'] ) ) {
			return '';
		}

		return Puck_Secret_Vault::decrypt( (string) $repo['webhook_secret'] );
	}

	/**
	 * Updates the current sync status for a repository.
	 *
	 * Revision state is deliberately *not* set here — it is recorded through
	 * `record_revisions()`, which names which revision is being recorded. Passing
	 * a SHA to a status update is how `last_commit_sha` came to mean both "what we
	 * pushed" and "what is deployed".
	 *
	 * @param string $id Repository ID.
	 * @param string $status Status ('in_sync', 'update_available', 'ahead', 'error').
	 * @param string $message Optional status note.
	 * @return void
	 */
	public function update_status( $id, $status, $message = '' ) {
		$repo = $this->get( $id );
		if ( ! $repo ) {
			return;
		}

		$repo['status']         = sanitize_key( $status );
		$repo['status_message'] = sanitize_text_field( $message );
		$repo['last_synced_at'] = gmdate( 'c' );

		$this->save( $repo );
	}

	/**
	 * Records one or more revision states for a repository.
	 *
	 * The three SHA states are genuinely different facts and are kept apart: the
	 * remote branch head (what the provider reports), the last SHA this install
	 * pushed, and the last SHA actually deployed to disk. Only the caller knows
	 * which fact it just learned, so the key is named at every call site.
	 *
	 * The manifest hash is deliberately not tracked here: `puck_manifests` already
	 * stores one row per repository with its `manifest_hash` and file tree, and a
	 * second copy in the option would be a second source of truth.
	 *
	 * @param string $id        Repository ID.
	 * @param array  $revisions Map of state key (remote_head|pushed|deployed) to value.
	 * @return bool True when the repository was saved.
	 */
	public function record_revisions( $id, array $revisions ) {
		$repo = $this->get( $id );
		if ( ! $repo ) {
			return false;
		}

		$fields = array(
			'remote_head' => 'remote_head_sha',
			'pushed'      => 'last_pushed_sha',
			'deployed'    => 'last_deployed_sha',
		);

		foreach ( $fields as $key => $field ) {
			if ( ! isset( $revisions[ $key ] ) ) {
				continue;
			}

			$value = trim( sanitize_text_field( (string) $revisions[ $key ] ) );

			if ( '' !== $value ) {
				$repo[ $field ] = $value;
			}
		}

		$repo['last_synced_at'] = gmdate( 'c' );

		return (bool) $this->save( $repo );
	}

	/**
	 * Resolves local filesystem absolute path for a repository entity.
	 *
	 * @param array $repo Repository entity array.
	 * @return string Absolute directory path.
	 */
	public function get_entity_path( array $repo ) {
		if ( 'theme' === $repo['type'] ) {
			return trailingslashit( get_theme_root() ) . $repo['slug'];
		}
		return trailingslashit( WP_PLUGIN_DIR ) . $repo['slug'];
	}

	/**
	 * Resolves relative plugin file path (e.g. 'slug/slug.php' or 'slug/main-file.php')
	 * needed by WordPress core Plugin_Upgrader, transients, and plugins_api.
	 *
	 * @param array $repo Repository entity array.
	 * @return string Relative plugin file path from WP_PLUGIN_DIR.
	 */
	public function resolve_plugin_file( array $repo ) {
		if ( 'theme' === $repo['type'] ) {
			return '';
		}

		$slug = $repo['slug'];

		// 1. If explicitly configured and valid.
		if ( ! empty( $repo['file'] ) ) {
			$file = ltrim( $repo['file'], '/' );
			if ( false === strpos( $file, '/' ) ) {
				$file = $slug . '/' . $file;
			}
			if ( file_exists( WP_PLUGIN_DIR . '/' . $file ) ) {
				return $file;
			}
		}

		// 2. Check get_plugins() registry.
		if ( function_exists( 'get_plugins' ) ) {
			$plugins = get_plugins();
			foreach ( array_keys( $plugins ) as $plugin_file ) {
				if ( 0 === strpos( $plugin_file, $slug . '/' ) || $plugin_file === $slug . '.php' ) {
					return $plugin_file;
				}
			}
		}

		// 3. Scan directory for PHP files containing 'Plugin Name:'.
		$plugin_dir = trailingslashit( WP_PLUGIN_DIR ) . $slug;
		if ( is_dir( $plugin_dir ) ) {
			$files = glob( $plugin_dir . '/*.php' );
			if ( is_array( $files ) ) {
				foreach ( $files as $f ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a local plugin header; only the first 8KB is needed.
					$content = file_get_contents( $f, false, null, 0, 8192 );
					if ( preg_match( '/Plugin\s*Name\s*:/i', $content ) ) {
						return $slug . '/' . basename( $f );
					}
				}
			}
		}

		// 4. Default standard fallback.
		return $slug . '/' . $slug . '.php';
	}

	/**
	 * Returns list of installed plugins for UI selection and auto-detection.
	 *
	 * @return array<string, array>
	 */
	public function get_installed_plugins_list() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$plugins = get_plugins();
		$list    = array();

		foreach ( $plugins as $file => $data ) {
			$slug = dirname( $file );
			if ( '.' === $slug ) {
				$slug = basename( $file, '.php' );
			}

			$list[ $slug ] = array(
				'slug'        => $slug,
				'file'        => basename( $file ),
				'plugin_file' => $file,
				'name'        => ! empty( $data['Name'] ) ? $data['Name'] : $slug,
				'version'     => ! empty( $data['Version'] ) ? $data['Version'] : '1.0.0',
				'description' => ! empty( $data['Description'] ) ? $data['Description'] : '',
				'author'      => ! empty( $data['Author'] ) ? $data['Author'] : '',
			);
		}

		return $list;
	}

	/**
	 * Returns list of installed themes for UI selection.
	 *
	 * @return array<string, array>
	 */
	public function get_installed_themes_list() {
		$themes = function_exists( 'wp_get_themes' ) ? wp_get_themes() : array();
		$list   = array();

		foreach ( $themes as $slug => $theme_obj ) {
			$list[ $slug ] = array(
				'slug'    => $slug,
				'name'    => $theme_obj->get( 'Name' ),
				'version' => $theme_obj->get( 'Version' ),
			);
		}

		return $list;
	}
}
