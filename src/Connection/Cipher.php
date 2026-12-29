<?php
/**
 * Encryption of what the plugin keeps in the database.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Connection;

use SodiumException;

defined( 'ABSPATH' ) || exit;

/**
 * Encrypts with a key derived from the salts of wp-config.php.
 */
final class Cipher {

	/**
	 * Encrypts a text.
	 *
	 * @param string $plain Text to protect.
	 */
	public function encrypt( #[\SensitiveParameter] string $plain ): string {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );

		return sodium_bin2base64( $nonce . sodium_crypto_secretbox( $plain, $nonce, $this->key() ), SODIUM_BASE64_VARIANT_ORIGINAL );
	}

	/**
	 * Decrypts what encrypt() returned, or null when the text was changed or the salts are others.
	 *
	 * @param string $encrypted Result of encrypt().
	 */
	public function decrypt( string $encrypted ): ?string {
		try {
			$raw = sodium_base642bin( $encrypted, SODIUM_BASE64_VARIANT_ORIGINAL );
		} catch ( SodiumException ) {
			return null;
		}

		if ( strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			return null;
		}

		$nonce = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $nonce, $this->key() );

		return false === $plain ? null : $plain;
	}

	/**
	 * Fingerprint of a secret that is not kept.
	 *
	 * @param string $secret Secret to recognise later.
	 */
	public function fingerprint( #[\SensitiveParameter] string $secret ): string {
		return hash_hmac( 'sha256', $secret, $this->key() );
	}

	/**
	 * Key of this site.
	 */
	private function key(): string {
		return hash_hkdf( 'sha256', wp_salt( 'secure_auth' ), SODIUM_CRYPTO_SECRETBOX_KEYBYTES, 'stackin-connection' );
	}
}
