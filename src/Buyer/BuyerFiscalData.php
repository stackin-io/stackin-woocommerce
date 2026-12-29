<?php
/**
 * Reader of the fiscal data of a buyer.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Buyer;

use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * A place where a checkout keeps the fiscal data of the buyer.
 */
interface BuyerFiscalData {

	/**
	 * Fiscal data of the buyer of an order, or null when this place has none.
	 *
	 * @param WC_Order $order Order.
	 */
	public function read( WC_Order $order ): ?BuyerData;
}
