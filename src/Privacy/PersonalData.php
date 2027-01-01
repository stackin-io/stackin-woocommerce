<?php
/**
 * Privacy tools of WordPress.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Privacy;

use Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields;
use Stackin\WooCommerce\Buyer\OwnFields;
use Stackin\WooCommerce\Invoice\InvoiceState;
use Stackin\WooCommerce\Invoice\OrderReader;
use WC_Customer;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Puts what the plugin keeps about a buyer in the export and the erasure of WordPress, and in the anonymization of orders of WooCommerce.
 */
final class PersonalData {

	public const GROUP    = 'stackin-nfe-for-woocommerce';
	public const PAGE     = 10;
	public const POLICY   = 'https://app.stackin.io/privacy';
	public const TERMS    = 'https://app.stackin.io/terms';
	public const PLUGIN   = 'Stackin NF-e for WooCommerce';
	private const SUFFIX  = 'stackin-nfe-orders';
	private const CONTACT = array(
		OwnFields::TAX_ID             => 'other',
		OwnFields::TAXPAYER           => 'other',
		OwnFields::STATE_REGISTRATION => 'other',
	);
	private const ADDRESS = array(
		OwnFields::NUMBER,
		OwnFields::NEIGHBORHOOD,
	);

	/**
	 * Takes the sources of the fiscal data of the buyer.
	 *
	 * @param OrderReader $reader Reads the fiscal data of an order.
	 */
	public function __construct( private readonly OrderReader $reader ) {}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'add_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'add_eraser' ) );
		add_action( 'admin_init', array( $this, 'suggest_policy' ) );
		add_action( 'woocommerce_privacy_remove_order_personal_data', array( $this, 'forget_order' ) );
	}

	/**
	 * Lists the exporter of the plugin.
	 *
	 * @param mixed $exporters Exporters by key.
	 * @return array<string, mixed>
	 */
	public function add_exporter( mixed $exporters ): array {
		$exporters = is_array( $exporters ) ? $exporters : array();

		$exporters[ self::GROUP ] = array(
			'exporter_friendly_name' => __( 'Stackin NF-e orders', 'stackin-nfe-for-woocommerce' ),
			'callback'               => array( $this, 'export' ),
		);

		return $exporters;
	}

	/**
	 * Lists the eraser of the plugin before the ones of WooCommerce, which may change the e-mail of the orders this one looks for.
	 *
	 * @param mixed $erasers Erasers by key.
	 * @return array<string, mixed>
	 */
	public function add_eraser( mixed $erasers ): array {
		$erasers = is_array( $erasers ) ? $erasers : array();

		return array(
			self::GROUP => array(
				'eraser_friendly_name' => __( 'Stackin NF-e orders', 'stackin-nfe-for-woocommerce' ),
				'callback'             => array( $this, 'erase' ),
			),
		) + $erasers;
	}

	/**
	 * Exports what the plugin keeps about the orders of an e-mail, a page of orders at a time.
	 *
	 * @param string $email_address E-mail of the request.
	 * @param int    $page          Page, from 1.
	 * @return array{data: list<array<string, mixed>>, done: bool}
	 */
	public function export( string $email_address, int $page = 1 ): array {
		$orders = $this->orders( $email_address, $page );
		$items  = array();

		foreach ( $orders as $order ) {
			$items[] = array(
				'group_id'          => self::GROUP,
				'group_label'       => __( 'Stackin NF-e', 'stackin-nfe-for-woocommerce' ),
				'group_description' => __( 'What the Stackin NF-e plugin keeps about the orders of this e-mail.', 'stackin-nfe-for-woocommerce' ),
				'item_id'           => self::SUFFIX . '-' . $order->get_id(),
				'data'              => $this->exported( $order ),
			);
		}

		return array(
			'data' => $items,
			'done' => count( $orders ) < self::PAGE,
		);
	}

	/**
	 * Erases what the plugin keeps about the orders of an e-mail, and in the account of the buyer. The access key and the status of each NF-e stay.
	 *
	 * @param string $email_address E-mail of the request.
	 * @param int    $page          Page, from 1.
	 * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
	 */
	public function erase( string $email_address, int $page = 1 ): array {
		$orders   = $this->orders( $email_address, $page );
		$removed  = 0;
		$messages = array();
		$retained = false;

		if ( 1 === $page ) {
			$removed += $this->forget_account( $email_address );
		}

		foreach ( $orders as $order ) {
			$removed += $this->erase_order( $order );
			$state    = InvoiceState::of( $order );

			if ( null !== $state && ( '' !== $state->access_key || '' !== $state->invoice_id ) ) {
				$retained   = true;
				$messages[] = sprintf(
					/* translators: %s: order number. */
					__( 'The access key and the status of the NF-e of order %s were kept: they are a fiscal record that the merchant has to keep.', 'stackin-nfe-for-woocommerce' ),
					$order->get_order_number()
				);
			}
		}

		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => $retained,
			'messages'       => $messages,
			'done'           => count( $orders ) < self::PAGE,
		);
	}

	/**
	 * Drops from an order what the plugin keeps about the buyer: the request of the NF-e and the fields the checkout asked for. It answers how many things went.
	 *
	 * @param WC_Order $order Order.
	 */
	public function erase_order( WC_Order $order ): int {
		$removed = 0;
		$state   = InvoiceState::of( $order );

		if ( null !== $state && '' !== $state->body ) {
			$state->with( array( 'body' => '' ) )->save( $order );
			++$removed;
		}

		foreach ( self::keys() as $key ) {
			if ( '' !== (string) $order->get_meta( $key ) ) {
				$order->delete_meta_data( $key );
				++$removed;
			}
		}

		if ( $removed > 0 ) {
			$order->save_meta_data();
		}

		return $removed;
	}

	/**
	 * Drops the data of the plugin from an order that WooCommerce anonymizes.
	 *
	 * @param WC_Order $order Order.
	 */
	public function forget_order( WC_Order $order ): void {
		$this->erase_order( $order );
	}

	/**
	 * Suggests the text of the privacy policy of the site.
	 */
	public function suggest_policy(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		wp_add_privacy_policy_content( self::PLUGIN, wp_kses_post( wpautop( self::policy() ) ) );
	}

	/**
	 * The text suggested for the privacy policy.
	 */
	public static function policy(): string {
		$policy = sprintf(
			/* translators: 1: link to the privacy policy of Stackin, 2: link to its terms of use. */
			__( 'When an order is paid, or when the merchant asks for it, this store sends the data the NF-e needs to Stackin (https://stackin.io), the service that issues the invoice: the name, CPF or CNPJ, state registration, address, e-mail and phone of the buyer, and the products, quantities, prices, freight, discount and payment method of the order. Stackin issues the NF-e with them and sends it to the tax authority. Read the %1$s and the %2$s of Stackin.', 'stackin-nfe-for-woocommerce' ),
			sprintf( '<a href="%s">%s</a>', esc_url( self::POLICY ), esc_html__( 'privacy policy', 'stackin-nfe-for-woocommerce' ) ),
			sprintf( '<a href="%s">%s</a>', esc_url( self::TERMS ), esc_html__( 'terms of use', 'stackin-nfe-for-woocommerce' ) )
		);

		$kept = __( 'The store keeps, in the order and in the account of the buyer, the CPF or CNPJ, the state registration, and the number and the neighborhood of the address that the checkout asked for. It also keeps the access key and the status of the NF-e. The request sent to Stackin stays in the order, encrypted, only until the outcome is known. When a buyer asks for the erasure of personal data, the store removes these fields and the request, and keeps the access key and the status of the NF-e, because the merchant has to keep the fiscal record.', 'stackin-nfe-for-woocommerce' );

		return sprintf(
			"<h2>%s</h2>\n<p class=\"privacy-policy-tutorial\">%s</p>\n<strong class=\"privacy-policy-tutorial\">%s</strong>\n%s\n\n%s",
			esc_html__( 'Stackin NF-e', 'stackin-nfe-for-woocommerce' ),
			esc_html__( 'Stackin NF-e for WooCommerce sends order data to Stackin to issue invoices. Adjust this text to how the store uses the plugin.', 'stackin-nfe-for-woocommerce' ),
			esc_html__( 'Suggested text:', 'stackin-nfe-for-woocommerce' ),
			$policy,
			esc_html( $kept )
		);
	}

	/**
	 * Meta keys in which WooCommerce keeps the fields of the checkout of the plugin.
	 *
	 * @return list<string>
	 */
	public static function keys(): array {
		$keys = array();

		foreach ( self::CONTACT as $id => $group ) {
			$keys[] = CheckoutFields::get_group_key( $group ) . $id;
		}

		foreach ( array( 'billing', 'shipping' ) as $group ) {
			foreach ( self::ADDRESS as $id ) {
				$keys[] = CheckoutFields::get_group_key( $group ) . $id;
			}
		}

		return $keys;
	}

	/**
	 * Drops the fields of the checkout from the account of the buyer. It answers how many went.
	 *
	 * @param string $email_address E-mail of the buyer.
	 */
	private function forget_account( string $email_address ): int {
		$user = get_user_by( 'email', $email_address );

		if ( ! $user instanceof \WP_User ) {
			return 0;
		}

		$customer = new WC_Customer( $user->ID );
		$removed  = 0;

		foreach ( self::keys() as $key ) {
			if ( '' !== (string) $customer->get_meta( $key ) ) {
				$customer->delete_meta_data( $key );
				++$removed;
			}
		}

		if ( $removed > 0 ) {
			$customer->save_meta_data();
		}

		return $removed;
	}

	/**
	 * A page of the orders of an e-mail, or of the account that has it.
	 *
	 * @param string $email_address E-mail of the request.
	 * @param int    $page          Page, from 1.
	 * @return list<WC_Order>
	 */
	private function orders( string $email_address, int $page ): array {
		$user     = get_user_by( 'email', $email_address );
		$customer = array( $email_address );

		if ( $user instanceof \WP_User ) {
			$customer[] = $user->ID;
		}

		$orders = wc_get_orders(
			array(
				'limit'    => self::PAGE,
				'page'     => max( 1, $page ),
				'customer' => $customer,
				'type'     => 'shop_order',
				'orderby'  => 'ID',
				'order'    => 'ASC',
			)
		);

		if ( ! is_array( $orders ) ) {
			return array();
		}

		return array_values( array_filter( $orders, static fn ( mixed $order ): bool => $order instanceof WC_Order ) );
	}

	/**
	 * The lines of an order in the export.
	 *
	 * @param WC_Order $order Order.
	 * @return list<array{name: string, value: string}>
	 */
	private function exported( WC_Order $order ): array {
		$state = InvoiceState::of( $order );
		$buyer = $this->reader->buyer( $order );
		$lines = array(
			array(
				'name'  => __( 'Order number', 'stackin-nfe-for-woocommerce' ),
				'value' => (string) $order->get_order_number(),
			),
		);
		$shown = array(
			__( 'CPF or CNPJ', 'stackin-nfe-for-woocommerce' )   => $buyer->tax_id,
			__( 'NF-e status', 'stackin-nfe-for-woocommerce' )   => null === $state ? '' : $state->status,
			__( 'NF-e access key', 'stackin-nfe-for-woocommerce' ) => null === $state ? '' : $state->access_key,
		);

		foreach ( $shown as $name => $value ) {
			if ( '' !== $value ) {
				$lines[] = array(
					'name'  => $name,
					'value' => $value,
				);
			}
		}

		return $lines;
	}
}
