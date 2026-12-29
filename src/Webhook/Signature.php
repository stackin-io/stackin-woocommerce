<?php
/**
 * Signature of a webhook delivery.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Webhook;

defined( 'ABSPATH' ) || exit;

/**
 * Tells a delivery of Stackin from any other request.
 */
final class Signature {

	private const TOLERANCE = 300;

	/**
	 * Whether the header signs this body with the secret, at most five minutes ago.
	 *
	 * @param string $header Value of the Stackin-Signature header.
	 * @param string $body   Raw body of the request.
	 * @param string $secret Secret of the endpoint.
	 */
	public static function is_valid( string $header, string $body, #[\SensitiveParameter] string $secret ): bool {
		if ( '' === $secret || 1 !== preg_match( '/^t=(\d{1,12}),v1=([0-9a-f]{64})$/D', $header, $parts ) ) {
			return false;
		}

		if ( abs( time() - (int) $parts[1] ) > self::TOLERANCE ) {
			return false;
		}

		return hash_equals( hash_hmac( 'sha256', "{$parts[1]}.{$body}", $secret ), $parts[2] );
	}
}
