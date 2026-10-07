<?php
/**
 * Manifest Scanner
 *
 * Recursively scans WordPress theme and plugin directories, computes SHA-256
 * file hashes, filters ignore rules, and determines differential deltas
 * (modified, added, deleted files) against the baseline manifest.
 *
 * @package Puck_Push_Pull
 */

defined( 'ABSPATH' ) || exit;

class Puck_Manifest_Scanner {

	/**
	 * Default directory and file ignore patterns.
	 *
	 * @var array
	 */
	protected $default_ignores = array(
		'.git',
		'.svn',
		'.hg',
		'node_modules',
		'vendor',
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

		$files_map    = array();
		$custom_ignore = $this->load_gitignore( $root_dir );
		$all_ignores  = array_merge( $this->default_ignores, $custom_ignore );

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
					$files_map[ $relative_path ] = hash_file( 'sha256', $path );
				}
			}
		}

		ksort( $files_map );
		return $files_map;
	}

	/**
	 * Loads rules from .gitignore in root if present.
	 *
	 * @param string $root_dir
	 * @return array
	 */
	protected function load_gitignore( $root_dir ) {
		$gitignore_file = $root_dir . '/.gitignore';
		if ( ! file_exists( $gitignore_file ) ) {
			return array();
		}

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
	 * Saves or updates baseline manifest in database.
	 *
	 * @param string $repo_id
	 * @param string $commit_sha
	 * @param array  $files_map
	 * @return bool
	 */
	public function save_manifest( $repo_id, $commit_sha, array $files_map ) {
		global $wpdb;
		$table = $wpdb->prefix . 'puck_manifests';

		$json_tree      = wp_json_encode( $files_map );
		$manifest_hash  = hash( 'sha256', $json_tree );
		$now            = current_time( 'mysql', true );

		$query = $wpdb->prepare(
			"INSERT INTO {$table} (repo_id, commit_sha, manifest_hash, file_tree, updated_at)
			 VALUES (%s, %s, %s, %s, %s)
			 ON DUPLICATE KEY UPDATE commit_sha = VALUES(commit_sha), manifest_hash = VALUES(manifest_hash), file_tree = VALUES(file_tree), updated_at = VALUES(updated_at)",
			$repo_id,
			$commit_sha,
			$manifest_hash,
			$json_tree,
			$now
		);

		return false !== $wpdb->query( $query );
	}

	/**
	 * Loads baseline manifest from database.
	 *
	 * @param string $repo_id
	 * @return array
	 */
	public function get_manifest( $repo_id ) {
		global $wpdb;
		$table = $wpdb->prefix . 'puck_manifests';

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
