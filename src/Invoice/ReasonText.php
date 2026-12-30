<?php
/**
 * Texts about the NF-e of an order.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Invoice;

use Stackin\WooCommerce\Connection\Connection;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Says to the merchant where an NF-e stands, what is missing and how to solve it. No text has data of the buyer.
 */
final class ReasonText {

	private const SUPPORT  = 'support@stackin.io';
	private const PRODUCTS = 'https://app.stackin.io/invoices/products';
	private const IN_ORDER = array( HeldOrder::NAME_MISSING, HeldOrder::PAYMENT_METHOD_MISSING, HeldOrder::UNSUPPORTED_CHARACTERS );

	/**
	 * Why the order has its status, or empty when the status says it all.
	 *
	 * @param InvoiceState $state State of the NF-e.
	 */
	public static function reason( InvoiceState $state ): string {
		$details = implode( ', ', $state->details );
		$text    = match ( $state->reason ) {
			HeldOrder::TAX_ID_MISSING             => __( 'The order has no CPF or CNPJ of the buyer. Fill it in the order.', 'stackin-nfe-for-woocommerce' ),
			HeldOrder::TAX_ID_INVALID             => __( 'The CPF or CNPJ of the buyer is not valid. Correct it in the order.', 'stackin-nfe-for-woocommerce' ),
			HeldOrder::STATE_REGISTRATION_INVALID => __( 'The buyer pays ICMS and the state registration is missing or not valid. Correct it in the order.', 'stackin-nfe-for-woocommerce' ),
			/* translators: %s: list of address fields. */
			HeldOrder::ADDRESS_INCOMPLETE         => sprintf( __( 'The address of the buyer lacks: %s. Complete it in the order.', 'stackin-nfe-for-woocommerce' ), self::fields( $state->details ) ),
			/* translators: %s: list of address fields. */
			HeldOrder::ADDRESS_TOO_LONG           => sprintf( __( 'An NF-e takes up to 60 characters in each of these fields: %s. Shorten them in the order.', 'stackin-nfe-for-woocommerce' ), self::fields( $state->details ) ),
			/* translators: %s: list of products. */
			HeldOrder::PRODUCT_NOT_CLASSIFIED     => sprintf( __( 'These products lack a fiscal classification at Stackin: %s. Fill in the NCM and the CFOP in Products and services, at app.stackin.io. A CFOP with only its last three digits, such as 102, works for buyers in any state.', 'stackin-nfe-for-woocommerce' ), $details ),
			/* translators: %s: list of products. */
			HeldOrder::PRODUCT_INACTIVE           => sprintf( __( 'These products are deactivated at Stackin: %s. Reactivate them in Products and services, at app.stackin.io.', 'stackin-nfe-for-woocommerce' ), $details ),
			/* translators: %s: list of products. */
			HeldOrder::PRODUCT_NOT_LISTED         => sprintf( __( 'These products are not in the catalog of Stackin: %s.', 'stackin-nfe-for-woocommerce' ), $details ),
			/* translators: %s: list of products. */
			HeldOrder::PRODUCT_DELETED            => sprintf( __( 'These products were deleted from the store: %s. The plugin cannot tell their fiscal classification, so issue this NF-e at app.stackin.io.', 'stackin-nfe-for-woocommerce' ), $details ),
			/* translators: %s: list of products. */
			HeldOrder::SERVICE_ITEM               => sprintf( __( 'These items are services at Stackin: %s. The plugin does not issue NFS-e, so issue this order at app.stackin.io.', 'stackin-nfe-for-woocommerce' ), $details ),
			HeldOrder::NAME_MISSING               => __( 'The order has no name of the buyer. Fill it in the order.', 'stackin-nfe-for-woocommerce' ),
			HeldOrder::NO_PRODUCTS                => __( 'The order has no product.', 'stackin-nfe-for-woocommerce' ),
			HeldOrder::FOREIGN_CURRENCY           => __( 'The order is not in reais.', 'stackin-nfe-for-woocommerce' ),
			HeldOrder::FOREIGN_BUYER              => __( 'The address of the buyer is not in Brazil. The plugin issues only for buyers in Brazil.', 'stackin-nfe-for-woocommerce' ),
			HeldOrder::HAS_FEES                   => __( 'The order has a fee, and the plugin cannot tell what it is on an NF-e. Issue this order at app.stackin.io.', 'stackin-nfe-for-woocommerce' ),
			HeldOrder::HAS_TAXES                  => __( 'The store added taxes to the prices of the order, and an NF-e of the Simples Nacional has no place for them. Issue this order at app.stackin.io.', 'stackin-nfe-for-woocommerce' ),
			HeldOrder::HAS_REFUNDS                => __( 'The order has a refund. The NF-e was not issued.', 'stackin-nfe-for-woocommerce' ),
			/* translators: %s: list of products. */
			HeldOrder::LINE_WITHOUT_PRICE         => sprintf( __( 'These products have no price in the order: %s. Issue this order at app.stackin.io.', 'stackin-nfe-for-woocommerce' ), $details ),
			HeldOrder::NOTHING_TO_PAY             => __( 'The total of the order is zero.', 'stackin-nfe-for-woocommerce' ),
			HeldOrder::TOTAL_MISMATCH             => __( 'The products, the freight and the discount do not add up to the total of the order.', 'stackin-nfe-for-woocommerce' ),
			HeldOrder::PAYMENT_METHOD_MISSING     => __( 'The order has no payment method. Choose it in the order.', 'stackin-nfe-for-woocommerce' ),
			/* translators: %s: list of fields and products. */
			HeldOrder::UNSUPPORTED_CHARACTERS     => sprintf( __( 'An NF-e does not take some characters of: %s. Correct them in the order.', 'stackin-nfe-for-woocommerce' ), self::fields( $state->details ) ),
			HeldOrder::COMPANY_NOT_READY          => __( 'The company cannot issue NF-e yet. WooCommerce > Settings > Stackin shows what is missing.', 'stackin-nfe-for-woocommerce' ),
			HeldOrder::TAX_REGIME_UNSUPPORTED     => __( 'The plugin issues only for companies of the Simples Nacional and the MEI.', 'stackin-nfe-for-woocommerce' ),
			ApiOutcome::ITEM_REFUSED              => __( 'Stackin refused a product of the order. Correct it in Products and services, at app.stackin.io.', 'stackin-nfe-for-woocommerce' ),
			ApiOutcome::CFOP_REFUSED              => __( 'The CFOP of a product does not fit the state of the buyer. In Products and services, at app.stackin.io, keep only its last three digits, such as 102, and Stackin completes it for each destination.', 'stackin-nfe-for-woocommerce' ),
			ApiOutcome::SEFAZ_REJECTED            => __( 'The SEFAZ rejected the NF-e.', 'stackin-nfe-for-woocommerce' ),
			ApiOutcome::REFUSED                   => __( 'Stackin refused the request.', 'stackin-nfe-for-woocommerce' ),
			ApiOutcome::KEY_REUSED                => __( 'Stackin already received another request for this order, and no NF-e of it was found.', 'stackin-nfe-for-woocommerce' ),
			ApiOutcome::PLAN_LIMIT                => 0 === $state->next_attempt_at
				? __( 'The Stackin account reached its limit, and the NF-e was not issued.', 'stackin-nfe-for-woocommerce' )
				: __( 'The Stackin account reached its limit. The plugin tries again later.', 'stackin-nfe-for-woocommerce' ),
			ApiOutcome::NO_ANSWER                 => __( 'Stackin did not confirm the NF-e yet. The plugin asks again later and does not issue another one.', 'stackin-nfe-for-woocommerce' ),
			Issuer::UNREACHABLE                   => 0 === $state->next_attempt_at
				? __( 'Stackin did not answer, and the NF-e was not sent.', 'stackin-nfe-for-woocommerce' )
				: __( 'Stackin did not answer. The plugin tries again later.', 'stackin-nfe-for-woocommerce' ),
			Issuer::DENIED                        => __( 'The SEFAZ denied the NF-e.', 'stackin-nfe-for-woocommerce' ),
			/* translators: %s: e-mail address. */
			Issuer::NOT_ANSWERED                  => sprintf( __( 'Stackin did not confirm whether this NF-e was issued. The plugin stopped, so as not to issue it twice. Write to %s with the number of the order.', 'stackin-nfe-for-woocommerce' ), self::SUPPORT ),
			default                               => '',
		};

		return trim( "{$text} {$state->message} " . self::next_step( $state ) );
	}

	/**
	 * What to do in the store once the reason is solved, or empty when the plugin goes on by itself or cannot go on.
	 *
	 * @param InvoiceState $state State of the NF-e.
	 */
	private static function next_step( InvoiceState $state ): string {
		if ( HeldOrder::HAS_REFUNDS === $state->reason ) {
			return __( 'To issue it for the whole order anyway, choose Issue NF-e now in the actions of the order.', 'stackin-nfe-for-woocommerce' );
		}

		if ( $state->waits_for_fix() && $state->next_attempt_at > 0 ) {
			return __( 'The plugin looks again by itself for about two days.', 'stackin-nfe-for-woocommerce' );
		}

		if ( $state->waits_for_fix() || in_array( $state->reason, self::IN_ORDER, true ) ) {
			return __( 'Once it is solved, choose the NF-e in the actions of the order.', 'stackin-nfe-for-woocommerce' );
		}

		$can_try = in_array( $state->status, array( InvoiceState::REJECTED, InvoiceState::FAILED ), true ) && HeldOrder::TAX_REGIME_UNSUPPORTED !== $state->reason;

		return $can_try ? __( 'To try again, choose Try the NF-e again in the actions of the order.', 'stackin-nfe-for-woocommerce' ) : '';
	}

	/**
	 * Page where the merchant solves the reason, or empty when no page does.
	 *
	 * @param InvoiceState $state State of the NF-e.
	 * @param WC_Order     $order Order.
	 */
	public static function fix_url( InvoiceState $state, WC_Order $order ): string {
		$is_in_order = in_array( $state->status, array( InvoiceState::PENDING_TAX_ID, InvoiceState::PENDING_ADDRESS ), true ) || in_array( $state->reason, self::IN_ORDER, true );

		return match ( true ) {
			'' !== $state->fix_url                              => $state->fix_url,
			InvoiceState::PENDING_FISCAL_MAP === $state->status => self::PRODUCTS,
			$is_in_order                                        => $order->get_edit_order_url(),
			default                                             => '',
		};
	}

	/**
	 * Note of the order about a new state, or empty when there is nothing to tell.
	 *
	 * @param InvoiceState $state State of the NF-e.
	 */
	public static function note( InvoiceState $state ): string {
		$text = match ( $state->status ) {
			InvoiceState::RECEIVED      => __( 'NF-e: not sent yet.', 'stackin-nfe-for-woocommerce' ),
			InvoiceState::ISSUING       => __( 'NF-e: in progress at Stackin.', 'stackin-nfe-for-woocommerce' ),
			/* translators: %s: access key. */
			InvoiceState::AUTHORIZED    => sprintf( __( 'NF-e: authorized. Access key: %s.', 'stackin-nfe-for-woocommerce' ), $state->access_key ),
			InvoiceState::REJECTED      => __( 'NF-e: rejected.', 'stackin-nfe-for-woocommerce' ),
			InvoiceState::FAILED        => __( 'NF-e: failed.', 'stackin-nfe-for-woocommerce' ),
			InvoiceState::CANCELLED     => __( 'NF-e: cancelled.', 'stackin-nfe-for-woocommerce' ),
			InvoiceState::NEEDS_SUPPORT => __( 'NF-e: outcome unknown.', 'stackin-nfe-for-woocommerce' ),
			default                     => __( 'NF-e: on hold.', 'stackin-nfe-for-woocommerce' ),
		};

		if ( InvoiceState::AUTHORIZED === $state->status && Connection::PRODUCTION !== $state->environment ) {
			$text .= ' ' . __( 'It is a homologation NF-e, without fiscal value.', 'stackin-nfe-for-woocommerce' );
		}

		return trim( $text . ' ' . self::reason( $state ) );
	}

	/**
	 * Names of the fields of the buyer; any other detail stays as it is.
	 *
	 * @param list<string> $details Codes of the fields.
	 */
	private static function fields( array $details ): string {
		$names = array(
			'name'         => __( 'name', 'stackin-nfe-for-woocommerce' ),
			'street'       => __( 'street', 'stackin-nfe-for-woocommerce' ),
			'number'       => __( 'number', 'stackin-nfe-for-woocommerce' ),
			'neighborhood' => __( 'neighborhood', 'stackin-nfe-for-woocommerce' ),
			'city'         => __( 'city', 'stackin-nfe-for-woocommerce' ),
			'state'        => __( 'state', 'stackin-nfe-for-woocommerce' ),
			'zip_code'     => __( 'CEP', 'stackin-nfe-for-woocommerce' ),
		);

		return implode( ', ', array_map( static fn ( string $detail ): string => $names[ $detail ] ?? $detail, $details ) );
	}
}
