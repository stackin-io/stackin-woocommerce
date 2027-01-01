<?php
/**
 * The authorized NF-e on the order screen.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Admin;

use Closure;
use RuntimeException;
use Stackin\WooCommerce\Connection\Api;
use Stackin\WooCommerce\Connection\ConnectionStore;
use Stackin\WooCommerce\Invoice\InvoiceState;
use Stackin\WooCommerce\Vendor\Stackin\DocumentType;
use Stackin\WooCommerce\Vendor\Stackin\Errors\ApiError;
use Stackin\WooCommerce\Vendor\Stackin\Errors\ConnectionFailedError;
use Stackin\WooCommerce\Vendor\Stackin\Invoice;
use WC_Order;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Shows the number, the series and the access key of an authorized NF-e, and hands the DANFE to the merchant.
 */
final class OrderInvoice {

	public const DOWNLOAD = 'stackin_download_danfe';

	private const CAPABILITY = 'edit_shop_orders';
	private const BOX        = 'stackin-nfe-invoice';
	private const SCRIPT     = 'stackin-nfe-invoice';
	private const KEY        = '/^\d{44}$/D';
	private const COPY       = "document.addEventListener('click',function(e){var b=e.target.closest('[data-stackin-copy]');if(!b){return;}var f=document.getElementById(b.getAttribute('data-stackin-copy'));if(!f){return;}f.select();try{document.execCommand('copy');}catch(x){}});";

	/**
	 * Takes what it needs to read the connection and call the API.
	 *
	 * @param ConnectionStore $store Storage of the connection.
	 * @param Api             $api    Calls to the API.
	 * @param Closure|null    $sender Writes the PDF to the browser; the tests replace it.
	 */
	public function __construct(
		private readonly ConnectionStore $store,
		private readonly Api $api,
		private readonly ?Closure $sender = null
	) {}

	/**
	 * Adds the hooks, for both order storages.
	 */
	public function register(): void {
		add_action( 'add_meta_boxes', array( $this, 'add_box' ), 10, 2 );
		add_action( 'admin_post_' . self::DOWNLOAD, array( $this, 'handle_download' ) );
	}

	/**
	 * Adds the box to the screen of an order with an authorized NF-e.
	 *
	 * @param string $post_type Type of the screen.
	 * @param mixed  $subject   Order of the screen, its post in the legacy storage, or what another screen passes.
	 */
	public function add_box( string $post_type = '', mixed $subject = null ): void {
		$order = $subject instanceof WP_Post ? wc_get_order( $subject->ID ) : $subject;

		if ( ! $order instanceof WC_Order || '' === self::authorized_key( $order ) ) {
			return;
		}

		add_meta_box( self::BOX, __( 'NF-e', 'stackin-nfe-for-woocommerce' ), array( $this, 'render' ), wc_get_page_screen_id( 'shop-order' ), 'side', 'default' );
	}

	/**
	 * Prints the box. It stays empty until the NF-e is authorized.
	 *
	 * @param WC_Order|WP_Post $subject Order of the screen, or its post in the legacy storage.
	 */
	public function render( WC_Order|WP_Post $subject ): void {
		$order = $subject instanceof WC_Order ? $subject : wc_get_order( $subject->ID );

		if ( ! $order instanceof WC_Order || ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$access_key = self::authorized_key( $order );

		if ( '' === $access_key ) {
			return;
		}

		wp_register_script( self::SCRIPT, false, array(), '1', true );
		wp_enqueue_script( self::SCRIPT );
		wp_add_inline_script( self::SCRIPT, self::COPY );

		$field = 'stackin-nfe-key-' . $order->get_id();
		$state = InvoiceState::of( $order );

		printf(
			'<p><strong>%1$s</strong> %2$s<br><strong>%3$s</strong> %4$s</p>',
			esc_html__( 'Number:', 'stackin-nfe-for-woocommerce' ),
			esc_html( (string) self::number( $access_key ) ),
			esc_html__( 'Series:', 'stackin-nfe-for-woocommerce' ),
			esc_html( (string) self::series( $access_key ) )
		);
		printf(
			'<p><label for="%1$s"><strong>%2$s</strong></label><input type="text" id="%1$s" class="widefat" value="%3$s" readonly onfocus="this.select()"></p><p><button type="button" class="button" data-stackin-copy="%1$s">%4$s</button>',
			esc_attr( $field ),
			esc_html__( 'Access key', 'stackin-nfe-for-woocommerce' ),
			esc_attr( $access_key ),
			esc_html__( 'Copy the access key', 'stackin-nfe-for-woocommerce' )
		);

		if ( null !== $state && $this->can_download( $state ) ) {
			printf(
				' <a class="button button-primary" href="%1$s">%2$s</a>',
				esc_url( $this->download_url( $order ) ),
				esc_html__( 'Download DANFE (PDF)', 'stackin-nfe-for-woocommerce' )
			);
		}

		echo '</p>';
	}

	/**
	 * Sends the DANFE of an order to the browser.
	 */
	public function handle_download(): void {
		$order_id = isset( $_GET['order_id'] ) ? absint( wp_unslash( $_GET['order_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		check_admin_referer( self::DOWNLOAD . $order_id );

		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to download this DANFE.', 'stackin-nfe-for-woocommerce' ), '', array( 'response' => 403 ) );
		}

		$order = wc_get_order( $order_id );
		$state = $order instanceof WC_Order ? InvoiceState::of( $order ) : null;

		if ( null === $state || ! $order instanceof WC_Order || '' === self::authorized_key( $order ) || ! $this->can_download( $state ) ) {
			wp_die( esc_html__( 'This order has no authorized NF-e to download.', 'stackin-nfe-for-woocommerce' ), '', array( 'response' => 404 ) );
		}

		$pdf = $this->fetch( $state->access_key );

		if ( null === $pdf ) {
			wp_die( esc_html__( 'Stackin could not deliver the DANFE now. Try again in a moment.', 'stackin-nfe-for-woocommerce' ), '', array( 'response' => 502 ) );
		}

		$this->send( $pdf, 'danfe-' . $state->access_key . '.pdf' );
	}

	/**
	 * Address that downloads the DANFE of an order.
	 *
	 * @param WC_Order $order Order.
	 */
	public function download_url( WC_Order $order ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'   => self::DOWNLOAD,
					'order_id' => $order->get_id(),
				),
				admin_url( 'admin-post.php' )
			),
			self::DOWNLOAD . $order->get_id()
		);
	}

	/**
	 * Access key of an authorized NF-e, empty when the order has none.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function authorized_key( WC_Order $order ): string {
		$state = InvoiceState::of( $order );

		if ( null === $state || InvoiceState::AUTHORIZED !== $state->status || 1 !== preg_match( self::KEY, $state->access_key ) ) {
			return '';
		}

		return $state->access_key;
	}

	/**
	 * Number of the NF-e, which the access key carries.
	 *
	 * @param string $access_key Access key of 44 digits.
	 */
	public static function number( string $access_key ): int {
		return (int) substr( $access_key, 25, 9 );
	}

	/**
	 * Series of the NF-e, which the access key carries.
	 *
	 * @param string $access_key Access key of 44 digits.
	 */
	public static function series( string $access_key ): int {
		return (int) substr( $access_key, 22, 3 );
	}

	/**
	 * Whether the store that issued the NF-e is the one connected now.
	 *
	 * @param InvoiceState $state State of the NF-e.
	 */
	private function can_download( InvoiceState $state ): bool {
		$connection = $this->store->get();

		return null !== $connection && $state->belongs_to( $connection );
	}

	/**
	 * Asks Stackin for the PDF.
	 *
	 * @param string $access_key Access key of the NF-e.
	 * @return string|null Bytes of the PDF, null when Stackin did not deliver one.
	 */
	private function fetch( string $access_key ): ?string {
		try {
			$pdf = $this->api->call( Invoice::class, static fn ( Invoice $client ): string => $client->pdf( $access_key, DocumentType::NFE ) );
		} catch ( ApiError | ConnectionFailedError | RuntimeException ) {
			return null;
		}

		return str_starts_with( $pdf, '%PDF' ) ? $pdf : null;
	}

	/**
	 * Writes the PDF as a download and ends the request.
	 *
	 * @param string $pdf  Bytes of the PDF.
	 * @param string $name File name.
	 */
	private function send( string $pdf, string $name ): void {
		if ( null !== $this->sender ) {
			( $this->sender )( $pdf, $name );

			return;
		}

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		header( 'Content-Length: ' . strlen( $pdf ) );
		header( 'X-Content-Type-Options: nosniff' );

		echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		exit;
	}
}
