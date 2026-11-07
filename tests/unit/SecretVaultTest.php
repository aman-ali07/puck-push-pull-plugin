<?php
/**
 * Unit tests for Puck_Secret_Vault.
 *
 * @package Puck_Push_Pull
 */

declare( strict_types=1 );

namespace Puck\Tests\Unit;

use Puck\Tests\TestCase;

final class SecretVaultTest extends TestCase {

	public function test_encrypt_decrypt_roundtrip_returns_original(): void {
		$original  = 'ghp_example_token_123';
		$encrypted = \Puck_Secret_Vault::encrypt( $original );

		$this->assertStringStartsWith( 'GCM:', $encrypted );
		$this->assertSame( $original, \Puck_Secret_Vault::decrypt( $encrypted ) );
	}

	public function test_tampered_ciphertext_returns_empty_string(): void {
		$encrypted = \Puck_Secret_Vault::encrypt( 'secret-value' );
		$raw       = base64_decode( substr( $encrypted, 4 ), true );

		$this->assertIsString( $raw );
		$raw[ strlen( $raw ) - 1 ] = chr( ord( $raw[ strlen( $raw ) - 1 ] ) ^ 0xFF );

		$this->assertSame( '', \Puck_Secret_Vault::decrypt( 'GCM:' . base64_encode( $raw ) ) );
	}

	public function test_malformed_envelope_returns_empty_string(): void {
		$this->assertSame( '', \Puck_Secret_Vault::decrypt( 'GCM:not-valid-base64!!' ) );
	}

	public function test_legacy_plaintext_is_returned_unchanged(): void {
		$this->assertSame( 'legacy-plain-token', \Puck_Secret_Vault::decrypt( 'legacy-plain-token' ) );
	}

	public function test_mask_keeps_first_and_last_four_characters(): void {
		$this->assertSame( 'ghp_*************_123', \Puck_Secret_Vault::mask( 'ghp_example_token_123' ) );
	}

	public function test_mask_fully_redacts_short_secrets(): void {
		$this->assertSame( '*****', \Puck_Secret_Vault::mask( 'short' ) );
		$this->assertSame( '', \Puck_Secret_Vault::mask( '' ) );
	}
}
