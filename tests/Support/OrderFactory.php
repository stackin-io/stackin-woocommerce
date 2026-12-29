<?php
/**
 * Products and orders for the tests.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests\Support;

use WC_Order;
use WC_Order_Item_Shipping;
use WC_Product;
use WC_Product_Simple;

/**
 * Builds products and orders through the WooCommerce CRUD API, so they work in both order storages.
 */
final class OrderFactory {

	public const ADDRESS = array(
		'first_name' => 'Maria',
		'last_name'  => 'Teste',
		'email'      => 'maria@example.com',
		'phone'      => '4733330000',
		'address_1'  => 'Rua das Flores',
		'address_2'  => '',
		'city'       => 'Joinville',
		'state'      => 'SC',
		'postcode'   => '89201-100',
		'country'    => 'BR',
	);

	/**
	 * Saves a simple product.
	 *
	 * @param array<string, mixed> $props Product properties that replace the defaults.
	 */
	public static function product( array $props = array() ): WC_Product {
		$product = new WC_Product_Simple();

		$product->set_props(
			array_merge(
				array(
					'name'          => 'Camiseta',
					'regular_price' => '50.00',
					'weight'        => '0.3',
				),
				$props
			)
		);
		$product->save();

		return $product;
	}

	/**
	 * Saves an unpaid order.
	 *
	 * @param list<array{0: WC_Product, 1: int}> $lines    Product and quantity of each line.
	 * @param string|null                        $shipping Shipping total, null for an order without shipping.
	 * @param array<string, mixed>               $props    Order properties set before the totals.
	 */
	public static function order( array $lines, ?string $shipping = null, array $props = array() ): WC_Order {
		$order = new WC_Order();

		$order->set_address( self::ADDRESS, 'billing' );
		$order->set_address( self::ADDRESS, 'shipping' );
		$order->set_payment_method( 'bacs' );
		$order->set_props( $props );

		foreach ( $lines as [ $product, $quantity ] ) {
			$order->add_product( $product, $quantity );
		}

		if ( null !== $shipping ) {
			$item = new WC_Order_Item_Shipping();
			$item->set_props(
				array(
					'method_title' => 'Entrega',
					'method_id'    => 'flat_rate',
					'total'        => $shipping,
				)
			);
			$order->add_item( $item );
		}

		$order->calculate_totals();
		$order->save();

		return $order;
	}

	/**
	 * Saves an order and pays it, which moves it to processing.
	 *
	 * @param list<array{0: WC_Product, 1: int}> $lines    Product and quantity of each line.
	 * @param string|null                        $shipping Shipping total, null for an order without shipping.
	 * @param array<string, mixed>               $props    Order properties set before the totals.
	 */
	public static function paid_order( array $lines, ?string $shipping = null, array $props = array() ): WC_Order {
		$order = self::order( $lines, $shipping, $props );
		$order->payment_complete( 'test-transaction' );

		return $order;
	}
}
