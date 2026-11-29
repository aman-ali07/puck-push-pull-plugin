<?php
/**
 * Unit tests for the authoritative launch-provider list and URL parser.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Unit;

use Brain\Monkey\Functions;
use Puck\Tests\TestCase;

/**
 * Pins the hosted-only install-from-URL contract.
 */
final class LaunchProvidersTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();

		// Mirror WordPress: lowercase and keep only key-safe characters.
		Functions\when( 'sanitize_key' )->alias(
			static function ( $key ) {
				return strtolower( preg_replace( '/[^a-z0-9_-]/i', '', (string) $key ) );
			}
		);
	}

	/**
	 * The list is fixed and deliberately excludes the other provider drivers.
	 */
	public function test_ids_are_the_three_hosted_providers(): void {
		$this->assertSame( array( 'github', 'gitlab', 'bitbucket' ), \Puck_Launch_Providers::ids() );
	}

	/**
	 * Comparison is on the sanitized key, so form values work too.
	 */
	public function test_is_launch(): void {
		$this->assertTrue( \Puck_Launch_Providers::is_launch( 'github' ) );
		$this->assertTrue( \Puck_Launch_Providers::is_launch( 'gitlab' ) );
		$this->assertTrue( \Puck_Launch_Providers::is_launch( 'bitbucket' ) );
		$this->assertTrue( \Puck_Launch_Providers::is_launch( 'GitHub' ) );

		$this->assertFalse( \Puck_Launch_Providers::is_launch( 'gitea' ) );
		$this->assertFalse( \Puck_Launch_Providers::is_launch( 'codeberg' ) );
		$this->assertFalse( \Puck_Launch_Providers::is_launch( 'azure' ) );
		$this->assertFalse( \Puck_Launch_Providers::is_launch( 'aws' ) );
		$this->assertFalse( \Puck_Launch_Providers::is_launch( '' ) );
	}

	/**
	 * Web URLs: scheme, `.git`, trailing slash, query and fragment are handled.
	 */
	public function test_parses_hosted_https_urls(): void {
		$cases = array(
			array( 'https://github.com/owner/repo', 'github', 'owner', 'repo' ),
			array( 'https://github.com/owner/repo.git', 'github', 'owner', 'repo' ),
			array( 'https://github.com/owner/repo/', 'github', 'owner', 'repo' ),
			array( 'https://github.com/owner/repo?ref=main', 'github', 'owner', 'repo' ),
			array( 'https://github.com/owner/repo#readme', 'github', 'owner', 'repo' ),
			array( 'http://gitlab.com/owner/repo', 'gitlab', 'owner', 'repo' ),
			array( 'https://gitlab.com/owner/repo.git/', 'gitlab', 'owner', 'repo' ),
			array( 'https://bitbucket.org/owner/my.repo', 'bitbucket', 'owner', 'my.repo' ),
			array( 'https://github.com/acme_org/my-repo', 'github', 'acme_org', 'my-repo' ),
		);

		foreach ( $cases as $case ) {
			$this->assertSame(
				array(
					'provider'  => $case[1],
					'owner'     => $case[2],
					'repo_name' => $case[3],
				),
				\Puck_Launch_Providers::parse_repository_url( $case[0] ),
				$case[0]
			);
		}
	}

	/**
	 * SCP-style SSH URLs parse to the same triple as their web counterparts.
	 */
	public function test_parses_hosted_ssh_urls(): void {
		$cases = array(
			array( 'git@github.com:owner/repo.git', 'github', 'owner', 'repo' ),
			array( 'git@gitlab.com:group/sub/repo.git', 'gitlab', 'group/sub', 'repo' ),
			array( 'git@bitbucket.org:owner/repo', 'bitbucket', 'owner', 'repo' ),
			array( 'git@github.com:owner/repo.git?ref=main', 'github', 'owner', 'repo' ),
		);

		foreach ( $cases as $case ) {
			$this->assertSame(
				array(
					'provider'  => $case[1],
					'owner'     => $case[2],
					'repo_name' => $case[3],
				),
				\Puck_Launch_Providers::parse_repository_url( $case[0] ),
				$case[0]
			);
		}
	}

	/**
	 * GitLab subgroups are one owner with slash-separated segments.
	 */
	public function test_parses_gitlab_nested_group(): void {
		$parsed = \Puck_Launch_Providers::parse_repository_url( 'https://gitlab.com/group/sub/repo.git' );

		$this->assertSame(
			array(
				'provider'  => 'gitlab',
				'owner'     => 'group/sub',
				'repo_name' => 'repo',
			),
			$parsed
		);
		$this->assertArrayNotHasKey( 'metadata', $parsed );
	}

	/**
	 * Only the three hosted domains may be installed from a pasted URL.
	 */
	public function test_rejects_unsupported_hosts(): void {
		// A self-hosted GitLab instance must be configured through the manual
		// repository form, never through the URL shortcut.
		$urls = array(
			'https://gitlab.internal.example/group/repo',
			'https://git.example.com/owner/repo.git',
			'https://github.com.evil.test/owner/repo',
			'https://notgithub.com/owner/repo',
			'git@git.example.com:owner/repo.git',
		);

		foreach ( $urls as $url ) {
			$this->assertInvalidUrl( $url );
		}
	}

	/**
	 * Owner and repository are both required.
	 */
	public function test_rejects_missing_parts(): void {
		$urls = array(
			'https://github.com/owner',
			'https://github.com/',
			'https://github.com/owner/repo/extra',
			'https://gitlab.com//',
			'git@github.com:owner',
		);

		foreach ( $urls as $url ) {
			$this->assertInvalidUrl( $url );
		}
	}

	/**
	 * Dot segments cannot be used to escape the repository path.
	 */
	public function test_rejects_path_traversal(): void {
		$urls = array(
			'https://github.com/owner/../repo',
			'https://gitlab.com/group/../../repo',
			'https://github.com/owner/%2e%2e/repo',
		);

		foreach ( $urls as $url ) {
			$this->assertInvalidUrl( $url );
		}
	}

	/**
	 * Empty and structurally invalid input is rejected.
	 */
	public function test_rejects_empty_and_malformed_urls(): void {
		$urls = array(
			'',
			'   ',
			'not a url',
			'https://',
			'ftp://github.com/owner/repo',
		);

		foreach ( $urls as $url ) {
			$this->assertInvalidUrl( $url );
		}
	}

	/**
	 * Embedded credentials are stripped only when they are benign; a token is refused.
	 */
	public function test_rejects_embedded_tokens_but_strips_plain_user(): void {
		$this->assertInvalidUrl( 'https://ghp_abcdefghijklmnopqrstuvwxyz123456@github.com/owner/repo' );
		$this->assertInvalidUrl( 'https://user:secret@github.com/owner/repo' );
		$this->assertInvalidUrl( 'glpat-abcdefghijklmnopqrst@gitlab.com/owner/repo' );

		$this->assertSame(
			array(
				'provider'  => 'github',
				'owner'     => 'owner',
				'repo_name' => 'repo',
			),
			\Puck_Launch_Providers::parse_repository_url( 'https://user@github.com/owner/repo' )
		);
	}

	/**
	 * Asserts that a URL is rejected with the installer-specific error code.
	 *
	 * @param string $url URL under test.
	 * @return void
	 */
	private function assertInvalidUrl( string $url ): void {
		$result = \Puck_Launch_Providers::parse_repository_url( $url );

		$this->assertInstanceOf( \WP_Error::class, $result, $url );
		$this->assertSame( 'puck_install_invalid_url', $result->get_error_code(), $url );
	}
}
