<?php
/**
 * Provider HTTP contract tests.
 *
 * Covers the transport layer every HTTP driver shares: request construction,
 * response normalisation, error mapping, auth injection, and SSL policy. The
 * `wp_remote_*` transport is mocked, so this proves what Puck sends and how it
 * interprets replies — not that a live provider accepts them.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use Puck\Tests\TestCase;

/**
 * Pins the shared HTTP behaviour of the provider drivers.
 */
final class ProviderHttpContractTest extends TestCase {

	/**
	 * Drivers that talk to a remote HTTP API.
	 *
	 * @return array<string, array{0: class-string, 1: string}>
	 */
	public static function http_drivers(): array {
		return array(
			'github'    => array( \Puck_Provider_GitHub::class, 'github' ),
			'gitlab'    => array( \Puck_Provider_GitLab::class, 'gitlab' ),
			'bitbucket' => array( \Puck_Provider_Bitbucket::class, 'bitbucket' ),
			'gitea'     => array( \Puck_Provider_Gitea::class, 'gitea' ),
			'codeberg'  => array( \Puck_Provider_Codeberg::class, 'codeberg' ),
			'azure'     => array( \Puck_Provider_Azure::class, 'azure' ),
			'aws'       => array( \Puck_Provider_AWS::class, 'aws' ),
		);
	}

	/**
	 * Builds a repository config with every key any driver might read.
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
			'path'            => '',
			'region'          => 'us-east-1',
			'metadata'        => array(
				'project' => 'demo-project',
				'region'  => 'us-east-1',
			),
		);
	}

	/**
	 * Stubs the WordPress HTTP transport and its helpers.
	 *
	 * @param int                  $code    Response status code.
	 * @param string               $body    Raw response body.
	 * @param array<string, mixed> $headers Response headers.
	 * @return void
	 */
	private function stub_transport( int $code, string $body, array $headers = array() ): void {
		$response = array(
			'response' => array( 'code' => $code ),
			'body'     => $body,
			'headers'  => $headers,
		);

		Functions\when( 'wp_remote_get' )->justReturn( $response );
		Functions\when( 'wp_remote_request' )->justReturn( $response );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( $code );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( $body );
		Functions\when( 'wp_remote_retrieve_headers' )->justReturn( $headers );
		Functions\when( 'home_url' )->justReturn( 'https://example.test' );
		Functions\when( 'wp_json_encode' )->alias(
			static function ( $data, $flags = 0 ) {
				return json_encode( $data, $flags );
			}
		);
		Functions\when( 'set_transient' )->justReturn( true );
	}

	/**
	 * A rejected request must surface as `success => false` carrying the
	 * provider's own message — never as an exception or a silent pass.
	 *
	 * @param class-string $class    Driver class.
	 * @param string       $provider Provider ID.
	 */
	#[DataProvider( 'http_drivers' )]
	public function test_unauthorised_response_fails_connection( string $class, string $provider ): void {
		$this->stub_transport( 401, '{"message":"Bad credentials"}' );

		$result = ( new $class() )->test_connection( $this->config( $provider ) );

		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'success', $result );
		$this->assertArrayHasKey( 'message', $result );
		$this->assertFalse( $result['success'], 'An HTTP 401 must never report a successful connection.' );
		$this->assertSame( 'Bad credentials', $result['message'], 'The provider error message must reach the caller.' );
	}

	/**
	 * A 2xx response is treated as success.
	 */
	public function test_success_response_reports_connected(): void {
		$this->stub_transport( 200, '{"default_branch":"main","private":true,"description":"Demo"}' );

		$result = ( new \Puck_Provider_GitHub() )->test_connection( $this->config( 'github' ) );

		$this->assertTrue( $result['success'] );
		$this->assertSame( 'main', $result['repo_info']['default_branch'] );
		$this->assertTrue( $result['repo_info']['private'] );
	}

	/**
	 * A 2xx with a non-JSON body must degrade to `array( 'raw' => body )`
	 * instead of erroring, so a proxy or HTML error page cannot crash a sync.
	 */
	public function test_non_json_success_body_degrades_to_raw(): void {
		$this->stub_transport( 200, '<html>gateway</html>' );

		$result = ( new \Puck_Provider_GitHub() )->test_connection( $this->config( 'github' ) );

		$this->assertTrue( $result['success'] );
		$this->assertSame( 'main', $result['repo_info']['default_branch'], 'Missing keys must fall back to defaults.' );
	}

	/**
	 * Auth headers must be injected for API calls and withheld from the
	 * `codeload.github.com` CDN, which rejects a forwarded Authorization header.
	 */
	public function test_github_filter_http_args_injects_token_only_for_api_calls(): void {
		$driver = new \Puck_Provider_GitHub();
		$config = $this->config( 'github' );

		$api = $driver->filter_http_args( array( 'headers' => array() ), 'https://api.github.com/repos/acme/demo-repo', $config );
		$this->assertSame( 'Bearer test-token-value', $api['headers']['Authorization'] );

		$cdn = $driver->filter_http_args( array( 'headers' => array() ), 'https://codeload.github.com/acme/demo-repo/zip/main', $config );
		$this->assertArrayNotHasKey( 'Authorization', $cdn['headers'], 'The CDN must not receive the API token.' );
	}

	/**
	 * `filter_http_args()` runs on *every* HTTP request through the
	 * `http_request_args` hook, including the drivers' own calls. Overwriting the
	 * caller's `Accept` turned `get_file_content()` (which asks for the raw media
	 * type) into a JSON metadata read whose body the driver then discarded, so
	 * every read returned an empty string as soon as one repository was
	 * registered.
	 */
	public function test_github_filter_http_args_preserves_the_callers_accept_header(): void {
		$driver = new \Puck_Provider_GitHub();
		$config = $this->config( 'github' );

		$args = $driver->filter_http_args(
			array( 'headers' => array( 'Accept' => 'application/vnd.github.v3.raw' ) ),
			'https://api.github.com/repos/acme/demo-repo/contents/style.css?ref=main',
			$config
		);

		$this->assertSame( 'application/vnd.github.v3.raw', $args['headers']['Accept'] );
		$this->assertSame( 'Bearer test-token-value', $args['headers']['Authorization'] );
	}

	/**
	 * With several repositories on one host, the token of the last one iterated
	 * used to be attached to every request on that host, so a private package
	 * download could authenticate as the wrong repository.
	 */
	public function test_github_filter_http_args_does_not_authenticate_another_repository(): void {
		$driver = new \Puck_Provider_GitHub();

		$args = $driver->filter_http_args(
			array( 'headers' => array() ),
			'https://api.github.com/repos/someone-else/other-repo/zipball/main',
			$this->config( 'github' )
		);

		$this->assertArrayNotHasKey( 'Authorization', $args['headers'] );
	}

	public function test_gitea_filter_http_args_matches_only_its_own_repository(): void {
		$driver = new \Puck_Provider_Gitea();
		$config = $this->config( 'gitea' );

		$own = $driver->filter_http_args( array( 'headers' => array() ), 'https://gitea.com/api/v1/repos/acme/demo-repo/archive/main.zip', $config );
		$this->assertSame( 'token test-token-value', $own['headers']['Authorization'] );

		$other = $driver->filter_http_args( array( 'headers' => array() ), 'https://gitea.com/api/v1/repos/someone-else/other-repo/archive/main.zip', $config );
		$this->assertArrayNotHasKey( 'Authorization', $other['headers'] );
	}

	public function test_gitlab_filter_http_args_matches_only_its_own_project(): void {
		$driver = new \Puck_Provider_GitLab();
		$config = $this->config( 'gitlab' );

		$own = $driver->filter_http_args( array( 'headers' => array() ), 'https://gitlab.com/api/v4/projects/acme%2Fdemo-repo/repository/archive.zip?sha=main', $config );
		$this->assertSame( 'test-token-value', $own['headers']['PRIVATE-TOKEN'] );

		$other = $driver->filter_http_args( array( 'headers' => array() ), 'https://gitlab.com/api/v4/projects/other%2Frepo/repository/archive.zip?sha=main', $config );
		$this->assertArrayNotHasKey( 'PRIVATE-TOKEN', $other['headers'] );
	}

	public function test_bitbucket_filter_http_args_matches_only_its_own_repository(): void {
		$driver = new \Puck_Provider_Bitbucket();
		$config = $this->config( 'bitbucket' );

		$own = $driver->filter_http_args( array( 'headers' => array() ), 'https://bitbucket.org/acme/demo-repo/get/main.zip', $config );
		$this->assertArrayHasKey( 'Authorization', $own['headers'] );

		$other = $driver->filter_http_args( array( 'headers' => array() ), 'https://bitbucket.org/someone-else/other-repo/get/main.zip', $config );
		$this->assertArrayNotHasKey( 'Authorization', $other['headers'] );
	}

	public function test_azure_filter_http_args_matches_only_its_own_repository(): void {
		$driver = new \Puck_Provider_Azure();
		$config = $this->config( 'azure' );

		$own = $driver->filter_http_args( array( 'headers' => array() ), 'https://dev.azure.com/acme/demo-project/_apis/git/repositories/demo-repo/items?path=/VERSION.txt', $config );
		$this->assertArrayHasKey( 'Authorization', $own['headers'] );

		$prefix = $driver->filter_http_args( array( 'headers' => array() ), 'https://dev.azure.com/acme/demo-project/_apis/git/repositories/demo-repo-extra/items?path=/VERSION.txt', $config );
		$this->assertArrayNotHasKey( 'Authorization', $prefix['headers'], 'A repository name must match by whole path segment.' );
	}

	/**
	 * A repository's token must never travel to a look-alike host whose name
	 * merely contains `bitbucket.org`.
	 */
	public function test_bitbucket_filter_http_args_rejects_a_spoofed_host(): void {
		$driver = new \Puck_Provider_Bitbucket();
		$config = $this->config( 'bitbucket' );

		$suffix = $driver->filter_http_args( array( 'headers' => array() ), 'https://bitbucket.org.evil.example/acme/demo-repo/get/main.zip', $config );
		$this->assertArrayNotHasKey( 'Authorization', $suffix['headers'] );

		$query = $driver->filter_http_args( array( 'headers' => array() ), 'https://evil.example/get/main.zip?next=https://bitbucket.org/acme/demo-repo', $config );
		$this->assertArrayNotHasKey( 'Authorization', $query['headers'] );
	}

	/**
	 * A repository named `demo-repo` must not match `demo-repo-extra`, and the
	 * path match must ignore anything that only appears in the query string.
	 */
	public function test_repository_path_matching_is_segment_aware(): void {
		$driver = new \Puck_Provider_Gitea();
		$config = $this->config( 'gitea' );

		$prefix = $driver->filter_http_args( array( 'headers' => array() ), 'https://gitea.com/api/v1/repos/acme/demo-repo-extra/archive/main.zip', $config );
		$this->assertArrayNotHasKey( 'Authorization', $prefix['headers'] );

		$query = $driver->filter_http_args( array( 'headers' => array() ), 'https://gitea.com/api/v1/repos/someone-else/other-repo/archive/main.zip?next=/api/v1/repos/acme/demo-repo', $config );
		$this->assertArrayNotHasKey( 'Authorization', $query['headers'] );
	}

	/**
	 * SSL verification is enforced by default but skipped for local hosts; the
	 * method is protected, so it is exercised through reflection.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public static function ssl_cases(): array {
		return array(
			'public API stays verified' => array( 'https://api.github.com/repos/acme/demo', true ),
			'.local dev host bypassed'  => array( 'https://printer.local/api', false ),
			'.test dev host bypassed'   => array( 'https://staging.test/api', false ),
			'localhost bypassed'        => array( 'https://localhost:8443/api', false ),
		);
	}

	/**
	 * @param string $url      Target URL.
	 * @param bool   $expected Expected verification flag.
	 */
	#[DataProvider( 'ssl_cases' )]
	public function test_ssl_verification_policy( string $url, bool $expected ): void {
		$this->stub_transport( 200, '{}' );

		$driver = new \Puck_Provider_GitHub();
		$method = new \ReflectionMethod( \Puck_Provider_GitHub::class, 'should_verify_ssl' );
		$method->setAccessible( true );

		$this->assertSame( $expected, $method->invoke( $driver, $url ) );
	}

	/**
	 * An array body must be labelled as JSON, not merely encoded as JSON.
	 *
	 * Gitea and Forgejo parse a request body only when it carries
	 * `Content-Type: application/json`. Without the header the Contents API
	 * silently created an empty file and rejected an update with "[SHA]:
	 * Required", both of which look like success at the transport level. The
	 * mocked transport here accepted whatever it was given, so only the live
	 * lane in `tests/e2e/provider-live-gitea.sh` exposed it.
	 */
	public function test_an_array_body_is_sent_as_json_with_a_json_content_type(): void {
		$this->stub_transport( 200, '{"sha":"abc123"}' );

		$captured = array();
		Functions\when( 'wp_remote_request' )->alias(
			static function ( $url, $args ) use ( &$captured ) {
				$captured = $args;

				return array(
					'response' => array( 'code' => 201 ),
					'body'     => '{"commit":{"sha":"def456"}}',
					'headers'  => array(),
				);
			}
		);

		( new \Puck_Provider_Gitea() )->push_commit(
			$this->config( 'gitea' ),
			array(
				array(
					'path'    => 'style.css',
					'content' => 'body { }',
					'action'  => 'create',
				),
			),
			'test commit',
			'main'
		);

		$this->assertSame( 'application/json', $captured['headers']['Content-Type'] );

		$decoded = json_decode( (string) $captured['body'], true );
		$this->assertIsArray( $decoded, 'The body must be JSON, not form-encoded.' );
		$this->assertSame( base64_encode( 'body { }' ), $decoded['content'] );
	}

	/**
	 * A raw multipart body must keep the Content-Type its driver built.
	 *
	 * The JSON label added for array bodies must not overwrite it: Bitbucket
	 * sends a hand-built multipart/form-data body, and relabelling it as JSON
	 * would make every Bitbucket commit unparseable.
	 */
	public function test_a_raw_multipart_body_keeps_its_own_content_type(): void {
		$this->stub_transport( 200, '{"values":[{"hash":"feedface"}]}' );
		Functions\when( 'wp_generate_password' )->justReturn( 'boundary123' );

		$captured = array();
		Functions\when( 'wp_remote_request' )->alias(
			static function ( $url, $args ) use ( &$captured ) {
				$captured = $args;

				return array(
					'response' => array( 'code' => 201 ),
					'body'     => '{}',
					'headers'  => array(),
				);
			}
		);

		( new \Puck_Provider_Bitbucket() )->push_commit(
			$this->config( 'bitbucket' ),
			array(
				array(
					'path'    => 'style.css',
					'content' => 'x',
					'action'  => 'create',
				),
			),
			'msg',
			'main'
		);

		$this->assertSame( 'multipart/form-data; boundary=boundary123', $captured['headers']['Content-Type'] );
		$this->assertStringStartsWith( '--boundary123', (string) $captured['body'] );
	}
}
