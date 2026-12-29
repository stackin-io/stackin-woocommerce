<?php
/**
 * State of an order in the Stackin panel.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Order;

use DateTimeImmutable;
use DateTimeZone;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Translates an order to what the panel shows. Nothing about the buyer is in it.
 */
final class OrderState {

	public const RECEIVED        = 'received';
	public const PENDING_PAYMENT = 'pending_payment';
	public const CANCELLED       = 'cancelled';

	private const DRAFTS  = array( 'new', 'auto-draft', 'draft', 'checkout-draft' );
	private const UNPAID  = array( 'pending', 'on-hold', 'failed' );
	private const CLOSED  = array( 'cancelled', 'refunded', 'trash' );
	private const NUMBERS = 64;

	/**
	 * Whether the order is a sale: not a draft, and not another kind of order.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function is_reported( WC_Order $order ): bool {
		return 'shop_order' === $order->get_type() && ! in_array( $order->get_status(), self::DRAFTS, true );
	}

	/**
	 * The whole state, as the API takes it.
	 *
	 * @param WC_Order          $order   Order.
	 * @param DateTimeImmutable $read_at When the order was read.
	 * @return array<string, mixed>
	 */
	public static function of( WC_Order $order, DateTimeImmutable $read_at ): array {
		$number = mb_substr( trim( (string) $order->get_order_number() ), 0, self::NUMBERS );
		$reason = self::reason( $order->get_status() );

		return array(
			'external_order_number' => '' === $number ? null : $number,
			'status'                => self::status( $order ),
			'reason_code'           => $reason[0] ?? null,
			'reason_message'        => $reason[1] ?? null,
			'fix_url'               => null,
			'invoice_ids'           => array(),
			'next_attempt_at'       => null,
			'updated_at'            => $read_at->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s.u\Z' ),
		);
	}

	/**
	 * Status of the order in the panel. A status added by another plugin counts by its payment.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function status( WC_Order $order ): string {
		$status = $order->get_status();

		return match ( true ) {
			in_array( $status, self::CLOSED, true ) => self::CANCELLED,
			in_array( $status, self::UNPAID, true ) => self::PENDING_PAYMENT,
			$order->is_paid(), null !== $order->get_date_paid() => self::RECEIVED,
			default => self::PENDING_PAYMENT,
		};
	}

	/**
	 * Code and text that tell apart orders with the same status in the panel.
	 *
	 * @param string $status Status in WooCommerce.
	 * @return array{0: string, 1: string}|null
	 */
	private static function reason( string $status ): ?array {
		return match ( $status ) {
			'failed'   => array( 'payment_failed', __( 'The payment failed.', 'stackin-nfe-for-woocommerce' ) ),
			'refunded' => array( 'refunded', __( 'The order was refunded.', 'stackin-nfe-for-woocommerce' ) ),
			'trash'    => array( 'trashed', __( 'The order was moved to the trash.', 'stackin-nfe-for-woocommerce' ) ),
			default    => null,
		};
	}
}
