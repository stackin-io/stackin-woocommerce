<?php
/**
 * An order as the mapper reads it.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Invoice;

use Stackin\WooCommerce\Buyer\BuyerData;

defined( 'ABSPATH' ) || exit;

/**
 * The facts of an order that an NF-e depends on. The amounts are in cents.
 */
final class Sale {

	/**
	 * Takes the facts.
	 *
	 * @param string         $reference        Reference of the order at Stackin.
	 * @param string         $currency         Currency of the order.
	 * @param BuyerData      $buyer            Fiscal data of the buyer.
	 * @param Party          $billing          Billing side.
	 * @param Party          $shipping         Shipping side.
	 * @param string         $email            E-mail of the buyer.
	 * @param string         $phone            Phone of the buyer.
	 * @param list<SaleLine> $lines            Product lines.
	 * @param list<string>   $shipping_methods Id of the method of each shipping line.
	 * @param int            $freight          Freight.
	 * @param int            $discount         Discount of the whole order.
	 * @param int            $tax              Taxes the store added to the prices.
	 * @param bool           $has_fees         Whether the order has a fee line.
	 * @param int            $total            What the buyer pays.
	 * @param int            $refunded         What was already refunded.
	 * @param string         $payment_method   Id of the payment method.
	 * @param string         $payment_title    Name of the payment method in the order.
	 */
	public function __construct(
		public readonly string $reference,
		public readonly string $currency,
		public readonly BuyerData $buyer,
		public readonly Party $billing,
		public readonly Party $shipping,
		public readonly string $email,
		public readonly string $phone,
		public readonly array $lines,
		public readonly array $shipping_methods,
		public readonly int $freight,
		public readonly int $discount,
		public readonly int $tax,
		public readonly bool $has_fees,
		public readonly int $total,
		public readonly int $refunded,
		public readonly string $payment_method,
		public readonly string $payment_title
	) {}
}
