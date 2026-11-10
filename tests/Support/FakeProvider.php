<?php
/**
 * Provider double for push-manager tests.
 *
 * Records every `push_commit()` call so a test can assert how a change set was
 * split, and can fail a chosen call so the partial-push path is reachable
 * without a live remote.
 *
 * This file is part of Puck Push & Pull.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Support;

use WP_Error;

/**
 * Stand-in provider that never performs HTTP.
 *
 * @package Puck_Push_Pull
 */
class FakeProvider implements \Puck_Git_Provider_Interface {

	/**
	 * Calls made to push_commit().
	 *
	 * @var array<int, array{files: array, message: string, branch: string}>
	 */
	public $pushes = array();

	/**
	 * 1-based call number that must fail, or 0 for none.
	 *
	 * @var int
	 */
	public $fail_on_call = 0;

	/**
	 * Message used for the injected failure.
	 *
	 * @var string
	 */
	public $failure_message = 'Remote rejected the commit.';

	/**
	 * Unique provider identifier.
	 *
	 * @return string
	 */
	public function get_id() {
		return 'github';
	}

	/**
	 * Human-readable provider name.
	 *
	 * @return string
	 */
	public function get_name() {
		return 'Fake';
	}

	/**
	 * Tests credentials and repository access.
	 *
	 * @param array $config Repository configuration.
	 * @return array
	 */
	public function test_connection( array $config ) {
		return array(
			'success' => true,
			'message' => 'ok',
		);
	}

	/**
	 * Fetches the latest commit SHA for a branch.
	 *
	 * @param array  $config Repository configuration.
	 * @param string $branch Branch name.
	 * @return array
	 */
	public function get_branch_commit( array $config, string $branch = 'main' ) {
		return array( 'sha' => 'base-sha' );
	}

	/**
	 * Fetches the latest tagged release.
	 *
	 * @param array $config Repository configuration.
	 * @return array
	 */
	public function get_latest_release( array $config ) {
		return array();
	}

	/**
	 * Retrieves raw content of a remote file.
	 *
	 * @param array  $config    Repository configuration.
	 * @param string $file_path Path relative to the repository root.
	 * @param string $branch    Target branch.
	 * @return string
	 */
	public function get_file_content( array $config, string $file_path, string $branch = 'main' ) {
		return '';
	}

	/**
	 * Returns the archive package URL.
	 *
	 * @param array  $config Repository configuration.
	 * @param string $ref    Branch or tag.
	 * @return array
	 */
	public function get_archive_package( array $config, string $ref = 'main' ) {
		return array(
			'url'     => 'https://example.test/archive.zip',
			'headers' => array(),
		);
	}

	/**
	 * Injects authentication headers into download requests.
	 *
	 * @param array  $args   Request arguments.
	 * @param string $url    Target URL.
	 * @param array  $config Repository configuration.
	 * @return array
	 */
	public function filter_http_args( array $args, string $url, array $config ) {
		return $args;
	}

	/**
	 * Verifies a webhook signature.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @param string           $secret  Webhook secret.
	 * @return bool
	 */
	public function verify_webhook_signature( \WP_REST_Request $request, string $secret ) {
		return true;
	}

	/**
	 * Normalizes a webhook payload.
	 *
	 * @param array $payload Raw payload.
	 * @return array
	 */
	public function parse_webhook_payload( array $payload ) {
		return array();
	}

	/**
	 * Records the commit and returns a synthetic SHA, or fails on request.
	 *
	 * @param array  $config  Repository configuration.
	 * @param array  $files   Change payload for this commit.
	 * @param string $message Commit message.
	 * @param string $branch  Target branch.
	 * @return array|WP_Error
	 */
	public function push_commit( array $config, array $files, string $message, string $branch = 'main' ) {
		$this->pushes[] = array(
			'files'   => $files,
			'message' => $message,
			'branch'  => $branch,
		);

		if ( $this->fail_on_call > 0 && count( $this->pushes ) === $this->fail_on_call ) {
			return new WP_Error( 'puck_provider_rejected', $this->failure_message );
		}

		return array( 'new_commit_sha' => 'sha-' . count( $this->pushes ) );
	}
}
