<?php
/**
 * Reading of an order.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Invoice;

use Stackin\WooCommerce\Buyer\BuyerData;
use Stackin\WooCommerce\Buyer\BuyerFiscalData;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Turns an order of WooCommerce into the facts the mapper reads.
 */
final class OrderReader {

	/**
	 * Takes the sources of the fiscal data.
	 *
	 * @param list<BuyerFiscalData> $sources Where the fiscal data of the buyer can be, the preferred one first.
	 */
	public function __construct( private readonly array $sources ) {}

	/**
	 * Reference of an order at Stackin.
	 *
	 * @param string $account_id Id of the store at Stackin.
	 * @param int    $order_id   Id of the order.
	 */
	public static function reference( string $account_id, int $order_id ): string {
		return "woocommerce:{$account_id}:order:{$order_id}";
	}

	/**
	 * Reads an order.
	 *
	 * @param WC_Order $order      Order.
	 * @param string   $account_id Id of the store at Stackin.
	 */
	public function read( WC_Order $order, string $account_id ): Sale {
		$buyer = $this->buyer( $order );

		return new Sale(
			self::reference( $account_id, $order->get_id() ),
			$order->get_currency(),
			$buyer,
			new Party(
				$order->get_billing_first_name(),
				$order->get_billing_last_name(),
				$order->get_billing_company(),
				$order->get_billing_address_1(),
				$buyer->billing_number,
				$order->get_billing_address_2(),
				$buyer->billing_neighborhood,
				$order->get_billing_city(),
				$order->get_billing_state(),
				$order->get_billing_postcode(),
				$order->get_billing_country()
			),
			new Party(
				$order->get_shipping_first_name(),
				$order->get_shipping_last_name(),
				$order->get_shipping_company(),
				$order->get_shipping_address_1(),
				$buyer->shipping_number,
				$order->get_shipping_address_2(),
				$buyer->shipping_neighborhood,
				$order->get_shipping_city(),
				$order->get_shipping_state(),
				$order->get_shipping_postcode(),
				$order->get_shipping_country()
			),
			$order->get_billing_email(),
			$order->get_billing_phone(),
			self::lines( $order ),
			array_values( array_map( static fn ( $line ): string => (string) $line->get_method_id(), $order->get_shipping_methods() ) ),
			Money::cents( $order->get_shipping_total() ),
			Money::cents( $order->get_discount_total() ),
			Money::cents( $order->get_total_tax() ),
			array() !== $order->get_fees(),
			Money::cents( $order->get_total() ),
			Money::cents( $order->get_total_refunded() ),
			$order->get_payment_method(),
			self::plain( $order->get_payment_method_title() )
		);
	}

	/**
	 * Fiscal data of the buyer: the first source with a valid CPF or CNPJ, else the first one with anything.
	 *
	 * @param WC_Order $order Order.
	 */
	private function buyer( WC_Order $order ): BuyerData {
		$found = array_values( array_filter( array_map( static fn ( BuyerFiscalData $source ): ?BuyerData => $source->read( $order ), $this->sources ) ) );

		foreach ( $found as $buyer ) {
			if ( '' !== $buyer->tax_id ) {
				return $buyer;
			}
		}

		return $found[0] ?? new BuyerData();
	}

	/**
	 * Product lines of an order.
	 *
	 * @param WC_Order $order Order.
	 * @return list<SaleLine>
	 */
	private static function lines( WC_Order $order ): array {
		$lines = array();

		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}

			$product = $item->get_product();
			$lines[] = new SaleLine(
				$item->get_product_id(),
				self::plain( $item->get_name() ),
				(float) $item->get_quantity(),
				Money::cents( $item->get_subtotal() ),
				Money::cents( $item->get_total() ),
				$product instanceof WC_Product && $product->has_weight() ? (string) wc_get_weight( (float) $product->get_weight(), 'kg' ) : ''
			);
		}

		return $lines;
	}

	/**
	 * Text without the tags and the entities that a product or a payment method may have.
	 *
	 * @param string $text Text of WooCommerce.
	 */
	private static function plain( string $text ): string {
		return html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}
}
