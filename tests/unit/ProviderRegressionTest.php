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
	 * Builds a repository config for the driver under test.
	 *
	 * @param string $provider Provider ID.
	 * @return array<string, mixed>
	 */
	private function config( string $provider ): array {
		return array(
			'id'              => 'plugin-demo',
			'type'            => 'plugin',
			'slug'            => 'demo',
			'provider'        => $provider,
			'owner'           => 'acme',
			'repo_name'       => 'demo-repo',
			'repo_url'        => 'https://example.test/acme/demo-repo.git',
			'branch'          => 'main',
			'token'           => 'test-token-value',
			'encrypted_token' => '',
			'project'         => 'demo-project',
			'region'          => 'us-east-1',
			'metadata'        => array( 'project' => 'demo-project', 'region' => 'us-east-1' ),
		);
	}

	/**
	 * Azure returns refs in name order, so taking the last one makes v2.0.0
	 * look newer than v10.0.0 and silently hides real releases.
	 */
	public function test_azure_selects_the_newest_version_tag(): void {
		$this->stub_transport_helpers();

		Functions\when( 'wp_remote_get' )->justReturn(
			array(
				'response' => array( 'code' => 200 ),
				'body'     => (string) json_encode(
					array(
						// Azure returns refs ordered by name, not by version.
						'value' => array(
							array( 'name' => 'refs/tags/v1.10.0' ),
							array( 'name' => 'refs/tags/v1.9.0' ),
							array( 'name' => 'refs/tags/v10.0.0' ),
							array( 'name' => 'refs/tags/v2.0.0' ),
						),
					)
				),
				'headers'  => array(),
			)
		);

		$release = ( new \Puck_Provider_Azure() )->get_latest_release( $this->config( 'azure' ) );

		$this->assertSame( 'v10.0.0', $release['tag_name'] );
	}

	/**
	 * Tags that are not versions have no meaningful ordering; keep the old
	 * deterministic choice instead of inventing one.
	 */
	public function test_azure_falls_back_to_the_last_tag_when_none_are_versions(): void {
		$this->stub_transport_helpers();

		Functions\when( 'wp_remote_get' )->justReturn(
			array(
				'response' => array( 'code' => 200 ),
				'body'     => (string) json_encode(
					array(
						'value' => array(
							array( 'name' => 'refs/tags/nightly' ),
							array( 'name' => 'refs/tags/stable' ),
						),
					)
				),
				'headers'  => array(),
			)
		);

		$release = ( new \Puck_Provider_Azure() )->get_latest_release( $this->config( 'azure' ) );

		$this->assertSame( 'stable', $release['tag_name'] );
	}

	/**
	 * Bitbucket's /src response carries no commit SHA, so the driver re-reads
	 * the branch. That read can briefly serve the previous tree; a single
	 * read-back writes a stale SHA that breaks the next push with a divergence
	 * conflict. The driver must wait for a stable answer.
	 */
	public function test_bitbucket_waits_for_a_stable_branch_head_after_push(): void {
		$this->stub_transport_helpers();
		Functions\when( 'wp_generate_password' )->justReturn( 'boundary' );
		Functions\when( 'wp_remote_request' )->justReturn(
			array(
				'response' => array( 'code' => 201 ),
				'body'     => '{}',
				'headers'  => array(),
			)
		);

		$driver = new class() extends \Puck_Provider_Bitbucket {
			/**
			 * Number of branch reads performed.
			 *
			 * @var int
			 */
			public $reads = 0;

			/**
			 * Scripted heads: stale, then two identical fresh reads.
			 *
			 * @var array<int, string>
			 */
			private $shas = array( 'stale-sha', 'fresh-sha', 'fresh-sha' );

			/**
			 * @param array  $config Repository config (unused).
			 * @param string $branch Branch name (unused).
			 * @return array
			 */
			public function get_branch_commit( array $config, string $branch = 'main' ) {
				$index = min( $this->reads++, count( $this->shas ) - 1 );

				return array(
					'sha'       => $this->shas[ $index ],
					'message'   => '',
					'author'    => '',
					'timestamp' => 0,
				);
			}

			/**
			 * No real waiting inside a unit test.
			 *
			 * @return void
			 */
			protected function pause_before_retry() {}
		};

		$result = $driver->push_commit(
			$this->config( 'bitbucket' ),
			array(
				array(
					'path'   => 'style.css',
					'content' => 'body {}',
					'action' => 'update',
				),
			),
			'commit',
			'main'
		);

		$this->assertSame( 'fresh-sha', $result['new_commit_sha'] );
		$this->assertSame( 3, $driver->reads, 'Two identical reads are needed before the head can be trusted.' );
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
