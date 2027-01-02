<?php
/**
 * Link between a product and its items at Stackin.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Invoice;

use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps, in the product, the item it has in each company and environment, and the name, SKU and price last seen on each side.
 *
 * @phpstan-type Values array{name?: string, sku?: string, price?: string}
 * @phpstan-type Entry array{id: string, store: Values, stackin: Values}
 */
final class ProductLink {

	public const META = '_stackin_item';

	public const FIELDS = array( 'name', 'sku', 'price' );

	/**
	 * Links of a product by scope. The format that kept one item with its scope is converted.
	 *
	 * @param WC_Product $product Product.
	 * @return array<string, Entry>
	 */
	public static function all( WC_Product $product ): array {
		$kept = $product->get_meta( self::META );

		if ( ! is_array( $kept ) ) {
			return array();
		}

		if ( isset( $kept['scope'], $kept['id'] ) && is_string( $kept['scope'] ) && is_string( $kept['id'] ) ) {
			return '' === $kept['scope'] || '' === $kept['id'] ? array() : array( $kept['scope'] => self::entry( $kept['id'], array(), array() ) );
		}

		$links = array();

		foreach ( $kept as $scope => $link ) {
			if ( is_string( $scope ) && is_array( $link ) && is_string( $link['id'] ?? null ) && '' !== $link['id'] ) {
				$links[ $scope ] = self::entry( $link['id'], self::values_of( $link['store'] ?? null ), self::values_of( $link['stackin'] ?? null ) );
			}
		}

		return $links;
	}

	/**
	 * Link of a product in one scope.
	 *
	 * @param WC_Product $product Product.
	 * @param string     $scope   Company and environment.
	 * @return Entry|null
	 */
	public static function get( WC_Product $product, string $scope ): ?array {
		return self::all( $product )[ $scope ] ?? null;
	}

	/**
	 * Id of the item a product has in a scope, or empty.
	 *
	 * @param WC_Product $product Product.
	 * @param string     $scope   Company and environment.
	 */
	public static function id( WC_Product $product, string $scope ): string {
		return self::get( $product, $scope )['id'] ?? '';
	}

	/**
	 * Keeps the link of a scope. The other scopes stay as they are.
	 *
	 * @param WC_Product $product Product.
	 * @param string     $scope   Company and environment.
	 * @param string     $item_id Id of the item.
	 * @param Values     $store   Values the store had when last compared.
	 * @param Values     $stackin Values the item had when last compared.
	 */
	public static function save( WC_Product $product, string $scope, string $item_id, array $store, array $stackin ): void {
		$links           = self::all( $product );
		$links[ $scope ] = self::entry( $item_id, $store, $stackin );

		$product->update_meta_data( self::META, $links );
		$product->save_meta_data();
	}

	/**
	 * Values of a product as they are compared with its item.
	 *
	 * @param WC_Product $product Product.
	 * @return array{name: string, sku: string, price: string}
	 */
	public static function store_values( WC_Product $product ): array {
		return array(
			'name'  => Text::line( Text::plain( $product->get_name() ), Catalog::DESCRIPTION ),
			'sku'   => Text::line( (string) $product->get_sku(), Catalog::CODE ),
			'price' => $product->is_type( 'variable' ) ? '' : self::price( $product->get_price() ),
		);
	}

	/**
	 * Fields of the store whose value is not the one last seen. A field with no value seen yet is not counted: there is nothing to compare it with.
	 *
	 * @param WC_Product $product Product.
	 * @param Entry      $link    Link of the product in a scope.
	 * @return list<string>
	 */
	public static function changed( WC_Product $product, array $link ): array {
		$current = self::store_values( $product );
		$changed = array();

		foreach ( self::FIELDS as $field ) {
			if ( isset( $link['store'][ $field ] ) && $link['store'][ $field ] !== $current[ $field ] ) {
				$changed[] = $field;
			}
		}

		return $changed;
	}

	/**
	 * Records the values of the store that were never seen, which writes nothing anywhere.
	 *
	 * @param WC_Product $product Product.
	 * @param string     $scope   Company and environment.
	 * @return bool Whether something was recorded.
	 */
	public static function seed( WC_Product $product, string $scope ): bool {
		$link = self::get( $product, $scope );

		if ( null === $link ) {
			return false;
		}

		$store = $link['store'] + self::store_values( $product );

		if ( $store === $link['store'] ) {
			return false;
		}

		self::save( $product, $scope, $link['id'], $store, $link['stackin'] );

		return true;
	}

	/**
	 * Ends the link of a scope, as when the item was deleted.
	 *
	 * @param WC_Product $product Product.
	 * @param string     $scope   Company and environment.
	 */
	public static function forget( WC_Product $product, string $scope ): void {
		$links = self::all( $product );

		unset( $links[ $scope ] );

		if ( array() === $links ) {
			$product->delete_meta_data( self::META );
		} else {
			$product->update_meta_data( self::META, $links );
		}

		$product->save_meta_data();
	}

	/**
	 * Values of an item as they are compared with its product.
	 *
	 * @param CatalogItem $item Item.
	 * @return array{name: string, sku: string, price: string}
	 */
	public static function item_values( CatalogItem $item ): array {
		return array(
			'name'  => $item->name,
			'sku'   => $item->code,
			'price' => self::price( $item->price ),
		);
	}

	/**
	 * Price with two decimal places, empty when there is none.
	 *
	 * @param string|float|int $amount Price in reais.
	 */
	public static function price( string|float|int $amount ): string {
		$cents = Money::cents( $amount );

		return $cents > 0 ? Money::decimal( $cents ) : '';
	}

	/**
	 * Builds a link.
	 *
	 * @param string $item_id Id of the item.
	 * @param Values $store   Values of the store.
	 * @param Values $stackin Values of the item.
	 * @return Entry
	 */
	private static function entry( string $item_id, array $store, array $stackin ): array {
		return array(
			'id'      => $item_id,
			'store'   => $store,
			'stackin' => $stackin,
		);
	}

	/**
	 * Keeps only the known fields, as text.
	 *
	 * @param mixed $values Values read from the meta.
	 * @return Values
	 */
	private static function values_of( mixed $values ): array {
		$kept = array();

		foreach ( self::FIELDS as $field ) {
			if ( is_array( $values ) && is_string( $values[ $field ] ?? null ) ) {
				$kept[ $field ] = $values[ $field ];
			}
		}

		return $kept;
	}
}
