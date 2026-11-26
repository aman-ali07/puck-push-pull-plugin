<?php
/**
 * AWS CodeCommit Provider Driver
 *
 * Implements Amazon Web Services CodeCommit API integration:
 * - SigV4 signed REST requests
 * - CreateCommit action
 * - Archive and Branch inspection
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
 * AWS CodeCommit driver using SigV4-signed requests.
 *
 * @package Puck_Push_Pull
 */
class Puck_Provider_AWS extends Puck_Abstract_Provider {

	/**
	 * Unique provider identifier.
	 *
	 * @return string
	 */
	public function get_id() {
		return 'aws';
	}

	/**
	 * Human-readable provider name.
	 *
	 * @return string
	 */
	public function get_name() {
		return 'AWS CodeCommit';
	}

	/**
	 * Resolves the AWS region for the repository.
	 *
	 * @param array $config Repository config.
	 * @return string
	 */
	protected function get_region( array $config ) {
		return ! empty( $config['metadata']['region'] ) ? $config['metadata']['region'] : 'us-east-1';
	}

	/**
	 * Resolves the CodeCommit endpoint host for the region.
	 *
	 * @param array $config Repository config.
	 * @return string
	 */
	protected function get_host( array $config ) {
		return 'codecommit.' . $this->get_region( $config ) . '.amazonaws.com';
	}

	/**
	 * Computes AWS SigV4 signed headers for request.
	 *
	 * @param array  $config Repository config.
	 * @param string $target X-Amz-Target action name.
	 * @param string $body JSON request body (must match the signed payload hash).
	 * @return array Signed headers.
	 */
	protected function sign_request( array $config, $target, $body ) {
		$region     = $this->get_region( $config );
		$service    = 'codecommit';
		$host       = $this->get_host( $config );
		$access_key = ! empty( $config['owner'] ) ? $config['owner'] : '';
		$secret_key = isset( $config['token'] ) ? $config['token'] : '';
		if ( empty( $secret_key ) && ! empty( $config['encrypted_token'] ) ) {
			$secret_key = Puck_Secret_Vault::decrypt( $config['encrypted_token'] );
		}

		$date_stamp   = gmdate( 'Ymd' );
		$amz_date     = gmdate( 'Ymd\THis\Z' );
		$payload_hash = hash( 'sha256', $body );

		$canonical_headers = "host:{$host}\nx-amz-date:{$amz_date}\nx-amz-target:{$target}\n";
		$signed_headers    = 'host;x-amz-date;x-amz-target';
		$canonical_request = "POST\n/\n\n{$canonical_headers}\n{$signed_headers}\n{$payload_hash}";

		$algorithm      = 'AWS4-HMAC-SHA256';
		$credential     = "{$access_key}/{$date_stamp}/{$region}/{$service}/aws4_request";
		$string_to_sign = "{$algorithm}\n{$amz_date}\n{$credential}\n" . hash( 'sha256', $canonical_request );

		// Derive signing key.
		$k_date    = hash_hmac( 'sha256', $date_stamp, 'AWS4' . $secret_key, true );
		$k_region  = hash_hmac( 'sha256', $region, $k_date, true );
		$k_service = hash_hmac( 'sha256', $service, $k_region, true );
		$k_signing = hash_hmac( 'sha256', 'aws4_request', $k_service, true );

		$signature = hash_hmac( 'sha256', $string_to_sign, $k_signing );

		return array(
			'Host'          => $host,
			'Content-Type'  => 'application/x-amz-json-1.1',
			'X-Amz-Date'    => $amz_date,
			'X-Amz-Target'  => $target,
			'Authorization' => "{$algorithm} Credential={$credential}, SignedHeaders={$signed_headers}, Signature={$signature}",
		);
	}

	/**
	 * Tests connection to repository.
	 *
	 * @param array $config Repository config.
	 * @return array Array with 'success', 'message', and optional 'repo_info'.
	 */
	public function test_connection( array $config ) {
		$target  = 'CodeCommit_20150413.GetRepository';
		$body    = wp_json_encode( array( 'repositoryName' => $config['repo_name'] ) );
		$headers = $this->sign_request( $config, $target, $body );
		$url     = 'https://' . $this->get_host( $config ) . '/';

		$response = $this->http_request( $url, $body, $headers, 'POST' );
		if ( is_wp_error( $response ) ) {
			return array(
				'success' => false,
				'message' => $response->get_error_message(),
			);
		}

		$repo_data = isset( $response['repositoryMetadata'] ) ? $response['repositoryMetadata'] : array();

		return array(
			'success'   => true,
			'message'   => sprintf( 'Connected to AWS CodeCommit repository %s.', $config['repo_name'] ),
			'repo_info' => array(
				'default_branch' => isset( $repo_data['defaultBranch'] ) ? $repo_data['defaultBranch'] : 'main',
				'private'        => true,
			),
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
		$target  = 'CodeCommit_20150413.GetBranch';
		$body    = wp_json_encode(
			array(
				'repositoryName' => $config['repo_name'],
				'branchName'     => $branch,
			)
		);
		$headers = $this->sign_request( $config, $target, $body );
		$url     = 'https://' . $this->get_host( $config ) . '/';

		$response = $this->http_request( $url, $body, $headers, 'POST' );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$branch_data = isset( $response['branch'] ) ? $response['branch'] : array();

		return array(
			'sha'       => isset( $branch_data['commitId'] ) ? $branch_data['commitId'] : '',
			'message'   => 'AWS CodeCommit commit on ' . $branch,
			'author'    => 'AWS CodeCommit',
			'timestamp' => time(),
		);
	}

	/**
	 * Fetches the branch HEAD (CodeCommit has no release objects; falls back to branch).
	 *
	 * @param array $config Repository config.
	 * @return array|WP_Error Array with 'sha', 'message', 'author', 'timestamp' or WP_Error.
	 */
	public function get_latest_release( array $config ) {
		$branch = ! empty( $config['branch'] ) ? (string) $config['branch'] : 'main';
		return $this->get_branch_commit( $config, $branch );
	}

	/**
	 * Retrieves raw file content.
	 *
	 * @param array  $config Repository config.
	 * @param string $file_path Path relative to repo root.
	 * @param string $branch Target branch.
	 * @return string|WP_Error
	 */
	public function get_file_content( array $config, string $file_path, string $branch = 'main' ) {
		$target  = 'CodeCommit_20150413.GetFile';
		$body    = wp_json_encode(
			array(
				'repositoryName'  => $config['repo_name'],
				'filePath'        => ltrim( $file_path, '/' ),
				'commitSpecifier' => $branch,
			)
		);
		$headers = $this->sign_request( $config, $target, $body );
		$url     = 'https://' . $this->get_host( $config ) . '/';

		$response = $this->http_request( $url, $body, $headers, 'POST' );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the CodeCommit GetFile API returns fileContent base64-encoded.
		return isset( $response['fileContent'] ) ? base64_decode( $response['fileContent'] ) : '';
	}

	/**
	 * Returns a package reference the update manager turns into a local ZIP.
	 *
	 * CodeCommit has no archive endpoint: the JSON API exposes `GetFolder` and
	 * `GetFile`, so the package is assembled locally and handed to WordPress
	 * through `upgrader_pre_download`. `puck-aws://` is an internal scheme, not
	 * a URL WordPress will ever request.
	 *
	 * @param array  $config Repository config.
	 * @param string $ref Branch name or release tag.
	 * @return array|WP_Error Array with 'url' and 'headers'.
	 */
	public function get_archive_package( array $config, string $ref = 'main' ) {
		if ( empty( $config['id'] ) ) {
			return new WP_Error( 'puck_aws_archive_id', 'The repository ID is required to assemble a CodeCommit package.' );
		}

		return array(
			'url'     => 'puck-aws://package?' . http_build_query(
				array(
					'id'  => $config['id'],
					'ref' => $ref,
				),
				'',
				'&',
				PHP_QUERY_RFC3986
			),
			'headers' => array(),
		);
	}

	/**
	 * Downloads a repository revision and writes it to a temporary ZIP.
	 *
	 * @param array  $config Repository config.
	 * @param string $ref    Branch, tag, or commit SHA.
	 * @return string|WP_Error Temporary ZIP path.
	 */
	public function build_local_archive( array $config, string $ref ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'puck_aws_zip_missing', 'The PHP zip extension is required to install a CodeCommit package.' );
		}

		if ( empty( $config['repo_name'] ) ) {
			return new WP_Error( 'puck_aws_archive_config', 'The CodeCommit repository name is missing.' );
		}

		$paths = $this->list_archive_files( $config, '', $ref, 0 );
		if ( is_wp_error( $paths ) ) {
			return $paths;
		}

		if ( count( $paths ) > 5000 ) {
			return new WP_Error( 'puck_aws_archive_files', 'The CodeCommit repository exceeds the 5000-file package limit.' );
		}

		if ( empty( $paths ) ) {
			return new WP_Error( 'puck_aws_archive_empty', 'The CodeCommit revision contains no files to package.' );
		}

		$tmp = wp_tempnam( 'puck-aws-' );
		if ( ! $tmp ) {
			return new WP_Error( 'puck_aws_tempfile', 'Could not create a temporary file for the CodeCommit package.' );
		}

		$zip    = new ZipArchive();
		$opened = $zip->open( $tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE );
		if ( true !== $opened ) {
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- cleaning up the temporary file this method just created.
			return new WP_Error( 'puck_aws_zip_open', 'Could not open the temporary ZIP archive.' );
		}

		$total_bytes = 0;
		$added_dirs  = array();

		foreach ( $paths as $path ) {
			$content = $this->fetch_archive_file( $config, $path, $ref );
			if ( is_wp_error( $content ) ) {
				$zip->close();
				@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- cleaning up the temporary file this method just created.
				return $content;
			}

			$total_bytes += strlen( $content );
			if ( $total_bytes > 100 * 1024 * 1024 ) {
				$zip->close();
				@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- cleaning up the temporary file this method just created.
				return new WP_Error( 'puck_aws_archive_large', 'The CodeCommit repository exceeds the 100 MB package limit.' );
			}

			// WordPress's unzip path expects directory records to exist. Adding
			// them explicitly matches the release package builder and avoids an
			// archive that extracts every file but reports a missing folder.
			$segments = explode( '/', $path );
			array_pop( $segments );
			$directory = '';
			foreach ( $segments as $segment ) {
				$directory = '' === $directory ? $segment : $directory . '/' . $segment;
				if ( ! isset( $added_dirs[ $directory ] ) ) {
					$zip->addEmptyDir( $directory );
					$added_dirs[ $directory ] = true;
				}
			}

			$zip->addFromString( $path, $content );
		}

		$zip->close();

		return $tmp;
	}

	/**
	 * Recursively lists every file path in a CodeCommit folder.
	 *
	 * @param array  $config Repository config.
	 * @param string $folder Fully-qualified folder path in the repository.
	 * @param string $ref    Branch, tag, or commit SHA.
	 * @param int    $depth  Recursion depth.
	 * @return array|WP_Error Fully-qualified file paths.
	 */
	private function list_archive_files( array $config, string $folder, string $ref, int $depth ) {
		if ( $depth > 25 ) {
			return new WP_Error( 'puck_aws_folder_depth', 'The CodeCommit repository is nested too deeply to package.' );
		}

		$paths   = array();
		$next    = '';
		$fetched = 0;

		do {
			$body = array(
				'repositoryName'  => $config['repo_name'],
				'commitSpecifier' => $ref,
			);

			if ( '' !== $folder ) {
				$body['folderPath'] = $folder;
			}
			if ( '' !== $next ) {
				$body['nextToken'] = $next;
			}

			$response = $this->codecommit_request( $config, 'CodeCommit_20150413.GetFolder', $body );
			if ( is_wp_error( $response ) ) {
				return $response;
			}

			foreach ( isset( $response['files'] ) && is_array( $response['files'] ) ? $response['files'] : array() as $file ) {
				$path = $this->archive_entry_path( $file );
				if ( '' !== $path ) {
					$paths[] = $path;
					++$fetched;
				}
			}

			foreach ( isset( $response['subFolders'] ) && is_array( $response['subFolders'] ) ? $response['subFolders'] : array() as $sub ) {
				$folder_path = $this->archive_entry_path( $sub );
				if ( '' === $folder_path ) {
					continue;
				}

				$children = $this->list_archive_files( $config, $folder_path, $ref, $depth + 1 );
				if ( is_wp_error( $children ) ) {
					return $children;
				}
				$paths = array_merge( $paths, $children );
			}

			$next = isset( $response['nextToken'] ) ? (string) $response['nextToken'] : '';
		} while ( '' !== $next );

		if ( $fetched > 5000 ) {
			return new WP_Error( 'puck_aws_archive_files', 'The CodeCommit repository exceeds the 5000-file package limit.' );
		}

		return $paths;
	}

	/**
	 * Resolves a fully-qualified repository path from a GetFolder node.
	 *
	 * CodeCommit reports `relativePath` against the queried folder, but
	 * GetFolder, GetFile, and the ZIP entry names all need the path from the
	 * repository root. `absolutePath` is that path, so it wins whenever the
	 * API supplies it.
	 *
	 * @param array $node File or subFolder record from a GetFolder response.
	 * @return string Fully-qualified path, or '' when the node has no usable path.
	 */
	private function archive_entry_path( array $node ) {
		if ( isset( $node['absolutePath'] ) && is_string( $node['absolutePath'] ) ) {
			return ltrim( $node['absolutePath'], '/' );
		}

		if ( isset( $node['relativePath'] ) && is_string( $node['relativePath'] ) ) {
			return ltrim( $node['relativePath'], '/' );
		}

		return '';
	}

	/**
	 * Fetches one file's decoded bytes from CodeCommit.
	 *
	 * @param array  $config Repository config.
	 * @param string $path   File path relative to the repository root.
	 * @param string $ref    Branch, tag, or commit SHA.
	 * @return string|WP_Error
	 */
	private function fetch_archive_file( array $config, string $path, string $ref ) {
		$response = $this->codecommit_request(
			$config,
			'CodeCommit_20150413.GetFile',
			array(
				'repositoryName'  => $config['repo_name'],
				'filePath'        => $path,
				'commitSpecifier' => $ref,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( ! isset( $response['fileContent'] ) ) {
			return new WP_Error(
				'puck_aws_file_unreadable',
				sprintf( 'CodeCommit returned no content for "%s". Files larger than 6 MB cannot be fetched through this API.', $path )
			);
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- CodeCommit returns fileContent base64-encoded.
		$content = base64_decode( (string) $response['fileContent'], true );
		if ( false === $content ) {
			return new WP_Error( 'puck_aws_file_decode', sprintf( 'Could not decode "%s" from CodeCommit.', $path ) );
		}

		return $content;
	}

	/**
	 * Sends one signed CodeCommit JSON request.
	 *
	 * @param array  $config Repository config.
	 * @param string $target X-Amz-Target action.
	 * @param array  $payload Request body.
	 * @return array|WP_Error Decoded response.
	 */
	private function codecommit_request( array $config, string $target, array $payload ) {
		$body    = wp_json_encode( $payload );
		$headers = $this->sign_request( $config, $target, $body );
		$url     = 'https://' . $this->get_host( $config ) . '/';

		return $this->http_request( $url, $body, $headers, 'POST' );
	}

	/**
	 * Confirms an SNS subscription after its signature has been verified.
	 *
	 * @param array $payload Decoded SNS `SubscriptionConfirmation` envelope.
	 * @return true|WP_Error
	 */
	public function confirm_subscription( array $payload ) {
		$url   = isset( $payload['SubscribeURL'] ) ? (string) $payload['SubscribeURL'] : '';
		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['scheme'] ) ) {
			return new WP_Error( 'puck_sns_confirm_url', 'SNS supplied no usable SubscribeURL.' );
		}

		$host = strtolower( (string) $parts['host'] );
		if ( 'https' !== strtolower( (string) $parts['scheme'] ) || 1 !== preg_match( '/^sns\.[a-z0-9-]+\.amazonaws\.com(\.cn)?$/', $host ) ) {
			return new WP_Error( 'puck_sns_confirm_host', 'SNS SubscribeURL is not an AWS SNS endpoint.' );
		}

		$response = wp_remote_get( $url, array( 'timeout' => 15 ) );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			return new WP_Error( 'puck_sns_confirm_failed', sprintf( 'SNS subscription confirmation returned HTTP %d.', $code ) );
		}

		return true;
	}

	/**
	 * Filters HTTP args for archive downloads (no-op for CodeCommit).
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
	 * Verifies an incoming SNS notification using Amazon's signature scheme.
	 *
	 * The `x-amz-sns-message-type` header only describes the envelope shape; it
	 * proves nothing about origin, so it is a routing hint and never the proof.
	 * SNS signs every message, and verification follows the AWS specification:
	 *
	 *  - the signing certificate is accepted only from an
	 *    `sns.<region>.amazonaws.com` host over HTTPS, which is what prevents an
	 *    attacker-supplied `SigningCertURL` from introducing their own key;
	 *  - the canonical string is rebuilt from the signed fields in AWS's order,
	 *    so a captured message cannot be replayed with altered contents;
	 *  - the RSA signature is checked with SHA1 or SHA256 per `SignatureVersion`;
	 *  - the `TopicArn` must equal the topic ARN configured on the repository.
	 *    Without that binding a correctly signed message from any AWS account's
	 *    topic would be accepted, so an empty secret fails closed.
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @param string          $secret Expected SNS topic ARN.
	 * @return bool
	 */
	public function verify_webhook_signature( WP_REST_Request $request, string $secret ) {
		if ( '' === $secret ) {
			return false;
		}

		$type = (string) $request->get_header( 'x-amz-sns-message-type' );
		if ( '' === $type ) {
			return false;
		}

		$payload = json_decode( (string) $request->get_body(), true );
		if ( ! is_array( $payload ) || ! isset( $payload['Type'] ) || $type !== $payload['Type'] ) {
			return false;
		}

		$canonical = $this->build_sns_canonical_string( $payload );
		if ( null === $canonical ) {
			return false;
		}

		$topic = isset( $payload['TopicArn'] ) ? (string) $payload['TopicArn'] : '';
		if ( '' === $topic || ! hash_equals( $secret, $topic ) ) {
			return false;
		}

		$cert_url = isset( $payload['SigningCertURL'] ) ? (string) $payload['SigningCertURL'] : '';
		if ( ! $this->is_sns_certificate_url( $cert_url ) ) {
			return false;
		}

		$encoded = isset( $payload['Signature'] ) ? (string) $payload['Signature'] : '';

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- SNS transmits the signature base64-encoded; this decodes payload data, it does not obfuscate code.
		$signature = '' === $encoded ? false : base64_decode( $encoded, true );
		if ( ! is_string( $signature ) || '' === $signature ) {
			return false;
		}

		$certificate = $this->get_sns_certificate( $cert_url );
		if ( '' === $certificate ) {
			return false;
		}

		$algorithm = ( isset( $payload['SignatureVersion'] ) && '2' === (string) $payload['SignatureVersion'] )
			? OPENSSL_ALGO_SHA256
			: OPENSSL_ALGO_SHA1;

		return 1 === openssl_verify( $canonical, $signature, $certificate, $algorithm );
	}

	/**
	 * Rebuilds the exact string SNS signs, in the field order AWS specifies.
	 *
	 * `Subject` is optional and only part of the string when it is present, so it
	 * is inserted conditionally rather than always.
	 *
	 * @param array $payload Decoded SNS envelope.
	 * @return string|null Canonical string, or null for an unsupported message type.
	 */
	private function build_sns_canonical_string( array $payload ) {
		$type = isset( $payload['Type'] ) ? (string) $payload['Type'] : '';

		if ( 'Notification' === $type ) {
			$fields = array( 'Message', 'MessageId' );
			if ( isset( $payload['Subject'] ) ) {
				$fields[] = 'Subject';
			}
			$fields = array_merge( $fields, array( 'Timestamp', 'TopicArn', 'Type' ) );
		} elseif ( 'SubscriptionConfirmation' === $type || 'UnsubscribeConfirmation' === $type ) {
			$fields = array( 'Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type' );
		} else {
			return null;
		}

		$canonical = '';
		foreach ( $fields as $field ) {
			if ( ! isset( $payload[ $field ] ) || ! is_scalar( $payload[ $field ] ) ) {
				return null;
			}
			$canonical .= $field . "\n" . $payload[ $field ] . "\n";
		}

		return $canonical;
	}

	/**
	 * Rejects certificate URLs that are not HTTPS AWS SNS endpoints.
	 *
	 * Without this allow-list the signature check is circular: the request would
	 * supply both the signature and the key meant to validate it.
	 *
	 * @param string $url Candidate `SigningCertURL`.
	 * @return bool
	 */
	private function is_sns_certificate_url( string $url ) {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['path'] ) ) {
			return false;
		}

		if ( ! isset( $parts['scheme'] ) || 'https' !== strtolower( (string) $parts['scheme'] ) ) {
			return false;
		}

		if ( 1 !== preg_match( '/\.pem$/i', (string) $parts['path'] ) ) {
			return false;
		}

		return 1 === preg_match( '/^sns\.[a-z0-9-]+\.amazonaws\.com(\.cn)?$/i', (string) $parts['host'] );
	}

	/**
	 * Fetches and caches the SNS signing certificate.
	 *
	 * SNS reuses the same certificate per region for hours, so it is cached to
	 * keep webhook handling off the critical path.
	 *
	 * @param string $url Allow-listed certificate URL.
	 * @return string PEM certificate, or '' when it cannot be retrieved.
	 */
	private function get_sns_certificate( string $url ) {
		$cache_key = 'puck_sns_cert_' . md5( $url );
		$cached    = get_transient( $cache_key );
		if ( is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}

		$response = $this->http_get( $url );
		if ( is_wp_error( $response ) || empty( $response['raw'] ) ) {
			return '';
		}

		$pem = (string) $response['raw'];
		if ( false === strpos( $pem, '-----BEGIN CERTIFICATE-----' ) ) {
			return '';
		}

		set_transient( $cache_key, $pem, DAY_IN_SECONDS );

		return $pem;
	}

	/**
	 * Normalizes SNS/CodeCommit webhook payload.
	 *
	 * @param array $payload Raw JSON webhook payload.
	 * @return array Array with 'ref', 'branch', 'after_sha', 'pusher_name', 'commits'.
	 */
	public function parse_webhook_payload( array $payload ) {
		// SNS wraps the CodeCommit event in a `Message` JSON string; the records
		// are not at the top level of the delivery.
		if ( isset( $payload['Message'] ) && is_string( $payload['Message'] ) ) {
			$decoded = json_decode( $payload['Message'], true );
			if ( is_array( $decoded ) ) {
				$payload = $decoded;
			}
		}

		$records = isset( $payload['Records'][0] ) ? $payload['Records'][0] : array();
		$event   = isset( $records['codecommit']['references'][0] ) ? $records['codecommit']['references'][0] : array();
		$ref     = isset( $event['ref'] ) ? $event['ref'] : '';
		$branch  = preg_replace( '#^refs/heads/#', '', $ref );
		$sha     = isset( $event['commit'] ) ? $event['commit'] : '';

		return array(
			'ref'         => $ref,
			'branch'      => $branch,
			'after_sha'   => $sha,
			'pusher_name' => 'AWS CodeCommit',
			'commits'     => array(),
		);
	}

	/**
	 * Commits files atomically via the CodeCommit CreateCommit action.
	 *
	 * @param array  $config Repository config.
	 * @param array  $files Array of changes: ['path' => string, 'content' => string, 'action' => 'update'|'create'|'delete'].
	 * @param string $message Commit message.
	 * @param string $branch Target branch.
	 * @return array|WP_Error Array with 'new_commit_sha' or WP_Error.
	 */
	public function push_commit( array $config, array $files, string $message, string $branch = 'main' ) {
		$target = 'CodeCommit_20150413.CreateCommit';

		$put_files = array();
		$del_files = array();

		foreach ( $files as $file ) {
			$action = isset( $file['action'] ) ? $file['action'] : 'update';
			$path   = ltrim( $file['path'], '/' );

			if ( 'delete' === $action ) {
				$del_files[] = array( 'filePath' => $path );
				continue;
			}

			$put_files[] = array(
				'filePath'    => $path,
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the CodeCommit CreateCommit API requires base64-encoded fileContent.
				'fileContent' => base64_encode( $file['content'] ),
				'fileMode'    => 'NORMAL',
			);
		}

		$current    = $this->get_branch_commit( $config, $branch );
		$parent_sha = ( ! is_wp_error( $current ) && ! empty( $current['sha'] ) ) ? $current['sha'] : null;

		$payload = array(
			'repositoryName' => $config['repo_name'],
			'branchName'     => $branch,
			'parentCommitId' => $parent_sha,
			'authorName'     => 'Puck Push & Pull',
			'email'          => get_option( 'admin_email' ),
			'commitMessage'  => $message,
			'putFiles'       => $put_files,
		);

		if ( ! empty( $del_files ) ) {
			$payload['deleteFiles'] = $del_files;
		}

		$body    = wp_json_encode( $payload );
		$headers = $this->sign_request( $config, $target, $body );
		$url     = 'https://' . $this->get_host( $config ) . '/';

		$response = $this->http_request( $url, $body, $headers, 'POST' );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( empty( $response['commitId'] ) ) {
			return new WP_Error(
				'puck_aws_push_unverified',
				'The CreateCommit response contained no commit ID, so the push could not be verified.'
			);
		}

		return array(
			'success'        => true,
			'new_commit_sha' => (string) $response['commitId'],
		);
	}
}
