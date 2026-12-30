<?php
/**
 * Actions of the orders in the admin.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Admin;

use Stackin\WooCommerce\Invoice\InvoiceJob;
use Stackin\WooCommerce\Invoice\InvoiceState;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Lets the merchant issue an NF-e, or try it again, in the order and in the list of orders.
 */
final class OrderActions {

	public const ACTION = 'stackin_issue_nfe';
	public const COUNT  = 'stackin_queued';

	private const CAPABILITY = 'edit_shop_orders';
	private const SCREENS    = array( 'woocommerce_page_wc-orders', 'edit-shop_order' );

	/**
	 * Takes the work of the NF-e.
	 *
	 * @param InvoiceJob $jobs Issues the NF-e.
	 */
	public function __construct( private readonly InvoiceJob $jobs ) {}

	/**
	 * Adds the hooks, for both order storages.
	 */
	public function register(): void {
		add_filter( 'woocommerce_order_actions', array( $this, 'add_action' ), 10, 2 );
		add_action( 'woocommerce_order_action_' . self::ACTION, array( $this, 'ask' ) );
		add_action( 'admin_notices', array( $this, 'render_notice' ) );

		foreach ( self::SCREENS as $screen ) {
			add_filter( "bulk_actions-{$screen}", array( $this, 'add_bulk_action' ) );
			add_filter( "handle_bulk_actions-{$screen}", array( $this, 'ask_many' ), 10, 3 );
		}
	}

	/**
	 * Adds the action to an order that can have an NF-e.
	 *
	 * @param array<string, string> $actions Labels by action.
	 * @param WC_Order|null         $order   Order on the screen.
	 * @return array<string, string>
	 */
	public function add_action( array $actions, ?WC_Order $order = null ): array {
		if ( null === $order || ! $this->jobs->accepts( $order ) ) {
			return $actions;
		}

		$is_again                = in_array( InvoiceState::of( $order )?->status, array( InvoiceState::REJECTED, InvoiceState::FAILED ), true );
		$actions[ self::ACTION ] = $is_again ? __( 'Try the NF-e again', 'stackin-nfe-for-woocommerce' ) : __( 'Issue NF-e now', 'stackin-nfe-for-woocommerce' );

		return $actions;
	}

	/**
	 * Queues the NF-e of an order. WooCommerce has checked the nonce of the order screen.
	 *
	 * @param WC_Order $order Order.
	 */
	public function ask( WC_Order $order ): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$order->add_order_note(
			$this->jobs->ask( $order )
				? __( 'NF-e: asked for. The result comes in a new note.', 'stackin-nfe-for-woocommerce' )
				: __( 'NF-e: not asked for. The store is not connected, or this order cannot have another NF-e.', 'stackin-nfe-for-woocommerce' ),
			0,
			true
		);
	}

	/**
	 * Adds the action to the list of orders.
	 *
	 * @param array<string, string> $actions Labels by action.
	 * @return array<string, string>
	 */
	public function add_bulk_action( array $actions ): array {
		if ( $this->jobs->is_connected() ) {
			$actions[ self::ACTION ] = __( 'Issue NF-e now', 'stackin-nfe-for-woocommerce' );
		}

		return $actions;
	}

	/**
	 * Queues the NF-e of the chosen orders. WordPress has checked the nonce of the list.
	 *
	 * @param string       $url       Where the browser goes next.
	 * @param string       $action    Chosen action.
	 * @param array<mixed> $order_ids Chosen orders.
	 */
	public function ask_many( string $url, string $action, array $order_ids ): string {
		if ( self::ACTION !== $action || ! current_user_can( self::CAPABILITY ) ) {
			return $url;
		}

		$queued = 0;

		foreach ( $order_ids as $order_id ) {
			$order = is_scalar( $order_id ) ? wc_get_order( (int) $order_id ) : false;

			if ( $order instanceof WC_Order && $this->jobs->ask( $order ) ) {
				++$queued;
			}
		}

		return add_query_arg( self::COUNT, $queued, $url );
	}

	/**
	 * Says how many orders of the list were queued.
	 */
	public function render_notice(): void {
		$screen = get_current_screen();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET[ self::COUNT ] ) || null === $screen || ! in_array( $screen->id, self::SCREENS, true ) || ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$queued = absint( wp_unslash( $_GET[ self::COUNT ] ) );
		$text   = 0 === $queued
			? __( 'None of these orders can have an NF-e now.', 'stackin-nfe-for-woocommerce' )
			/* translators: %s: number of orders. */
			: sprintf( _n( 'The NF-e of %s order was asked for. The result comes in the notes of the order.', 'The NF-e of %s orders was asked for. The results come in the notes of each order.', $queued, 'stackin-nfe-for-woocommerce' ), number_format_i18n( $queued ) );

		printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', 0 === $queued ? 'warning' : 'success', esc_html( $text ) );
	}
}
