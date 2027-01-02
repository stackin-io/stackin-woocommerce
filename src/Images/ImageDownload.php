<?php
/**
 * Download of an image of Stackin.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Images;

use Closure;
use Stackin\WooCommerce\Panel\Panel;

defined( 'ABSPATH' ) || exit;

/**
 * Fetches an image from a public HTTPS address and accepts only the bytes that the API described.
 */
final class ImageDownload {

	public const EXTENSIONS = array(
		'image/jpeg' => 'jpg',
		'image/png'  => 'png',
		'image/webp' => 'webp',
	);

	public const MAX_BYTES  = 5 * MB_IN_BYTES;
	public const MAX_PIXELS = 4096 * 4096;

	private const TIMEOUT = 20;

	/**
	 * Takes how a host is resolved, which the tests replace.
	 *
	 * @param (Closure(string): list<string>)|null $resolve IP addresses of a host.
	 */
	public function __construct( private readonly ?Closure $resolve = null ) {}

	/**
	 * Bytes and type of an image.
	 *
	 * @param string $url      Signed address of the image. It never goes to a log.
	 * @param string $checksum SHA-256 of the image, in hexadecimal.
	 * @return array{body: string, type: string}
	 * @throws ImageError When the address or what it answers is not acceptable.
	 */
	public function fetch( #[\SensitiveParameter] string $url, string $checksum ): array {
		if ( ! $this->is_safe( $url ) ) {
			throw new ImageError( 'not_downloaded' );
		}

		$answer = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => self::TIMEOUT,
				'redirection'         => 0,
				'limit_response_size' => self::MAX_BYTES + 1,
			)
		);
		$body   = 200 === wp_remote_retrieve_response_code( $answer ) ? wp_remote_retrieve_body( $answer ) : '';

		if ( '' === $body || strlen( $body ) > self::MAX_BYTES || ! hash_equals( strtolower( $checksum ), hash( 'sha256', $body ) ) ) {
			throw new ImageError( 'not_downloaded' );
		}

		$size = getimagesizefromstring( $body );

		if ( false === $size || ! isset( self::EXTENSIONS[ $size['mime'] ] ) || $size[0] * $size[1] > self::MAX_PIXELS ) {
			throw new ImageError( 'not_downloaded' );
		}

		return array(
			'body' => $body,
			'type' => $size['mime'],
		);
	}

	/**
	 * Whether an address is HTTPS on the usual port of a host that is public by name and by every IPv4 address.
	 *
	 * @param string $url Address.
	 */
	private function is_safe( #[\SensitiveParameter] string $url ): bool {
		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || 443 !== ( $parts['port'] ?? 443 ) || ! Panel::is_public( $url ) ) {
			return false;
		}

		$addresses = $this->addresses( $parts['host'] ?? '' );

		foreach ( $addresses as $address ) {
			if ( false === filter_var( $address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
				return false;
			}
		}

		return array() !== $addresses;
	}

	/**
	 * IPv4 addresses of a host.
	 *
	 * @param string $host Name of the host.
	 * @return list<string>
	 */
	private function addresses( string $host ): array {
		if ( null !== $this->resolve ) {
			return ( $this->resolve )( $host );
		}

		$addresses = gethostbynamel( $host );

		return false === $addresses ? array() : $addresses;
	}
}
