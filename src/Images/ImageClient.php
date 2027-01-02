<?php
/**
 * Image routes of the Stackin API.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Images;

use Stackin\WooCommerce\Vendor\Stackin\Client;

defined( 'ABSPATH' ) || exit;

/**
 * The routes of the images of an item, which the SDK does not have.
 */
final class ImageClient extends Client {

	public const SOURCE = 'woocommerce';

	/**
	 * Reads an item.
	 *
	 * @param string $item_id Id of the item.
	 * @return array<array-key, mixed>
	 */
	public function item( string $item_id ): array {
		return $this->request( 'GET', '/items/' . rawurlencode( $item_id ) );
	}

	/**
	 * Images of an item, and how many it takes.
	 *
	 * @param string $item_id Id of the item.
	 * @return array<array-key, mixed>
	 */
	public function gallery( string $item_id ): array {
		return $this->request( 'GET', self::path( $item_id ) );
	}

	/**
	 * Adds the image of a public address. Stackin answers the image it already has for a known reference.
	 *
	 * @param string $item_id   Id of the item.
	 * @param string $url       Address of the image.
	 * @param string $reference Id the store keeps for the image.
	 * @return array<array-key, mixed>
	 */
	public function add( string $item_id, string $url, string $reference ): array {
		return $this->request(
			'POST',
			self::path( $item_id ) . '/url',
			array(
				'url'                => $url,
				'source'             => self::SOURCE,
				'external_reference' => $reference,
			)
		);
	}

	/**
	 * Makes an image the primary one of its item.
	 *
	 * @param string $item_id  Id of the item.
	 * @param string $image_id Id of the image.
	 */
	public function set_primary( string $item_id, string $image_id ): void {
		$this->send( 'PUT', self::path( $item_id ) . '/' . rawurlencode( $image_id ) . '/primary' );
	}

	/**
	 * Removes an image.
	 *
	 * @param string $item_id  Id of the item.
	 * @param string $image_id Id of the image.
	 */
	public function delete( string $item_id, string $image_id ): void {
		$this->send( 'DELETE', self::path( $item_id ) . '/' . rawurlencode( $image_id ) );
	}

	/**
	 * Path of the images of an item.
	 *
	 * @param string $item_id Id of the item.
	 */
	private static function path( string $item_id ): string {
		return '/items/' . rawurlencode( $item_id ) . '/images';
	}
}
