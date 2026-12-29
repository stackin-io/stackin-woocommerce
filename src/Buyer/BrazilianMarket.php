<?php
/**
 * Fiscal data kept by Brazilian Market on WooCommerce.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Buyer;

use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the order fields of the plugin Brazilian Market on WooCommerce, also after that plugin is deactivated.
 */
final class BrazilianMarket implements BuyerFiscalData {

	private const PERSON  = '1';
	private const COMPANY = '2';

	private const FIELDS = array(
		'_billing_cpf',
		'_billing_cnpj',
		'_billing_ie',
		'_billing_number',
		'_billing_neighborhood',
		'_shipping_number',
		'_shipping_neighborhood',
	);

	/**
	 * Fiscal data of the buyer of an order, or null when the order has no field of that plugin.
	 *
	 * @param WC_Order $order Order.
	 */
	public function read( WC_Order $order ): ?BuyerData {
		$fields = array();

		foreach ( self::FIELDS as $key ) {
			$value          = $order->get_meta( $key );
			$fields[ $key ] = is_scalar( $value ) ? trim( (string) $value ) : '';
		}

		if ( '' === implode( '', $fields ) ) {
			return null;
		}

		$is_company   = self::is_company( (string) $order->get_meta( '_billing_persontype' ), $fields );
		$typed_tax_id = $is_company ? $fields['_billing_cnpj'] : $fields['_billing_cpf'];
		$typed_ie     = $is_company ? $fields['_billing_ie'] : '';
		$tax_id       = $is_company ? TaxId::cnpj( $typed_tax_id ) : TaxId::cpf( $typed_tax_id );
		$registration = StateRegistration::clean( $typed_ie );
		$invalid      = array();

		if ( '' === $tax_id && '' !== $typed_tax_id ) {
			$invalid[] = BuyerData::TAX_ID;
		}

		if ( '' === $registration && '' !== $typed_ie ) {
			$invalid[] = BuyerData::STATE_REGISTRATION;
		}

		return new BuyerData(
			$tax_id,
			$registration,
			$is_company ? trim( $order->get_billing_company() ) : '',
			$fields['_billing_number'],
			self::neighborhood( $fields['_billing_neighborhood'] ),
			$fields['_shipping_number'],
			self::neighborhood( $fields['_shipping_neighborhood'] ),
			$invalid
		);
	}

	/**
	 * Neighborhood, or empty when it is a single character, which an NF-e refuses.
	 *
	 * @param string $typed What the buyer typed.
	 */
	private static function neighborhood( string $typed ): string {
		return mb_strlen( $typed ) < 2 ? '' : $typed;
	}

	/**
	 * Whether the buyer is a company. A store that sells to only one kind of buyer has no person type, and the filled document tells.
	 *
	 * @param string                $person_type Person type of the order.
	 * @param array<string, string> $fields      Fields of the order.
	 */
	private static function is_company( string $person_type, array $fields ): bool {
		return match ( $person_type ) {
			self::PERSON  => false,
			self::COMPANY => true,
			default       => '' === $fields['_billing_cpf'] && '' !== $fields['_billing_cnpj'],
		};
	}
}
