<?php
/**
 * Reading of an order.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests\Invoice;

use Stackin\WooCommerce\Buyer\BrazilianMarket;
use Stackin\WooCommerce\Buyer\OwnFields;
use Stackin\WooCommerce\Invoice\CatalogItem;
use Stackin\WooCommerce\Invoice\OrderMapper;
use Stackin\WooCommerce\Invoice\OrderReader;
use Stackin\WooCommerce\Invoice\Sale;
use Stackin\WooCommerce\Tests\Support\OrderFactory;
use WC_Coupon;
use WC_Order;
use WC_Order_Item_Fee;
use WC_Order_Item_Shipping;
use WC_Order_Item_Tax;
use WC_Product_Attribute;
use WC_Product_Variable;
use WC_Product_Variation;
use WP_UnitTestCase;

/**
 * Covers OrderReader, and the mapper on orders of WooCommerce.
 */
final class OrderReaderTest extends WP_UnitTestCase {

	/**
	 * A store in Brazil.
	 */
	public function set_up(): void {
		parent::set_up();

		update_option( 'woocommerce_currency', 'BRL' );
		update_option( 'woocommerce_weight_unit', 'kg' );
	}

	/**
	 * The facts of an order, with the fiscal data of another plugin.
	 */
	public function test_reads_an_order(): void {
		$shirt = OrderFactory::product();
		$order = $this->identified( OrderFactory::paid_order( array( array( $shirt, 2 ) ), '20.00' ) );

		$sale = self::read( $order );

		$this->assertSame( "woocommerce:loja:order:{$order->get_id()}", $sale->reference );
		$this->assertSame( '52998224725', $sale->buyer->tax_id );
		$this->assertSame( 'Maria Teste', $sale->billing->full_name() );
		$this->assertSame( '100', $sale->billing->number );
		$this->assertSame( 'Centro', $sale->billing->neighborhood );
		$this->assertSame( 'SC', $sale->billing->state );
		$this->assertSame( array( 'flat_rate' ), $sale->shipping_methods );
		$this->assertSame( array( 2000, 0, 0, 12000 ), array( $sale->freight, $sale->discount, $sale->tax, $sale->total ) );
		$this->assertFalse( $sale->has_fees );
		$this->assertSame( 'bacs', $sale->payment_method );
		$this->assertCount( 1, $sale->lines );
		$this->assertSame( $shirt->get_id(), $sale->lines[0]->product_id );
		$this->assertSame( 'Camiseta', $sale->lines[0]->name );
		$this->assertSame( array( 10000, 10000 ), array( $sale->lines[0]->subtotal, $sale->lines[0]->total ) );
		$this->assertSame( '0.3', $sale->lines[0]->weight );
		$this->assertSame( $shirt->get_sku(), $sale->lines[0]->sku );
	}

	/**
	 * A buyer without fiscal data reads as empty.
	 */
	public function test_reads_an_order_without_fiscal_data(): void {
		$sale = self::read( OrderFactory::paid_order( array( array( OrderFactory::product(), 1 ) ) ) );

		$this->assertSame( '', $sale->buyer->tax_id );
	}

	/**
	 * The source with a valid document wins over the first one.
	 */
	public function test_prefers_the_valid_document(): void {
		$order = $this->identified( OrderFactory::order( array( array( OrderFactory::product(), 1 ) ) ) );
		OwnFields::service()->persist_field_for_order( OwnFields::TAX_ID, '111.111.111-11', $order, 'other', false );
		$order->save();

		$this->assertSame( '52998224725', self::read( $order )->buyer->tax_id );
	}

	/**
	 * Names lose the markup of the store.
	 */
	public function test_reads_names_without_markup(): void {
		$order = OrderFactory::order( array( array( OrderFactory::product( array( 'name' => 'Cama &amp; mesa <b>azul</b>' ) ), 1 ) ) );

		$this->assertSame( 'Cama & mesa azul', self::read( $order )->lines[0]->name );
	}

	/**
	 * A variation is the item of its parent, with the name and the weight of its own.
	 */
	public function test_reads_a_variation(): void {
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( 'Cor' );
		$attribute->set_options( array( 'Azul', 'Verde' ) );
		$attribute->set_variation( true );
		$parent = new WC_Product_Variable();
		$parent->set_name( 'Camiseta' );
		$parent->set_attributes( array( $attribute ) );
		$parent->save();
		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_attributes( array( 'cor' => 'Azul' ) );
		$variation->set_regular_price( '40.00' );
		$variation->set_weight( '0.25' );
		$variation->save();

		$line = self::read( OrderFactory::order( array( array( new WC_Product_Variation( $variation->get_id() ), 1 ) ) ) )->lines[0];

		$this->assertSame( $parent->get_id(), $line->product_id );
		$this->assertSame( 'Camiseta - Azul', $line->name );
		$this->assertSame( '0.25', $line->weight );
	}

	/**
	 * Weights go in kilograms whatever the store uses.
	 */
	public function test_converts_the_weight(): void {
		update_option( 'woocommerce_weight_unit', 'g' );
		$order = OrderFactory::order( array( array( OrderFactory::product( array( 'weight' => '250' ) ), 1 ) ) );

		$this->assertSame( '0.25', self::read( $order )->lines[0]->weight );
	}

	/**
	 * A deleted product leaves no id.
	 */
	public function test_reads_a_deleted_product(): void {
		$product = OrderFactory::product();
		$order   = OrderFactory::order( array( array( $product, 1 ) ) );
		$product->delete( true );
		wp_cache_flush();

		$line = self::read( new WC_Order( $order->get_id() ) )->lines[0];

		$this->assertSame( 0, $line->product_id );
		$this->assertSame( 'Camiseta', $line->name );
	}

	/**
	 * Fees and taxes of the store are seen.
	 */
	public function test_sees_fees_and_taxes(): void {
		$order = OrderFactory::order( array( array( OrderFactory::product(), 1 ) ) );
		$fee   = new WC_Order_Item_Fee();
		$fee->set_props(
			array(
				'name'  => 'Embalagem',
				'total' => '5.00',
			)
		);
		$order->add_item( $fee );
		$tax = new WC_Order_Item_Tax();
		$tax->set_tax_total( '3.10' );
		$order->add_item( $tax );
		$order->set_cart_tax( '3.10' );
		$order->save();

		$sale = self::read( $order );

		$this->assertTrue( $sale->has_fees );
		$this->assertSame( 310, $sale->tax );
	}

	/**
	 * A partial refund is seen.
	 */
	public function test_sees_a_refund(): void {
		$order = OrderFactory::paid_order( array( array( OrderFactory::product(), 2 ) ) );
		wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => '50.00',
			)
		);

		$this->assertSame( 5000, self::read( new WC_Order( $order->get_id() ) )->refunded );
	}

	/**
	 * The amounts of the request add up to what the buyer paid.
	 *
	 * @dataProvider sales
	 *
	 * @param list<array{0: string, 1: int}> $products Price and quantity of each line.
	 * @param string|null                    $discount Percentage of the coupon.
	 * @param list<string>                   $freights Cost of each shipping line.
	 */
	public function test_adds_up_to_the_order( array $products, ?string $discount, array $freights ): void {
		$lines = array_map(
			static fn ( array $line ): array => array( OrderFactory::product( array( 'regular_price' => $line[0] ) ), $line[1] ),
			$products
		);
		$order = $this->identified( OrderFactory::order( $lines ) );

		foreach ( $freights as $cost ) {
			$shipping = new WC_Order_Item_Shipping();
			$shipping->set_props(
				array(
					'method_id' => '0' === $cost ? 'free_shipping' : 'flat_rate',
					'total'     => $cost,
				)
			);
			$order->add_item( $shipping );
		}

		if ( null !== $discount ) {
			$coupon = new WC_Coupon();
			$coupon->set_code( 'desconto' );
			$coupon->set_discount_type( 'percent' );
			$coupon->set_amount( (float) $discount );
			$coupon->save();
			$order->apply_coupon( 'desconto' );
		}

		$order->calculate_totals();
		$order->save();

		$sale  = self::read( $order );
		$items = array();

		foreach ( $sale->lines as $line ) {
			$items[ $line->product_id ] = new CatalogItem( "item-{$line->product_id}", 'product', '61091000', '5102' );
		}

		$body  = ( new OrderMapper() )->body( $sale, $items );
		$total = 0.0;

		foreach ( $body['items'] as $line ) {
			$product = $line['product'];
			$total  += round( (float) $line['unit_price'] * $product['quantity'], 2 ) + ( $product['freight'] ?? 0 ) - ( $product['discount'] ?? 0 );
		}

		$paid = (string) $order->get_total();
		$this->assertSame( array( $paid, $paid ), array( number_format( $total, 2, '.', '' ), $body['payments'][0]['amount'] ) );
	}

	/**
	 * Sales with uneven cents.
	 *
	 * @return array<string, array{0: list<array{0: string, 1: int}>, 1: string|null, 2: list<string>}>
	 */
	public static function sales(): array {
		return array(
			'plain'              => array( array( array( '19.90', 3 ) ), null, array() ),
			'coupon'             => array( array( array( '19.99', 3 ), array( '7.77', 1 ), array( '0.35', 7 ) ), '15', array( '12.34' ) ),
			'free shipping'      => array( array( array( '33.33', 1 ), array( '10.01', 2 ) ), '10', array( '0' ) ),
			'two shipping lines' => array( array( array( '5.55', 5 ), array( '1.99', 3 ) ), null, array( '7.01', '3.33' ) ),
		);
	}

	/**
	 * Reads an order of the store named loja.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function read( WC_Order $order ): Sale {
		return ( new OrderReader( array( new OwnFields(), new BrazilianMarket() ) ) )->read( $order, 'loja' );
	}

	/**
	 * Gives an order the fields of Brazilian Market.
	 *
	 * @param WC_Order $order Order.
	 */
	private function identified( WC_Order $order ): WC_Order {
		foreach ( array(
			'_billing_cpf'           => '529.982.247-25',
			'_billing_number'        => '100',
			'_billing_neighborhood'  => 'Centro',
			'_shipping_number'       => '100',
			'_shipping_neighborhood' => 'Centro',
		) as $key => $value ) {
			$order->update_meta_data( $key, $value );
		}

		$order->save();

		return $order;
	}
}
