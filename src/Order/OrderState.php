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
use Stackin\WooCommerce\Invoice\InvoiceState;
use Stackin\WooCommerce\Invoice\ReasonText;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Translates an order to what the panel shows. Nothing about the buyer is in it.
 */
final class OrderState {

	public const RECEIVED        = 'received';
	public const PENDING_PAYMENT = 'pending_payment';
	public const CANCELLED       = 'cancelled';

	private const DRAFTS   = array( 'new', 'auto-draft', 'draft', 'checkout-draft' );
	private const UNPAID   = array( 'pending', 'on-hold', 'failed' );
	private const CLOSED   = array( 'cancelled', 'refunded', 'trash' );
	private const NUMBERS  = 64;
	private const TEXT     = 1000;
	private const INVOICES = 50;
	private const UUID     = '/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD';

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
	 * @param InvoiceState|null $invoice State of its NF-e, null when nothing was done about it.
	 * @param bool              $waits   Whether a paid order waits for the merchant to issue.
	 * @return array<string, mixed>
	 */
	public static function of( WC_Order $order, DateTimeImmutable $read_at, ?InvoiceState $invoice = null, bool $waits = false ): array {
		$number  = mb_substr( trim( (string) $order->get_order_number() ), 0, self::NUMBERS );
		$status  = self::status( $order );
		$reason  = self::reason( $order->get_status() );
		$fix_url = '';
		$next    = 0;

		if ( null !== $invoice && self::tells_more( $invoice, $status ) ) {
			$text    = ReasonText::reason( $invoice );
			$fix_url = ReasonText::fix_url( $invoice, $order );
			$next    = $invoice->next_attempt_at;
			$reason  = '' === $invoice->reason ? null : array( $invoice->reason, $text );

			if ( self::CANCELLED === $status && InvoiceState::AUTHORIZED === $invoice->status ) {
				$reason = array( 'invoice_still_valid', __( 'The order was cancelled or refunded, and its NF-e is still valid. Cancel it at app.stackin.io if it has to be cancelled.', 'stackin-nfe-for-woocommerce' ) );
			}

			if ( InvoiceState::CANCELLED === $invoice->status ) {
				$reason = array( 'invoice_cancelled', __( 'The NF-e was cancelled.', 'stackin-nfe-for-woocommerce' ) );
			}

			$status = InvoiceState::NEEDS_SUPPORT === $invoice->status ? InvoiceState::FAILED : $invoice->status;
		} elseif ( $waits && self::RECEIVED === $status ) {
			$status  = InvoiceState::AWAITING_MANUAL;
			$reason  = array( 'waits_for_click', __( 'The store issues only when someone asks. Choose Issue NF-e now in the actions of the order.', 'stackin-nfe-for-woocommerce' ) );
			$fix_url = $order->get_edit_order_url();
		}

		$pending = InvoiceState::PENDING_FISCAL_MAP === $status ? $invoice->pending_items ?? array() : array();
		$state   = array(
			'external_order_number' => '' === $number ? null : $number,
			'status'                => $status,
			'reason_code'           => $reason[0] ?? null,
			'reason_message'        => isset( $reason[1] ) ? mb_substr( $reason[1], 0, self::TEXT ) : null,
			'fix_url'               => '' === $fix_url || strlen( $fix_url ) > self::TEXT ? null : $fix_url,
			'invoice_ids'           => null === $invoice ? array() : self::invoices( $invoice ),
			'next_attempt_at'       => 0 === $next ? null : gmdate( 'Y-m-d\TH:i:s\Z', $next ),
			'updated_at'            => $read_at->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s.u\Z' ),
		);

		return array() === $pending ? $state : $state + array( 'pending_items' => $pending );
	}

	/**
	 * Whether the state of the NF-e says more than the order. In a closed order only an NF-e that exists, or may exist, does.
	 *
	 * @param InvoiceState $invoice State of the NF-e.
	 * @param string       $status  Status of the order in the panel.
	 */
	private static function tells_more( InvoiceState $invoice, string $status ): bool {
		if ( self::CANCELLED === $status ) {
			return in_array( $invoice->status, array( InvoiceState::AUTHORIZED, InvoiceState::ISSUING, InvoiceState::NEEDS_SUPPORT, InvoiceState::CANCELLED ), true );
		}

		return InvoiceState::RECEIVED !== $invoice->status || '' !== $invoice->reason;
	}

	/**
	 * Ids of the invoices of an order, the oldest first.
	 *
	 * @param InvoiceState $invoice State of the NF-e.
	 * @return list<string>
	 */
	private static function invoices( InvoiceState $invoice ): array {
		$ids = array_filter( array( ...$invoice->past_ids, $invoice->invoice_id ), static fn ( string $id ): bool => 1 === preg_match( self::UUID, $id ) );

		return array_slice( array_values( array_unique( $ids ) ), -self::INVOICES );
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
