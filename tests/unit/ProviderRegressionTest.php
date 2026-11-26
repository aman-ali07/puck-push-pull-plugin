<?php
/**
 * Provider regressions that only surface with realistic API payloads.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Unit;

use Brain\Monkey\Functions;
use Puck\Tests\TestCase;

/**
 * Pins provider behaviour that happy-path mocks previously hid.
 */
final class ProviderRegressionTest extends TestCase {

	/**
	 * Stubs the WordPress helpers shared by every HTTP driver.
	 *
	 * @return void
	 */
	private function stub_transport_helpers(): void {
		Functions\when( 'wp_json_encode' )->alias(
			static function ( $data, $flags = 0 ) {
				return json_encode( $data, $flags );
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias(
			static function ( $response ) {
				return isset( $response['response']['code'] ) ? (int) $response['response']['code'] : 0;
			}
		);
		Functions\when( 'wp_remote_retrieve_body' )->alias(
			static function ( $response ) {
				return isset( $response['body'] ) ? (string) $response['body'] : '';
			}
		);
		Functions\when( 'wp_remote_retrieve_headers' )->alias(
			static function ( $response ) {
				return isset( $response['headers'] ) ? (array) $response['headers'] : array();
			}
		);
		Functions\when( 'home_url' )->justReturn( 'https://example.test' );
		Functions\when( 'set_transient' )->justReturn( true );
	}

	/**
	 * A CodeCommit folder tree must be walked and packaged by fully-qualified
	 * repository path. CodeCommit returns both a folder-relative path and an
	 * absolute path; GetFolder/GetFile and ZIP entry names need the latter.
	 */
	public function test_aws_archive_keeps_absolute_paths_for_entries_and_recursion(): void {
		$this->stub_transport_helpers();

		// Keyed by folderPath. A root request omits folderPath entirely.
		$folders = array(
			''        => array(
				'files'      => array(
					array(
						'relativePath' => 'readme.txt',
						'absolutePath' => 'readme.txt',
					),
				),
				'subFolders' => array(
					array(
						'relativePath' => 'inc',
						'absolutePath' => 'inc',
					),
				),
			),
			'inc'     => array(
				'files'      => array(),
				'subFolders' => array(
					array(
						'relativePath' => 'lib',
						'absolutePath' => 'inc/lib',
					),
				),
			),
			'inc/lib' => array(
				'files'      => array(
					array(
						'relativePath' => 'foo.php',
						'absolutePath' => 'inc/lib/foo.php',
					),
				),
				'subFolders' => array(),
			),
		);

		$folder_queries = array();
		$file_queries   = array();

		Functions\when( 'wp_remote_request' )->alias(
			static function ( $url, $args ) use ( $folders, &$folder_queries, &$file_queries ) {
				$body   = json_decode( (string) $args['body'], true );
				$target = isset( $args['headers']['X-Amz-Target'] ) ? (string) $args['headers']['X-Amz-Target'] : '';
				$body   = is_array( $body ) ? $body : array();

				if ( 'CodeCommit_20150413.GetFolder' === $target ) {
					$folder           = isset( $body['folderPath'] ) ? (string) $body['folderPath'] : '';
					$folder_queries[] = $folder;
					$payload          = isset( $folders[ $folder ] ) ? $folders[ $folder ] : array( 'files' => array(), 'subFolders' => array() );

					return array(
						'response' => array( 'code' => 200 ),
						'body'     => json_encode( $payload ),
						'headers'  => array(),
					);
				}

				if ( 'CodeCommit_20150413.GetFile' === $target ) {
					$path           = isset( $body['filePath'] ) ? (string) $body['filePath'] : '';
					$file_queries[] = $path;

					return array(
						'response' => array( 'code' => 200 ),
						'body'     => json_encode( array( 'fileContent' => base64_encode( 'content:' . $path ) ) ),
						'headers'  => array(),
					);
				}

				return array(
					'response' => array( 'code' => 400 ),
					'body'     => '{}',
					'headers'  => array(),
				);
			}
		);

		$tmp = tempnam( sys_get_temp_dir(), 'puck-aws-regression-' );
		Functions\when( 'wp_tempnam' )->justReturn( $tmp );

		$config = array(
			'id'        => 'repo-1',
			'repo_name' => 'demo-repo',
			'owner'     => 'access-key-id',
			'token'     => 'secret-access-key',
			'metadata'  => array( 'region' => 'us-east-1' ),
		);

		$archive = ( new \Puck_Provider_AWS() )->build_local_archive( $config, 'main' );
		$this->assertIsString( $archive, 'The archive must build from a scripted CodeCommit tree.' );

		$zip   = new \ZipArchive();
		$open  = $zip->open( $archive );
		$names = array();
		if ( true === $open ) {
			for ( $i = 0; $i < $zip->numFiles; $i++ ) {
				$names[] = (string) $zip->getNameIndex( $i );
			}
			$zip->close();
		}
		unlink( $archive );

		$this->assertTrue( true === $open, 'The generated package must be a readable ZIP.' );
		$this->assertContains( 'readme.txt', $names );
		$this->assertContains( 'inc/lib/foo.php', $names, 'ZIP entries must use the fully-qualified repository path.' );
		$this->assertNotContains( 'foo.php', $names, 'A folder-relative name loses its directory and is wrong.' );
		$this->assertContains( 'inc/lib/foo.php', $file_queries, 'GetFile must be called with the fully-qualified path.' );
		$this->assertContains( 'inc/lib', $folder_queries, 'Recursion must query the subfolder by its absolute path.' );
		$this->assertNotContains( 'lib', $folder_queries, 'Recursing with a folder-relative path queries the wrong folder.' );
	}

	/**
	 * When the last applied operation is a delete whose response has no commit
	 * SHA, the driver must re-read the branch head. Otherwise the pre-delete
	 * commit ID is stamped as the push result and later pushes diverge.
	 */
	public function test_gitea_push_rereads_branch_after_delete_without_sha(): void {
		$this->stub_transport_helpers();

		$get_urls = array();
		Functions\when( 'wp_remote_get' )->alias(
			static function ( $url, $args ) use ( &$get_urls ) {
				$get_urls[] = (string) $url;

				$payload = false !== strpos( (string) $url, '/branches/' )
					? array( 'commit' => array( 'id' => 'post-delete-sha' ) )
					: array( 'sha' => 'blob-sha-' . md5( (string) $url ) );

				return array(
					'response' => array( 'code' => 200 ),
					'body'     => json_encode( $payload ),
					'headers'  => array(),
				);
			}
		);

		$methods = array();
		Functions\when( 'wp_remote_request' )->alias(
			static function ( $url, $args ) use ( &$methods ) {
				$method   = isset( $args['method'] ) ? (string) $args['method'] : 'POST';
				$methods[] = $method;

				$payload = 'DELETE' === $method
					? array()
					: array( 'commit' => array( 'sha' => 'update-commit-sha' ) );

				return array(
					'response' => array( 'code' => 200 ),
					'body'     => json_encode( $payload ),
					'headers'  => array(),
				);
			}
		);

		$config = array(
			'owner'           => 'acme',
			'repo_name'       => 'demo-repo',
			'token'           => 'test-token',
			'encrypted_token' => '',
			'metadata'        => array(),
		);

		$files = array(
			array(
				'path'    => 'style.css',
				'content' => 'body { }',
				'action'  => 'update',
			),
			array(
				'path'    => 'old.css',
				'content' => '',
				'action'  => 'delete',
			),
		);

		$result = ( new \Puck_Provider_Gitea() )->push_commit( $config, $files, 'test commit', 'main' );

		$this->assertIsArray( $result );
		$this->assertSame( 'post-delete-sha', $result['new_commit_sha'], 'The returned SHA must describe the final remote state.' );
		$this->assertContains( 'DELETE', $methods, 'The scripted delete must actually have been applied.' );
		$this->assertNotEmpty(
			array_filter(
				$get_urls,
				static function ( $url ) {
					return false !== strpos( $url, '/branches/main' );
				}
			),
			'The driver must re-read the branch head after a delete without a SHA.'
		);
	}
}
