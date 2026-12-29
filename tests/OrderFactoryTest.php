<?php
/**
 * Order factory.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Stackin\WooCommerce\Tests\Support\OrderFactory;
use WC_Order;
use WP_UnitTestCase;

/**
 * Covers OrderFactory in the order storage the run asked for.
 */
final class OrderFactoryTest extends WP_UnitTestCase {

	/**
	 * The run uses the storage named in ORDER_STORAGE.
	 */
	public function test_uses_the_storage_of_the_run(): void {
		$this->assertSame( 'legacy' !== getenv( 'ORDER_STORAGE' ), OrderUtil::custom_orders_table_usage_is_enabled() );
	}

	/**
	 * A paid order with two lines and shipping reads back whole.
	 */
	public function test_reads_a_paid_order_back(): void {
		$shirt = OrderFactory::product();
		$mug   = OrderFactory::product(
			array(
				'name'          => 'Caneca',
				'regular_price' => '30.00',
			)
		);

		$id = OrderFactory::paid_order( array( array( $shirt, 2 ), array( $mug, 1 ) ), '15.00' )->get_id();
		wp_cache_flush();
		$order = wc_get_order( $id );

		$this->assertInstanceOf( WC_Order::class, $order );
		$this->assertSame( 'processing', $order->get_status() );
		$this->assertNotNull( $order->get_date_paid() );
		$this->assertSame( array( 'Camiseta', 'Caneca' ), array_values( array_map( static fn ( $item ) => $item->get_name(), $order->get_items() ) ) );
		$this->assertEqualsWithDelta( 130.0, (float) $order->get_subtotal(), 0.001 );
		$this->assertEqualsWithDelta( 15.0, (float) $order->get_shipping_total(), 0.001 );
		$this->assertEqualsWithDelta( 145.0, (float) $order->get_total(), 0.001 );
		$this->assertSame( 'Joinville', $order->get_shipping_city() );
		$this->assertSame( 'legacy' === getenv( 'ORDER_STORAGE' ) ? 'shop_order' : 'shop_order_placehold', get_post_type( $id ) );
	}

	/**
	 * An unpaid order stays pending.
	 */
	public function test_keeps_an_unpaid_order_pending(): void {
		$order = OrderFactory::order( array( array( OrderFactory::product(), 1 ) ) );

		$this->assertSame( 'pending', $order->get_status() );
		$this->assertNull( $order->get_date_paid() );
	}
}
