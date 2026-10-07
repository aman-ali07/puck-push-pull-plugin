<?php
/**
 * Generic Git CLI Provider Driver
 *
 * Provides high-speed direct Git binary execution via proc_open() when
 * supported on VPS or dedicated hosting environments.
 *
 * @package Puck_Push_Pull
 */

defined( 'ABSPATH' ) || exit;

class Puck_Provider_Generic_CLI extends Puck_Abstract_Provider {

	public function get_id() {
		return 'generic-cli';
	}

	public function get_name() {
		return 'Generic Git CLI (SSH / HTTPS)';
	}

	/**
	 * Checks if proc_open is available and not disabled in php.ini.
	 */
	public static function is_available() {
		if ( ! function_exists( 'proc_open' ) ) {
			return false;
		}

		$disabled = explode( ',', ini_get( 'disable_functions' ) );
		$disabled = array_map( 'trim', $disabled );

		return ! in_array( 'proc_open', $disabled, true );
	}

	/**
	 * Executes a Git command inside a repository directory.
	 */
	protected function run_git( $dir, $args ) {
		if ( ! self::is_available() ) {
			return new WP_Error( 'puck_cli_unavailable', 'proc_open() is disabled on this server.' );
		}

		$cmd = 'git ' . $args;
		$descriptors = array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		);

		$process = proc_open( $cmd, $descriptors, $pipes, $dir );
		if ( ! is_resource( $process ) ) {
			return new WP_Error( 'puck_proc_open_failed', 'Could not spawn Git process.' );
		}

		fclose( $pipes[0] );
		$stdout = stream_get_contents( $pipes[1] );
		fclose( $pipes[1] );
		$stderr = stream_get_contents( $pipes[2] );
		fclose( $pipes[2] );

		$exit_code = proc_close( $process );

		if ( 0 !== $exit_code ) {
			return new WP_Error( 'puck_git_error', trim( $stderr ), array( 'exit_code' => $exit_code ) );
		}

		return trim( $stdout );
	}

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

	public function get_latest_release( array $config ) {
		return $this->get_branch_commit( $config, 'main' );
	}

	public function get_file_content( array $config, string $file_path, string $branch = 'main' ) {
		$dir = ! empty( $config['path'] ) ? $config['path'] : '';
		return $this->run_git( $dir, 'show ' . escapeshellarg( $branch . ':' . ltrim( $file_path, '/' ) ) );
	}

	public function get_archive_package( array $config, string $ref = 'main' ) {
		return array( 'url' => '', 'headers' => array() );
	}

	public function filter_http_args( array $args, string $url, array $config ) {
		return $args;
	}

	public function verify_webhook_signature( WP_REST_Request $request, string $secret ) {
		return true;
	}

	public function parse_webhook_payload( array $payload ) {
		return array();
	}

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
