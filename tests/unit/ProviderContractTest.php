<?php
/**
 * Provider SPI contract tests.
 *
 * Every driver must satisfy the same contract regardless of platform, so these
 * assertions are grouped by contract clause rather than by provider. A new
 * driver only needs a row in each data provider to be covered.
 *
 * Scope note: this suite pins identity, webhook normalisation, and webhook
 * signature verification — the parts of the SPI that are pure. Methods that
 * perform HTTP (`test_connection`, `get_branch_commit`, `get_latest_release`,
 * `get_archive_package`, `push_commit`) need `wp_remote_*` mocking and are the
 * next increment of TASK-00C.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use Puck\Tests\TestCase;

/**
 * Pins the behaviour every provider driver owes its callers.
 */
final class ProviderContractTest extends TestCase {

	/**
	 * Shared webhook secret for signature assertions.
	 */
	private const SECRET = 'puck-test-webhook-secret';

	/**
	 * Raw webhook body used by the HMAC-based signature assertions.
	 */
	private const BODY = '{"ref":"refs/heads/main","after":"abc123"}';

	/**
	 * Driver class, registry ID, and display name.
	 *
	 * @return array<string, array{0: class-string, 1: string, 2: string}>
	 */
	public static function drivers(): array {
		return array(
			'github'      => array( \Puck_Provider_GitHub::class, 'github', 'GitHub' ),
			'gitlab'      => array( \Puck_Provider_GitLab::class, 'gitlab', 'GitLab' ),
			'bitbucket'   => array( \Puck_Provider_Bitbucket::class, 'bitbucket', 'Bitbucket' ),
			'gitea'       => array( \Puck_Provider_Gitea::class, 'gitea', 'Gitea / Forgejo' ),
			'codeberg'    => array( \Puck_Provider_Codeberg::class, 'codeberg', 'Codeberg' ),
			'azure'       => array( \Puck_Provider_Azure::class, 'azure', 'Azure DevOps Repos' ),
			'aws'         => array( \Puck_Provider_AWS::class, 'aws', 'AWS CodeCommit' ),
		);
	}

	/**
	 * Every driver must implement the SPI and report the ID the container
	 * registers it under.
	 *
	 * @param class-string $class Driver class.
	 * @param string       $id    Expected `get_id()`.
	 * @param string       $name  Expected `get_name()`.
	 */
	#[DataProvider( 'drivers' )]
	public function test_driver_satisfies_the_provider_interface( string $class, string $id, string $name ): void {
		$driver = new $class();

		$this->assertInstanceOf( \Puck_Git_Provider_Interface::class, $driver );
		$this->assertSame( $id, $driver->get_id(), 'get_id() must match the registry key used by Puck_Plugin.' );
		$this->assertSame( $name, $driver->get_name() );
	}

	/**
	 * Two drivers sharing an ID would silently overwrite each other in
	 * `Puck_Plugin::register_providers()`.
	 */
	public function test_provider_ids_are_unique(): void {
		$ids = array();

		foreach ( self::drivers() as $row ) {
			$class = $row[0];
			$ids[] = ( new $class() )->get_id();
		}

		$this->assertCount( 7, $ids, 'All seven registered drivers must have a unique ID.' );
		$this->assertSame( $ids, array_unique( $ids ), 'Provider IDs must be unique.' );
	}

	/**
	 * Each driver's native webhook payload, plus the normalised result the
	 * controller relies on.
	 *
	 * @return array<string, array{0: class-string, 1: array<string, mixed>, 2: string, 3: string, 4: string}>
	 */
	public static function webhook_payloads(): array {
		$git_style = array(
			'ref'    => 'refs/heads/main',
			'after'  => 'abc123',
			'pusher' => array( 'name' => 'ada' ),
		);

		return array(
			'github'      => array(
				\Puck_Provider_GitHub::class,
				$git_style,
				'main',
				'abc123',
				'ada',
			),
			'gitlab'      => array(
				\Puck_Provider_GitLab::class,
				array(
					'ref'       => 'refs/heads/main',
					'after'     => 'abc123',
					'user_name' => 'ada',
				),
				'main',
				'abc123',
				'ada',
			),
			'bitbucket'   => array(
				\Puck_Provider_Bitbucket::class,
				array(
					'push'  => array(
						'changes' => array(
							array(
								'new' => array(
									'name'   => 'main',
									'target' => array( 'hash' => 'abc123' ),
								),
							),
						),
					),
					'actor' => array( 'display_name' => 'ada' ),
				),
				'main',
				'abc123',
				'ada',
			),
			'gitea'       => array(
				\Puck_Provider_Gitea::class,
				array(
					'ref'    => 'refs/heads/main',
					'after'  => 'abc123',
					'pusher' => array( 'username' => 'ada' ),
				),
				'main',
				'abc123',
				'ada',
			),
			'codeberg'    => array(
				\Puck_Provider_Codeberg::class,
				array(
					'ref'    => 'refs/heads/main',
					'after'  => 'abc123',
					'pusher' => array( 'username' => 'ada' ),
				),
				'main',
				'abc123',
				'ada',
			),
			'azure'       => array(
				\Puck_Provider_Azure::class,
				array(
					'resource' => array(
						'refUpdates' => array(
							array(
								'name'        => 'refs/heads/main',
								'newObjectId' => 'abc123',
							),
						),
						'pushedBy'   => array( 'displayName' => 'ada' ),
					),
				),
				'main',
				'abc123',
				'ada',
			),
			'aws'         => array(
				\Puck_Provider_AWS::class,
				array(
					'Records' => array(
						array(
							'codecommit' => array(
								'references' => array(
									array(
										'ref'    => 'refs/heads/main',
										'commit' => 'abc123',
									),
								),
							),
						),
					),
				),
				'main',
				'abc123',
				'AWS CodeCommit',
			),
		);
	}

	/**
	 * `parse_webhook_payload()` must always return the full normalised envelope
	 * so the controller can read every key without guards. Returning a bare
	 * `array()` is a contract violation, not an empty result.
	 *
	 * @param class-string         $class   Driver class.
	 * @param array<string, mixed> $payload Native payload.
	 * @param string               $branch  Expected branch.
	 * @param string               $sha     Expected commit SHA.
	 * @param string               $pusher  Expected pusher name.
	 */
	#[DataProvider( 'webhook_payloads' )]
	public function test_webhook_payload_is_normalised( string $class, array $payload, string $branch, string $sha, string $pusher ): void {
		$parsed = ( new $class() )->parse_webhook_payload( $payload );

		$this->assertIsArray( $parsed );
		foreach ( array( 'ref', 'branch', 'after_sha', 'pusher_name', 'commits' ) as $key ) {
			$this->assertArrayHasKey( $key, $parsed, sprintf( 'parse_webhook_payload() must return the "%s" key (SPI requirement).', $key ) );
		}

		$this->assertSame( $branch, $parsed['branch'] );
		$this->assertSame( $sha, $parsed['after_sha'] );
		$this->assertSame( $pusher, $parsed['pusher_name'] );
		$this->assertIsArray( $parsed['commits'] );
	}

	/**
	 * Signature cases: driver, headers, params, expected verdict.
	 *
	 * @return array<string, array{0: class-string, 1: array<string, string>, 2: array<string, mixed>, 3: bool}>
	 */
	public static function signatures(): array {
		$hmac  = hash_hmac( 'sha256', self::BODY, self::SECRET );
		$azure = base64_encode( ':' . self::SECRET );

		return array(
			'github accepts a valid digest'        => array( \Puck_Provider_GitHub::class, array( 'x-hub-signature-256' => 'sha256=' . $hmac ), array(), true ),
			'github rejects a wrong digest'        => array( \Puck_Provider_GitHub::class, array( 'x-hub-signature-256' => 'sha256=deadbeef' ), array(), false ),
			'github rejects a missing header'      => array( \Puck_Provider_GitHub::class, array(), array(), false ),

			'gitlab accepts the shared token'      => array( \Puck_Provider_GitLab::class, array( 'x-gitlab-token' => self::SECRET ), array(), true ),
			'gitlab rejects a wrong token'         => array( \Puck_Provider_GitLab::class, array( 'x-gitlab-token' => 'nope' ), array(), false ),
			'gitlab rejects a missing header'      => array( \Puck_Provider_GitLab::class, array(), array(), false ),

			'gitea accepts a valid digest'         => array( \Puck_Provider_Gitea::class, array( 'x-gitea-signature' => $hmac ), array(), true ),
			'gitea rejects a wrong digest'         => array( \Puck_Provider_Gitea::class, array( 'x-gitea-signature' => 'deadbeef' ), array(), false ),
			'gitea rejects a missing header'       => array( \Puck_Provider_Gitea::class, array(), array(), false ),

			'codeberg accepts a forgejo digest'    => array( \Puck_Provider_Codeberg::class, array( 'x-forgejo-signature' => $hmac ), array(), true ),
			'codeberg rejects a wrong digest'      => array( \Puck_Provider_Codeberg::class, array( 'x-forgejo-signature' => 'deadbeef' ), array(), false ),
			'codeberg rejects a missing header'    => array( \Puck_Provider_Codeberg::class, array(), array(), false ),

			'bitbucket accepts a query secret'     => array( \Puck_Provider_Bitbucket::class, array(), array( 'secret_key' => self::SECRET ), true ),
			'bitbucket rejects a wrong query'      => array( \Puck_Provider_Bitbucket::class, array(), array( 'secret_key' => 'nope' ), false ),
			'bitbucket rejects a missing secret'   => array( \Puck_Provider_Bitbucket::class, array(), array(), false ),

			'azure accepts basic auth'             => array( \Puck_Provider_Azure::class, array( 'authorization' => 'Basic ' . $azure ), array(), true ),
			'azure rejects wrong basic auth'       => array( \Puck_Provider_Azure::class, array( 'authorization' => 'Basic ' . base64_encode( ':wrong' ) ), array(), false ),
			'azure rejects a missing header'       => array( \Puck_Provider_Azure::class, array(), array(), false ),

			// SNS envelopes are signed by Amazon, so a message that cannot be
			// verified must fail closed; the header alone is never proof of origin.
			'aws rejects a missing header'         => array( \Puck_Provider_AWS::class, array(), array(), false ),
			'aws rejects a bare header'            => array( \Puck_Provider_AWS::class, array( 'x-amz-sns-message-type' => 'Notification' ), array(), false ),
		);
	}

	/**
	 * @param class-string          $class    Driver class.
	 * @param array<string, string> $headers  Request headers.
	 * @param array<string, mixed>  $params   Request parameters.
	 * @param bool                  $expected Expected verdict.
	 */
	#[DataProvider( 'signatures' )]
	public function test_webhook_signature_verification( string $class, array $headers, array $params, bool $expected ): void {
		$request = new \WP_REST_Request( $headers, $params, self::BODY );

		$this->assertSame(
			$expected,
			( new $class() )->verify_webhook_signature( $request, self::SECRET ),
			'Webhook signature verification must be constant-time and must never fail open.'
		);
	}

	/**
	 * A repository record without a webhook secret must reject every request.
	 *
	 * The registry normally issues one, so this is defense in depth: an imported
	 * or manually edited record must not turn the webhook endpoint into an
	 * unauthenticated deploy trigger.
	 */
	public function test_webhook_signature_fails_closed_without_a_secret(): void {
		$providers = array(
			\Puck_Provider_GitHub::class,
			\Puck_Provider_GitLab::class,
			\Puck_Provider_Bitbucket::class,
			\Puck_Provider_Gitea::class,
			\Puck_Provider_Codeberg::class,
			\Puck_Provider_Azure::class,
		);

		foreach ( $providers as $class ) {
			$request = new \WP_REST_Request( array(), array(), self::BODY );

			$this->assertFalse(
				( new $class() )->verify_webhook_signature( $request, '' ),
				$class . ' must reject a webhook when no secret is configured.'
			);
		}
	}

	/**
	 * Builds a throwaway SNS-style certificate and signs a canonical string.
	 *
	 * This exercises the real verification path — key handling, canonical string,
	 * and `openssl_verify` — without contacting AWS.
	 *
	 * @param string $canonical Canonical string to sign.
	 * @return array{pem: string, signature: string}
	 */
	private function sign_sns_canonical( string $canonical ): array {
		$key = openssl_pkey_new(
			array(
				'private_key_bits' => 2048,
				'private_key_type' => OPENSSL_KEYTYPE_RSA,
			)
		);
		$this->assertNotFalse( $key, 'OpenSSL must be available to exercise SNS signature checks.' );

		$csr  = openssl_csr_new( array( 'commonName' => 'sns.amazonaws.com' ), $key, array( 'digest_alg' => 'sha256' ) );
		$cert = openssl_csr_sign( $csr, null, $key, 1, array( 'digest_alg' => 'sha256' ) );

		$pem = '';
		openssl_x509_export( $cert, $pem );

		$signature = '';
		openssl_sign( $canonical, $signature, $key, OPENSSL_ALGO_SHA1 );

		return array(
			'pem'       => $pem,
			'signature' => base64_encode( $signature ),
		);
	}

	/**
	 * Returns a signed SNS `Notification` envelope and its canonical string.
	 *
	 * @param string $topic SNS topic ARN to embed.
	 * @return array{payload: array<string, string>, canonical: string, pem: string}
	 */
	private function signed_sns_notification( string $topic ): array {
		$payload = array(
			'Type'             => 'Notification',
			'MessageId'        => 'f2c1b5aa-0000-4000-8000-000000000000',
			'Message'          => '{"Records":[]}',
			'Timestamp'        => '2025-01-01T00:00:00.000Z',
			'TopicArn'         => $topic,
			'SignatureVersion' => '1',
			'SigningCertURL'   => 'https://sns.us-east-1.amazonaws.com/SimpleNotificationService-test.pem',
		);

		$canonical = "Message\n{$payload['Message']}\nMessageId\n{$payload['MessageId']}\nTimestamp\n{$payload['Timestamp']}\nTopicArn\n{$payload['TopicArn']}\nType\nNotification\n";
		$signed    = $this->sign_sns_canonical( $canonical );

		$payload['Signature'] = $signed['signature'];

		return array(
			'payload'   => $payload,
			'canonical' => $canonical,
			'pem'       => $signed['pem'],
		);
	}

	/**
	 * Builds a request carrying an SNS envelope.
	 *
	 * @param array<string, string> $payload Envelope to send.
	 * @return \WP_REST_Request
	 */
	private function sns_request( array $payload ): \WP_REST_Request {
		return new \WP_REST_Request(
			array( 'x-amz-sns-message-type' => 'Notification' ),
			array(),
			(string) json_encode( $payload )
		);
	}

	/**
	 * A notification carrying a genuine signature must be accepted — otherwise
	 * every CodeCommit deploy would be rejected and the fix would be worse than
	 * the vulnerability.
	 */
	public function test_aws_accepts_a_genuinely_signed_sns_notification(): void {
		$topic = 'arn:aws:sns:us-east-1:123456789012:puck';
		$sns   = $this->signed_sns_notification( $topic );

		Functions\when( 'get_transient' )->justReturn( $sns['pem'] );
		Functions\when( 'set_transient' )->justReturn( true );

		$this->assertTrue(
			( new \Puck_Provider_AWS() )->verify_webhook_signature( $this->sns_request( $sns['payload'] ), $topic ),
			'A notification signed by the SNS certificate must be accepted.'
		);
	}

	/**
	 * The three ways an attacker tampers with an SNS envelope: alter a signed
	 * field, swap the certificate for their own key, or target another topic.
	 */
	public function test_aws_rejects_tampered_republished_and_misdirected_messages(): void {
		$topic  = 'arn:aws:sns:us-east-1:123456789012:puck';
		$sns    = $this->signed_sns_notification( $topic );
		$driver = new \Puck_Provider_AWS();

		Functions\when( 'get_transient' )->justReturn( $sns['pem'] );
		Functions\when( 'set_transient' )->justReturn( true );

		$tampered                     = $sns['payload'];
		$tampered['Message']          = '{"Records":[{"evil":true}]}';
		$this->assertFalse(
			$driver->verify_webhook_signature( $this->sns_request( $tampered ), $topic ),
			'Altering a signed field must invalidate the signature.'
		);

		$foreign                      = $sns['payload'];
		$foreign['SigningCertURL']    = 'https://evil.example.com/SimpleNotificationService-test.pem';
		$this->assertFalse(
			$driver->verify_webhook_signature( $this->sns_request( $foreign ), $topic ),
			'A certificate from a non-AWS host must never be trusted: it is attacker-supplied key material.'
		);

		$this->assertFalse(
			$driver->verify_webhook_signature( $this->sns_request( $sns['payload'] ), 'arn:aws:sns:us-east-1:999999999999:other' ),
			'A configured secret must pin the expected SNS topic.'
		);
	}

	/**
	 * SNS wraps the CodeCommit event in a JSON `Message` string. Parsing the
	 * outer envelope directly would see no branch and silently ignore every
	 * CodeCommit delivery.
	 */
	public function test_aws_parse_webhook_payload_unwraps_the_sns_message(): void {
		$event = array(
			'Records' => array(
				array(
					'codecommit' => array(
						'references' => array(
							array(
								'ref'    => 'refs/heads/main',
								'commit' => 'abc123',
							),
						),
					),
				),
			),
		);

		$parsed = ( new \Puck_Provider_AWS() )->parse_webhook_payload(
			array(
				'Type'     => 'Notification',
				'TopicArn' => 'arn:aws:sns:us-east-1:123456789012:puck',
				'Message'  => (string) json_encode( $event ),
			)
		);

		$this->assertSame( 'main', $parsed['branch'] );
		$this->assertSame( 'abc123', $parsed['after_sha'] );
	}

	/**
	 * CodeCommit has no archive endpoint, so the package reference must be an
	 * internal locator the update manager can recognise and build, never a URL
	 * WordPress would request directly.
	 */	public function test_aws_archive_package_is_an_internal_locator(): void {
		$package = ( new \Puck_Provider_AWS() )->get_archive_package(
			array(
				'id'        => 'plugin-demo',
				'repo_name' => 'demo-repo',
			),
			'release/1.1.0'
		);

		$this->assertIsArray( $package );
		$this->assertStringStartsWith( 'puck-aws://package?', $package['url'] );
		$this->assertStringContainsString( 'id=plugin-demo', $package['url'] );
		$this->assertStringContainsString( 'ref=release%2F1.1.0', $package['url'] );
		$this->assertArrayNotHasKey( 'Authorization', $package['headers'] );
	}

	/**
	 * Without a repository ID the locator cannot be resolved, so the provider
	 * must fail instead of returning an unusable reference.
	 */
	public function test_aws_archive_package_requires_a_repository_id(): void {
		$package = ( new \Puck_Provider_AWS() )->get_archive_package( array( 'repo_name' => 'demo-repo' ) );

		$this->assertInstanceOf( \WP_Error::class, $package );
		$this->assertSame( 'puck_aws_archive_id', $package->get_error_code() );
	}
}
