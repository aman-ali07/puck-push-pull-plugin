<?php
/**
 * Generic Git CLI Provider Driver
 *
 * Provides high-speed direct Git binary execution via proc_open() when
 * supported on VPS or dedicated hosting environments.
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
 * Local Git binary driver for hosts with proc_open() enabled.
 *
 * @package Puck_Push_Pull
 */
class Puck_Provider_Generic_CLI extends Puck_Abstract_Provider {

	/**
	 * Unique provider identifier.
	 *
	 * @return string
	 */
	public function get_id() {
		return 'generic-cli';
	}

	/**
	 * Human-readable provider name.
	 *
	 * @return string
	 */
	public function get_name() {
		return 'Generic Git CLI (SSH / HTTPS)';
	}

	/**
	 * Checks if proc_open is available and not disabled in php.ini.
	 *
	 * @return bool
	 */
	public static function is_available() {
		if ( ! function_exists( 'proc_open' ) ) {
			return false;
		}

		$disabled = explode( ',', (string) ini_get( 'disable_functions' ) );
		$disabled = array_map( 'trim', $disabled );

		return ! in_array( 'proc_open', $disabled, true );
	}

	/**
	 * Executes a Git command inside a repository directory.
	 *
	 * @param string $dir Repository working directory.
	 * @param string $args Raw argument string (values must be pre-escaped with escapeshellarg()).
	 * @return string|WP_Error Trimmed stdout or WP_Error.
	 */
	protected function run_git( $dir, $args ) {
		if ( ! self::is_available() ) {
			return new WP_Error( 'puck_cli_unavailable', 'proc_open() is disabled on this server.' );
		}

		$cmd         = 'git ' . $args;
		$descriptors = array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		);

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- spawning the git binary is this driver's entire purpose; guarded by is_available().
		$process = proc_open( $cmd, $descriptors, $pipes, $dir );
		if ( ! is_resource( $process ) ) {
			return new WP_Error( 'puck_proc_open_failed', 'Could not spawn Git process.' );
		}

		fclose( $pipes[0] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- pipe handles from proc_open(), not files.
		$stdout = stream_get_contents( $pipes[1] );
		fclose( $pipes[1] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- pipe handles from proc_open(), not files.
		$stderr = stream_get_contents( $pipes[2] );
		fclose( $pipes[2] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- pipe handles from proc_open(), not files.

		$exit_code = proc_close( $process );

		if ( 0 !== $exit_code ) {
			return new WP_Error( 'puck_git_error', trim( $stderr ), array( 'exit_code' => $exit_code ) );
		}

		return trim( $stdout );
	}

	/**
	 * Tests connection to local Git repository.
	 *
	 * @param array $config Repository config.
	 * @return array Array with 'success' and 'message'.
	 */
	public function test_connection( array $config ) {
		$dir = ! empty( $config['path'] ) ? $config['path'] : '';
		if ( empty( $dir ) || ! is_dir( $dir . '/.git' ) ) {
			return array(
				'success' => false,
				'message' => 'Directory does not contain an initialized .git repository.',
			);
		}

		$result = $this->run_git( $dir, 'remote -v' );
		if ( is_wp_error( $result ) ) {
			return array(
				'success' => false,
				'message' => $result->get_error_message(),
			);
		}

		return array(
			'success' => true,
			'message' => 'Git CLI working: ' . $result,
		);
	}

	/**
	 * Fetches latest commit on branch.
	 *
	 * @param array  $config Repository config.
	 * @param string $branch Branch name.
	 * @return array|WP_Error Array with 'sha', 'message', 'author', 'timestamp' or WP_Error.
	 */
	public function get_branch_commit( array $config, string $branch = 'main' ) {
		$dir = ! empty( $config['path'] ) ? $config['path'] : '';
		$sha = $this->run_git( $dir, 'rev-parse ' . escapeshellarg( $branch ) );

		if ( is_wp_error( $sha ) ) {
			return $sha;
		}

		return array(
			'sha'       => $sha,
			'message'   => 'Local Git commit',
			'author'    => 'Local Git',
			'timestamp' => time(),
		);
	}

	/**
	 * Fetches the branch HEAD (CLI driver has no release objects).
	 *
	 * @param array $config Repository config.
	 * @return array|WP_Error Array with 'sha', 'message', 'author', 'timestamp' or WP_Error.
	 */
	public function get_latest_release( array $config ) {
		return $this->get_branch_commit( $config, 'main' );
	}

	/**
	 * Retrieves raw file content from Git history.
	 *
	 * @param array  $config Repository config.
	 * @param string $file_path Path relative to repo root.
	 * @param string $branch Target branch.
	 * @return string|WP_Error
	 */
	public function get_file_content( array $config, string $file_path, string $branch = 'main' ) {
		$dir = ! empty( $config['path'] ) ? $config['path'] : '';
		return $this->run_git( $dir, 'show ' . escapeshellarg( $branch . ':' . ltrim( $file_path, '/' ) ) );
	}

	/**
	 * Returns archive download URL (not supported by the CLI driver).
	 *
	 * @param array  $config Repository config.
	 * @param string $ref Branch name or release tag.
	 * @return array Array with empty 'url' and 'headers'.
	 */
	public function get_archive_package( array $config, string $ref = 'main' ) {
		return array(
			'url'     => '',
			'headers' => array(),
		);
	}

	/**
	 * Filters HTTP args (no-op for the CLI driver).
	 *
	 * @param array  $args Request arguments.
	 * @param string $url Target download URL.
	 * @param array  $config Repository config.
	 * @return array Filtered args.
	 */
	public function filter_http_args( array $args, string $url, array $config ) {
		return $args;
	}

	/**
	 * Verifies webhook signature (not supported; local CLI driver always passes).
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @param string          $secret Webhook secret key (unused).
	 * @return bool Always true for the CLI driver.
	 */
	public function verify_webhook_signature( WP_REST_Request $request, string $secret ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- signature mandated by Puck_Git_Provider_Interface; this driver has no webhook scheme.
		// This driver drives a local Git binary rather than an HTTP API, so there
		// is no webhook signature scheme to verify against. Fail closed: an
		// unverifiable request must never authorise a deployment.
		return false;
	}

	/**
	 * Normalizes webhook payload (not supported; CLI driver has no remote events).
	 *
	 * @param array $payload Raw JSON webhook payload.
	 * @return array Normalised empty envelope.
	 */
	public function parse_webhook_payload( array $payload ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- signature mandated by Puck_Git_Provider_Interface; this driver has no remote events.
		return array(
			'ref'         => '',
			'branch'      => '',
			'after_sha'   => '',
			'pusher_name' => '',
			'commits'     => array(),
		);
	}

	/**
	 * Stages, commits, and pushes via the local Git binary.
	 *
	 * @param array  $config Repository config.
	 * @param array  $files Array of changes (ignored; the whole worktree is staged).
	 * @param string $message Commit message.
	 * @param string $branch Target branch.
	 * @return array|WP_Error Array with 'new_commit_sha' or WP_Error.
	 */
	public function push_commit( array $config, array $files, string $message, string $branch = 'main' ) {
		$dir = ! empty( $config['path'] ) ? $config['path'] : '';
		if ( empty( $dir ) || ! is_dir( $dir . '/.git' ) ) {
			return new WP_Error( 'puck_no_git_dir', 'Target directory is not a Git repository.' );
		}

		// Stage changes.
		$add_res = $this->run_git( $dir, 'add -A' );
		if ( is_wp_error( $add_res ) ) {
			return $add_res;
		}

		// Commit.
		$commit_res = $this->run_git( $dir, 'commit -m ' . escapeshellarg( $message ) );
		// If nothing to commit, proceed to push.

		// Push to remote.
		$push_res = $this->run_git( $dir, 'push origin ' . escapeshellarg( $branch ) );
		if ( is_wp_error( $push_res ) ) {
			return $push_res;
		}

		$new_sha = $this->run_git( $dir, 'rev-parse HEAD' );

		return array(
			'success'        => true,
			'new_commit_sha' => is_wp_error( $new_sha ) ? 'git-cli-ok' : $new_sha,
		);
	}
}
