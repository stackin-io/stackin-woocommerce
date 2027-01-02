<?php
/**
 * Items of the products at Stackin.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Invoice;

use Stackin\WooCommerce\Connection\Api;
use Stackin\WooCommerce\Connection\Connection;
use Stackin\WooCommerce\Images\ImageJob;
use Stackin\WooCommerce\Vendor\Stackin\Errors\ApiError;
use Stackin\WooCommerce\Vendor\Stackin\Errors\ItemAlreadyExistsError;
use Stackin\WooCommerce\Vendor\Stackin\Items;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Finds the catalog item of each product, and creates the ones that are missing without any fiscal code: the merchant classifies them at Stackin.
 */
final class Catalog {

	public const META = '_stackin_item';

	private const SOURCE      = 'woocommerce';
	private const CODE        = 60;
	private const DESCRIPTION = 120;

	/**
	 * Takes the calls to the API.
	 *
	 * @param Api $api Calls to the API.
	 */
	public function __construct( private readonly Api $api ) {}

	/**
	 * Item of each product, by product id.
	 *
	 * @param list<SaleLine> $lines      Product lines of an order.
	 * @param string         $account_id Id of the store at Stackin.
	 * @param Connection     $connection Connection in force.
	 * @return array<int, CatalogItem>
	 */
	public function items( array $lines, string $account_id, Connection $connection ): array {
		$items = array();

		foreach ( array_unique( array_column( $lines, 'product_id' ) ) as $product_id ) {
			$product = wc_get_product( $product_id );

			if ( $product instanceof WC_Product ) {
				$items[ $product_id ] = $this->item( $product, $account_id, $connection );
			}
		}

		return $items;
	}

	/**
	 * Item of one product: the known one, the one with its reference, or a new one.
	 *
	 * @param WC_Product $product    Product, never a variation.
	 * @param string     $account_id Id of the store at Stackin.
	 * @param Connection $connection Connection in force.
	 */
	private function item( WC_Product $product, string $account_id, Connection $connection ): CatalogItem {
		$known = $this->get( self::known_id( $product, $connection ) );

		if ( null !== $known ) {
			return $known;
		}

		$reference = "woocommerce:{$account_id}:product:{$product->get_id()}";
		$item      = $this->find( $reference ) ?? $this->create( $product, $reference );

		$product->update_meta_data(
			self::META,
			array(
				'scope' => self::scope( $connection ),
				'id'    => $item->id,
			)
		);
		$product->save_meta_data();
		ImageJob::product_linked( $product->get_id() );

		return $item;
	}

	/**
	 * Id of the item that a product already has in the company and the environment of the connection, or empty.
	 *
	 * @param WC_Product $product    Product.
	 * @param Connection $connection Connection in force.
	 */
	public static function known_id( WC_Product $product, Connection $connection ): string {
		$kept = $product->get_meta( self::META );

		return is_array( $kept ) && ( $kept['scope'] ?? '' ) === self::scope( $connection ) ? (string) ( $kept['id'] ?? '' ) : '';
	}

	/**
	 * Company and environment an item belongs to.
	 *
	 * @param Connection $connection Connection in force.
	 */
	private static function scope( Connection $connection ): string {
		return "{$connection->company_id}:{$connection->environment}";
	}

	/**
	 * Item by its id, or null when it was deleted.
	 *
	 * @param string $id Id of the item.
	 * @throws ApiError When Stackin refuses to answer.
	 */
	private function get( string $id ): ?CatalogItem {
		if ( '' === $id ) {
			return null;
		}

		try {
			return CatalogItem::from_array( $this->api->call( Items::class, static fn ( Items $client ): array => $client->get( $id ) ) );
		} catch ( ApiError $error ) {
			if ( 404 === $error->statusCode ) {
				return null;
			}

			throw $error;
		}
	}

	/**
	 * Item by its reference, active or not.
	 *
	 * @param string $reference Reference of the product.
	 */
	private function find( string $reference ): ?CatalogItem {
		foreach ( array( true, false ) as $is_active ) {
			$page = $this->api->call( Items::class, static fn ( Items $client ): array => $client->list( search: $reference, isActive: $is_active ) );

			foreach ( is_array( $page['data'] ?? null ) ? $page['data'] : array() as $item ) {
				if ( is_array( $item ) && ( $item['external_reference'] ?? null ) === $reference ) {
					return CatalogItem::from_array( $item );
				}
			}
		}

		return null;
	}

	/**
	 * Creates an item. Another item may already have the code of the product, and then the new one goes without it.
	 *
	 * @param WC_Product $product   Product.
	 * @param string     $reference Reference of the product.
	 */
	private function create( WC_Product $product, string $reference ): CatalogItem {
		$code = Text::line( (string) $product->get_sku(), self::CODE );

		try {
			return $this->save( $product, $reference, '' === $code ? null : $code );
		} catch ( ItemAlreadyExistsError ) {
			return $this->save( $product, $reference, null );
		}
	}

	/**
	 * Sends an item.
	 *
	 * @param WC_Product  $product   Product.
	 * @param string      $reference Reference of the product.
	 * @param string|null $code      Code of the item.
	 */
	private function save( WC_Product $product, string $reference, ?string $code ): CatalogItem {
		$name  = Text::line( Text::plain( $product->get_name() ), self::DESCRIPTION );
		$price = Money::cents( $product->get_price() );
		$saved = $this->api->call(
			Items::class,
			static fn ( Items $client ): array => $client->create(
				'product',
				$name,
				$code,
				$price > 0 ? Money::decimal( $price ) : null,
				source: self::SOURCE,
				externalReference: $reference
			)
		);

		return CatalogItem::from_array( $saved );
	}
}
