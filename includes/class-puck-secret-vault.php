<?php
/**
 * Cryptographic Secret Vault
 *
 * Implements authenticated encryption with associated data (AEAD) using
 * AES-256-GCM. Protects Personal Access Tokens, App Passwords, and Webhook
 * Secrets stored in the WordPress database.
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
 * Encrypts provider credentials at rest using AES-256-GCM with an
 * AES-256-CBC + HMAC fallback for hosts without GCM support.
 *
 * @package Puck_Push_Pull
 */
class Puck_Secret_Vault {

	/**
	 * Primary cipher algorithm.
	 */
	const CIPHER_GCM = 'aes-256-gcm';

	/**
	 * Fallback cipher algorithm when GCM is unsupported.
	 */
	const CIPHER_CBC = 'aes-256-cbc';

	/**
	 * Initialization vector length for GCM (96 bits per NIST SP 800-38D).
	 */
	const IV_LEN = 12;

	/**
	 * Authentication tag length (128 bits).
	 */
	const TAG_LEN = 16;

	/**
	 * Derives a cryptographic key from WordPress core salts.
	 *
	 * The old implementation fell back to a constant string when
	 * `LOGGED_IN_SALT` was missing, which silently produced a key every install
	 * shared. A missing salt is a configuration fault, not a reason to encrypt
	 * with a public key, so this returns an empty string and the callers fail
	 * closed instead.
	 *
	 * @return string Binary 256-bit key, or '' when no secret material exists.
	 */
	private static function derive_key() {
		$seed = ( defined( 'AUTH_KEY' ) ? AUTH_KEY : '' ) .
			( defined( 'SECURE_AUTH_KEY' ) ? SECURE_AUTH_KEY : '' ) .
			( defined( 'LOGGED_IN_KEY' ) ? LOGGED_IN_KEY : '' );

		if ( '' === $seed ) {
			return '';
		}

		$salt = '';
		foreach ( array( 'LOGGED_IN_SALT', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'NONCE_SALT' ) as $constant ) {
			if ( defined( $constant ) && '' !== constant( $constant ) ) {
				$salt = (string) constant( $constant );
				break;
			}
		}

		if ( '' === $salt ) {
			return '';
		}

		return hash_hmac( 'sha256', $seed, $salt, true );
	}

	/**
	 * Encrypts sensitive plaintext.
	 *
	 * @param string $plaintext Data to protect.
	 * @return string Base64 encoded payload containing IV, Tag, and Ciphertext.
	 */
	public static function encrypt( $plaintext ) {
		if ( '' === $plaintext || null === $plaintext ) {
			return '';
		}

		$key = self::derive_key();
		if ( '' === $key ) {
			return '';
		}

		if ( function_exists( 'openssl_encrypt' ) && in_array( strtolower( self::CIPHER_GCM ), openssl_get_cipher_methods(), true ) ) {
			try {
				$iv  = random_bytes( self::IV_LEN );
				$tag = '';
				$raw = openssl_encrypt( $plaintext, self::CIPHER_GCM, $key, OPENSSL_RAW_DATA, $iv, $tag, '', self::TAG_LEN );

				if ( false !== $raw ) {
					// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- base64 is the wire encoding of the stored payload format, not obfuscation.
					return 'GCM:' . base64_encode( $iv . $tag . $raw );
				}
			// phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- GCM failure falls through to the authenticated CBC fallback below.
			} catch ( Exception $e ) {
				// GCM encryption failed (e.g. weak IV entropy) — fall through to the CBC fallback below, which is authenticated by HMAC.
			}
		}

		// Fallback: AES-256-CBC with HMAC-SHA256 Encrypt-then-MAC.
		$iv_len = (int) openssl_cipher_iv_length( self::CIPHER_CBC );
		$iv     = openssl_random_pseudo_bytes( $iv_len );
		if ( false === $iv ) {
			return '';
		}
		$raw = openssl_encrypt( $plaintext, self::CIPHER_CBC, $key, OPENSSL_RAW_DATA, $iv );
		if ( false === $raw ) {
			return '';
		}
		$mac = hash_hmac( 'sha256', $iv . $raw, $key, true );

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- base64 is the wire encoding of the stored payload format, not obfuscation.
		return 'CBC:' . base64_encode( $iv . $mac . $raw );
	}

	/**
	 * Decrypts encrypted payload.
	 *
	 * @param string $payload Encrypted string.
	 * @return string Decrypted plaintext or empty string on failure.
	 */
	public static function decrypt( $payload ) {
		if ( empty( $payload ) || ! is_string( $payload ) ) {
			return '';
		}

		$key = self::derive_key();
		if ( '' === $key ) {
			return '';
		}

		// Check GCM format.
		if ( 0 === strpos( $payload, 'GCM:' ) ) {
			$encoded = substr( $payload, 4 );
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- reverses the base64 wire encoding produced by encrypt(); strict mode rejects malformed payloads.
			$raw = base64_decode( $encoded, true );

			if ( false === $raw || strlen( $raw ) <= ( self::IV_LEN + self::TAG_LEN ) ) {
				return '';
			}

			$iv         = substr( $raw, 0, self::IV_LEN );
			$tag        = substr( $raw, self::IV_LEN, self::TAG_LEN );
			$ciphertext = substr( $raw, self::IV_LEN + self::TAG_LEN );

			$decrypted = openssl_decrypt( $ciphertext, self::CIPHER_GCM, $key, OPENSSL_RAW_DATA, $iv, $tag );
			return false === $decrypted ? '' : $decrypted;
		}

		// Check CBC fallback format.
		if ( 0 === strpos( $payload, 'CBC:' ) ) {
			$encoded = substr( $payload, 4 );
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- reverses the base64 wire encoding produced by encrypt(); strict mode rejects malformed payloads.
			$raw    = base64_decode( $encoded, true );
			$iv_len = (int) openssl_cipher_iv_length( self::CIPHER_CBC );

			if ( false === $raw || strlen( $raw ) <= ( $iv_len + 32 ) ) {
				return '';
			}

			$iv         = substr( $raw, 0, $iv_len );
			$mac        = substr( $raw, $iv_len, 32 );
			$ciphertext = substr( $raw, $iv_len + 32 );

			$expected_mac = hash_hmac( 'sha256', $iv . $ciphertext, $key, true );
			if ( ! hash_equals( $expected_mac, $mac ) ) {
				return '';
			}

			$decrypted = openssl_decrypt( $ciphertext, self::CIPHER_CBC, $key, OPENSSL_RAW_DATA, $iv );
			return false === $decrypted ? '' : $decrypted;
		}

		// Legacy plaintext compatibility if unencrypted.
		return $payload;
	}

	/**
	 * Masks sensitive credential strings for logs and admin views (e.g. ghp_********ab12).
	 *
	 * @param string $secret Plaintext secret.
	 * @return string Masked string.
	 */
	public static function mask( $secret ) {
		if ( empty( $secret ) ) {
			return '';
		}

		$len = strlen( $secret );
		if ( $len <= 8 ) {
			return str_repeat( '*', $len );
		}

		return substr( $secret, 0, 4 ) . str_repeat( '*', max( 4, $len - 8 ) ) . substr( $secret, -4 );
	}
}
