<?php
/**
 * Manifest Scanner
 *
 * Recursively scans WordPress theme and plugin directories, computes SHA-256
 * file hashes, filters ignore rules, and determines differential deltas
 * (modified, added, deleted files) against the baseline manifest.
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
 * Scans entity folders against the stored SHA-256 manifest baseline and
 * computes the local↔remote delta.
 *
 * @package Puck_Push_Pull
 */
class Puck_Manifest_Scanner {

	/**
	 * Default directory and file ignore patterns.
	 *
	 * `node_modules` is a build-time artefact that no WordPress install needs at
	 * runtime, but `vendor/` deliberately is *not* listed: a plugin or theme that
	 * ships Composer dependencies requires its autoloader in the repository, and
	 * silently omitting it produces a repository that deploys a broken entity.
	 * Operators who keep dependencies out of the repository can say so in their
	 * own `.gitignore`, where the exclusion is explicit and visible.
	 *
	 * @var array
	 */
	protected $default_ignores = array(
		'.git',
		'.svn',
		'.hg',
		'node_modules',
		'.DS_Store',
		'Thumbs.db',
		'.gitcommit',
		'.gitsync-manifest.json',
		'.puck-manifest.json',
		'*.log',
		'*.tmp',
	);

	/**
	 * Scans directory and returns map of relative paths to SHA-256 hashes.
	 *
	 * @param string $root_dir Absolute path to target directory.
	 * @return array<string, string> Array with 'relative/path' => 'sha256'
	 */
	public function scan_directory( $root_dir ) {
		$root_dir = untrailingslashit( wp_normalize_path( $root_dir ) );
		if ( ! is_dir( $root_dir ) ) {
			return array();
		}

		$files_map     = array();
		$custom_ignore = $this->load_gitignore( $root_dir );
		$all_ignores   = array_merge( $this->default_ignores, $custom_ignore );

		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $root_dir, RecursiveDirectoryIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::SELF_FIRST
		);

		foreach ( $iterator as $item ) {
			$path          = wp_normalize_path( $item->getPathname() );
			$relative_path = ltrim( substr( $path, strlen( $root_dir ) ), '/' );

			// Check ignore patterns.
			if ( $this->is_ignored( $relative_path, $all_ignores ) ) {
				continue;
			}

			if ( $item->isFile() ) {
				// Avoid hashing files larger than 15MB in standard scan to avoid memory spikes.
				if ( $item->getSize() > 15 * 1024 * 1024 ) {
					$files_map[ $relative_path ] = 'LARGE_FILE:' . $item->getSize();
				} else {
					$hash                        = hash_file( 'sha256', $path );
					$files_map[ $relative_path ] = false !== $hash ? $hash : 'HASH_ERROR';
				}
			}
		}

		ksort( $files_map );
		return $files_map;
	}

	/**
	 * Loads rules from .gitignore in root if present.
	 *
	 * @param string $root_dir Absolute path to target directory.
	 * @return array
	 */
	protected function load_gitignore( $root_dir ) {
		$gitignore_file = $root_dir . '/.gitignore';
		if ( ! file_exists( $gitignore_file ) ) {
			return array();
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file -- reads a local .gitignore file; wp_remote_get() is for remote URLs only.
		$lines = file( $gitignore_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
		if ( ! is_array( $lines ) ) {
			return array();
		}

		$rules = array();
		foreach ( $lines as $line ) {
			$line = trim( $line );
			if ( '' === $line || 0 === strpos( $line, '#' ) ) {
				continue;
			}
			$rules[] = $line;
		}

		return $rules;
	}

	/**
	 * Tests if path matches ignore patterns.
	 *
	 * @param string $path Relative path.
	 * @param array  $patterns Ignore patterns.
	 * @return bool
	 */
	public function is_ignored( $path, array $patterns ) {
		// The per-entity sync config travels with the entity and is pushed by the
		// dedicated config operation. An entity's own `.gitignore` (or a broad
		// `*.json` rule) must not be able to hide it: the baseline would omit the
		// file and every config push would then report "no changes" forever.
		if ( Puck_Entity_Config::FILE_NAME === $path ) {
			return false;
		}

		$parts = explode( '/', $path );

		foreach ( $patterns as $pattern ) {
			$pattern = trim( $pattern, '/' );

			// Direct directory component match.
			foreach ( $parts as $part ) {
				if ( fnmatch( $pattern, $part, FNM_PATHNAME ) ) {
					return true;
				}
			}

			// Full path match.
			if ( fnmatch( $pattern, $path, FNM_PATHNAME ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Calculates differential delta between current local tree and baseline manifest.
	 *
	 * @param array $current_tree Local files map.
	 * @param array $baseline_tree Baseline manifest map.
	 * @return array Array with 'modified', 'added', 'deleted', 'total_changes'
	 */
	public function calculate_delta( array $current_tree, array $baseline_tree ) {
		$modified = array();
		$added    = array();
		$deleted  = array();

		// Check additions and modifications.
		foreach ( $current_tree as $path => $hash ) {
			if ( ! isset( $baseline_tree[ $path ] ) ) {
				$added[] = $path;
			} elseif ( $baseline_tree[ $path ] !== $hash ) {
				$modified[] = $path;
			}
		}

		// Check deletions.
		foreach ( $baseline_tree as $path => $hash ) {
			if ( ! isset( $current_tree[ $path ] ) ) {
				$deleted[] = $path;
			}
		}

		return array(
			'modified'      => $modified,
			'added'         => $added,
			'deleted'       => $deleted,
			'total_changes' => count( $modified ) + count( $added ) + count( $deleted ),
		);
	}

	/**
	 * Returns the subset of paths whose manifest entry exceeded the hashing
	 * threshold.
	 *
	 * Oversized files are recorded as `LARGE_FILE:<size>` rather than hashed,
	 * and the push path must never read them into memory.
	 *
	 * @param array $tree  Current manifest tree.
	 * @param array $paths Paths to check.
	 * @return array Oversized paths.
	 */
	public function find_oversized_files( array $tree, array $paths ) {
		$oversized = array();

		foreach ( $paths as $path ) {
			if ( isset( $tree[ $path ] ) && 0 === strpos( (string) $tree[ $path ], 'LARGE_FILE:' ) ) {
				$oversized[] = $path;
			}
		}

		return $oversized;
	}

	/**
	 * Saves or updates baseline manifest in database.
	 *
	 * @param string $repo_id    Repository ID.
	 * @param string $commit_sha Commit SHA recorded alongside the tree.
	 * @param array  $files_map  Map of relative paths to SHA-256 hashes.
	 * @return bool
	 */
	public function save_manifest( $repo_id, $commit_sha, array $files_map ) {
		global $wpdb;
		$table = $wpdb->prefix . 'puck_manifests';

		$json_tree     = (string) wp_json_encode( $files_map );
		$manifest_hash = hash( 'sha256', $json_tree );
		$now           = current_time( 'mysql', true );

		$query = $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is derived from $wpdb->prefix and cannot be a placeholder.
			"INSERT INTO {$table} (repo_id, commit_sha, manifest_hash, file_tree, updated_at)
			 VALUES (%s, %s, %s, %s, %s)
			 ON DUPLICATE KEY UPDATE commit_sha = VALUES(commit_sha), manifest_hash = VALUES(manifest_hash), file_tree = VALUES(file_tree), updated_at = VALUES(updated_at)",
			$repo_id,
			$commit_sha,
			$manifest_hash,
			$json_tree,
			$now
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- upsert into the plugin's own table; prepared statement, values fully escaped by $wpdb->prepare().
		return false !== $wpdb->query( $query );
	}

	/**
	 * Deletes the baseline manifest for a repository.
	 *
	 * The manifest is derived state: it records what this install last pushed for
	 * one target. It must disappear with the repository, or a later repository
	 * reusing the same ID inherits a tree it never pushed and every push reports
	 * "No local file changes detected" against an empty remote.
	 *
	 * @param string $repo_id Repository ID.
	 * @return bool True when the row is gone or never existed.
	 */
	public function delete_manifest( $repo_id ) {
		global $wpdb;
		$table = $wpdb->prefix . 'puck_manifests';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- deletes a row from the plugin's own table; the table name is derived from $wpdb->prefix and cannot be a placeholder.
		return false !== $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE repo_id = %s", $repo_id ) );
	}

	/**
	 * Loads baseline manifest from database.
	 *
	 * @param string $repo_id Repository ID.
	 * @return array Map of relative paths to SHA-256 hashes (empty when no manifest).
	 */
	public function get_manifest( $repo_id ) {
		global $wpdb;
		$table = $wpdb->prefix . 'puck_manifests';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- reads the plugin's own manifest cache table; manifest freshness is enforced by the SHA check, not the cache.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT file_tree FROM {$table} WHERE repo_id = %s", $repo_id ), ARRAY_A );
		if ( ! empty( $row['file_tree'] ) ) {
			$data = json_decode( $row['file_tree'], true );
			if ( is_array( $data ) ) {
				return $data;
			}
		}

		return array();
	}
}
