<?php
/**
 * Git Provider Service Provider Interface (SPI)
 *
 * Defines the standard contract all Git platform drivers must fulfill.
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

interface Puck_Git_Provider_Interface {

	/**
	 * Unique provider identifier (e.g. 'github', 'gitlab', 'bitbucket').
	 *
	 * @return string
	 */
	public function get_id();

	/**
	 * Human-readable provider name.
	 *
	 * @return string
	 */
	public function get_name();

	/**
	 * Tests credentials and repository access.
	 *
	 * @param array $config Repository configuration including token and repo parameters.
	 * @return array Array with 'success' (bool), 'message' (string), and optional 'scopes' or 'repo_info'.
	 */
	public function test_connection( array $config );

	/**
	 * Fetches the latest commit SHA and metadata for a branch.
	 *
	 * @param array  $config Repository configuration.
	 * @param string $branch Branch name (default 'main').
	 * @return array|WP_Error Array with 'sha', 'message', 'author', 'timestamp' or WP_Error.
	 */
	public function get_branch_commit( array $config, string $branch = 'main' );

	/**
	 * Fetches the latest semantically tagged release information.
	 *
	 * @param array $config Repository configuration.
	 * @return array|WP_Error Array with 'tag_name', 'name', 'zipball_url', 'body' or WP_Error.
	 */
	public function get_latest_release( array $config );

	/**
	 * Retrieves raw content of a specific remote file.
	 *
	 * @param array  $config Repository configuration.
	 * @param string $file_path Path relative to repo root (e.g. 'style.css').
	 * @param string $branch Target branch.
	 * @return string|WP_Error
	 */
	public function get_file_content( array $config, string $file_path, string $branch = 'main' );

	/**
	 * Returns archive download package URL and required headers.
	 *
	 * @param array  $config Repository configuration.
	 * @param string $ref Branch name or release tag.
	 * @return array|WP_Error Array with 'url' and 'headers'.
	 */
	public function get_archive_package( array $config, string $ref = 'main' );

	/**
	 * Injects authentication headers into outgoing HTTP download requests.
	 *
	 * @param array  $args Request arguments.
	 * @param string $url Target download URL.
	 * @param array  $config Repository configuration.
	 * @return array Filtered args.
	 */
	public function filter_http_args( array $args, string $url, array $config );

	/**
	 * Cryptographically verifies an incoming Webhook request.
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @param string          $secret Webhook secret key.
	 * @return bool
	 */
	public function verify_webhook_signature( WP_REST_Request $request, string $secret );

	/**
	 * Normalizes webhook payload into standard branch, commit SHA, and author data.
	 *
	 * @param array $payload Raw JSON webhook payload.
	 * @return array Array with 'ref', 'branch', 'after_sha', 'pusher_name', 'commits'.
	 */
	public function parse_webhook_payload( array $payload );

	/**
	 * Commits and pushes one or more files to a remote branch.
	 *
	 * @param array  $config Repository configuration.
	 * @param array  $files Array of changes: ['path' => string, 'content' => string, 'action' => 'update'|'create'|'delete'].
	 * @param string $message Commit message.
	 * @param string $branch Target branch.
	 * @return array|WP_Error Array with 'new_commit_sha' or WP_Error.
	 */
	public function push_commit( array $config, array $files, string $message, string $branch = 'main' );
}
