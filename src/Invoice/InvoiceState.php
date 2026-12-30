<?php
/**
 * State of the NF-e of an order.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Invoice;

use Stackin\WooCommerce\Connection\Connection;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Where the NF-e of an order stands. It lives in the order, and each change makes a new object.
 */
final class InvoiceState {

	public const META        = '_stackin_invoice';
	public const STATUS_META = '_stackin_invoice_status';
	public const LOOK_META   = '_stackin_invoice_look_at';

	public const RECEIVED           = 'received';
	public const AWAITING_MANUAL    = 'awaiting_manual';
	public const PENDING_FISCAL_MAP = 'pending_fiscal_map';
	public const PENDING_TAX_ID     = 'pending_tax_id';
	public const PENDING_ADDRESS    = 'pending_address';
	public const ISSUING            = 'issuing';
	public const AUTHORIZED         = 'authorized';
	public const REJECTED           = 'rejected';
	public const FAILED             = 'failed';
	public const CANCELLED          = 'cancelled';
	public const NEEDS_SUPPORT      = 'needs_support';

	private const FIXABLE = array( self::PENDING_FISCAL_MAP, self::PENDING_TAX_ID, self::PENDING_ADDRESS );

	/**
	 * Takes the parts.
	 *
	 * @param string                     $company_id      Company the state belongs to.
	 * @param string                     $environment     Environment the state belongs to.
	 * @param string                     $reference       Reference of the order at Stackin. It stays when the store gets another id there.
	 * @param string                     $status          One of the class constants.
	 * @param int                        $attempt         Number in the key of the request. It changes only for another NF-e.
	 * @param int                        $tries           How many times the current step got no answer.
	 * @param bool                       $is_sent         Whether a request left with the key of this attempt.
	 * @param int                        $sent_at         When the request last left.
	 * @param string                     $body            Encrypted request, kept only while it may be sent again.
	 * @param string                     $invoice_id      Id of the invoice at Stackin.
	 * @param string                     $access_key      Access key of the NF-e.
	 * @param string                     $document_id     Document that may exist at the SEFAZ, although Stackin got no answer.
	 * @param list<string>               $past_ids        Ids of the invoices of earlier attempts.
	 * @param string                     $reason          Code of the reason of the status.
	 * @param list<string>               $details         What the reason names.
	 * @param string                     $message         Text of Stackin about the reason.
	 * @param string                     $fix_url         Page of Stackin that solves it.
	 * @param int                        $looks           How many times the plugin looked again by itself at what the merchant has to correct.
	 * @param string                     $asked_for       How the order was when the merchant asked for its NF-e, empty when nobody did.
	 * @param int                        $next_attempt_at When the plugin works on the order again, zero for never.
	 * @param list<array<string, mixed>> $pending_items Products the order waits for, as the panel takes them.
	 */
	public function __construct(
		public readonly string $company_id,
		public readonly string $environment,
		public readonly string $reference,
		public readonly string $status = self::RECEIVED,
		public readonly int $attempt = 1,
		public readonly int $tries = 0,
		public readonly bool $is_sent = false,
		public readonly int $sent_at = 0,
		public readonly string $body = '',
		public readonly string $invoice_id = '',
		public readonly string $access_key = '',
		public readonly string $document_id = '',
		public readonly array $past_ids = array(),
		public readonly string $reason = '',
		public readonly array $details = array(),
		public readonly string $message = '',
		public readonly string $fix_url = '',
		public readonly int $looks = 0,
		public readonly string $asked_for = '',
		public readonly int $next_attempt_at = 0,
		public readonly array $pending_items = array()
	) {}

	/**
	 * State kept in an order, or null when the plugin did nothing about its NF-e. A copy of an order brings the state of the original, which is not its own.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function of( WC_Order $order ): ?self {
		$kept = $order->get_meta( self::META );

		if ( ! is_array( $kept ) || empty( $kept['company_id'] ) || empty( $kept['reference'] ) || ( $kept['order_id'] ?? 0 ) !== $order->get_id() ) {
			return null;
		}

		return new self( ...array_intersect_key( $kept, get_object_vars( new self( '', '', '' ) ) ) );
	}

	/**
	 * Keeps the state in an order.
	 *
	 * @param WC_Order $order Order.
	 */
	public function save( WC_Order $order ): void {
		$order->update_meta_data( self::META, get_object_vars( $this ) + array( 'order_id' => $order->get_id() ) );
		$order->update_meta_data( self::STATUS_META, $this->status );

		if ( $this->waits_for_fix() && $this->next_attempt_at > 0 ) {
			$order->update_meta_data( self::LOOK_META, (string) $this->next_attempt_at );
		} else {
			$order->delete_meta_data( self::LOOK_META );
		}

		$order->save_meta_data();
	}

	/**
	 * The same state after the merchant asks for the NF-e.
	 *
	 * @param WC_Order $order Order.
	 */
	public function asked( WC_Order $order ): self {
		return $this->with(
			array(
				'asked_for' => self::situation( $order ),
				'looks'     => 0,
			)
		);
	}

	/**
	 * Whether the merchant asked for the NF-e of the order as it is now. A payment or a refund after that needs another click.
	 *
	 * @param WC_Order $order Order.
	 */
	public function is_asked( WC_Order $order ): bool {
		return self::situation( $order ) === $this->asked_for;
	}

	/**
	 * Payment and refunds of an order.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function situation( WC_Order $order ): string {
		return ( $order->is_paid() ? 'paid' : 'unpaid' ) . ':' . Money::cents( $order->get_total_refunded() );
	}

	/**
	 * Takes an order out of the second look when its time came and nothing was done about it.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function drop_look( WC_Order $order ): void {
		$look_at = (int) $order->get_meta( self::LOOK_META );

		if ( $look_at > 0 && $look_at <= time() ) {
			$order->delete_meta_data( self::LOOK_META );
			$order->save_meta_data();
		}
	}

	/**
	 * Whether the merchant has to correct something that the plugin can look at again by itself.
	 */
	public function waits_for_fix(): bool {
		return in_array( $this->status, self::FIXABLE, true ) || HeldOrder::COMPANY_NOT_READY === $this->reason;
	}

	/**
	 * The same state with some parts replaced.
	 *
	 * @param array<string, mixed> $parts Parts by name.
	 */
	public function with( array $parts ): self {
		return new self( ...array_merge( get_object_vars( $this ), $parts ) );
	}

	/**
	 * The same state in another status, without what explained the last one.
	 *
	 * @param string               $status One of the class constants.
	 * @param array<string, mixed> $parts  Other parts to replace.
	 */
	public function to( string $status, array $parts = array() ): self {
		return $this->with(
			$parts + array(
				'status'          => $status,
				'reason'          => '',
				'details'         => array(),
				'message'         => '',
				'fix_url'         => '',
				'next_attempt_at' => 0,
				'pending_items'   => array(),
			)
		);
	}

	/**
	 * State of a new NF-e for the same order.
	 */
	public function next_attempt(): self {
		return $this->to(
			self::RECEIVED,
			array(
				'attempt'     => $this->attempt + 1,
				'tries'       => 0,
				'is_sent'     => false,
				'sent_at'     => 0,
				'body'        => '',
				'invoice_id'  => '',
				'access_key'  => '',
				'document_id' => '',
				'past_ids'    => array_values( array_unique( array_filter( array( ...$this->past_ids, $this->invoice_id ) ) ) ),
			)
		);
	}

	/**
	 * Whether the state is of the company and the environment of a connection.
	 *
	 * @param Connection $connection Connection in force.
	 */
	public function belongs_to( Connection $connection ): bool {
		return $this->company_id === $connection->company_id && $this->environment === $connection->environment;
	}
}
