<?php
/**
 * One product line of an order.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Invoice;

defined( 'ABSPATH' ) || exit;

/**
 * What was sold in one line. The amounts are in cents.
 */
final class SaleLine {

	/**
	 * Takes the line.
	 *
	 * @param int    $product_id Id of the product, of the parent for a variation. Zero when it was deleted.
	 * @param string $name       Name in the order, which tells the attributes of a variation.
	 * @param float  $quantity   Quantity.
	 * @param int    $subtotal   Price of the whole line before the discount.
	 * @param int    $total      Price of the whole line after the discount.
	 * @param string $weight     Weight of one unit in kilograms, empty when unknown.
	 * @param string $sku        SKU in the store, empty when the product has none.
	 */
	public function __construct(
		public readonly int $product_id,
		public readonly string $name,
		public readonly float $quantity,
		public readonly int $subtotal,
		public readonly int $total,
		public readonly string $weight = '',
		public readonly string $sku = ''
	) {}
}
