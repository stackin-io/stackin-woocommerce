<?php
/**
 * Fiscal data typed in the fields of this plugin.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Buyer;

use Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields;
use Automattic\WooCommerce\Blocks\Package;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the order fields that both checkouts of this plugin store through the additional fields of WooCommerce.
 */
final class OwnFields implements BuyerFiscalData {

	public const TAX_ID             = 'stackin/tax-id';
	public const TAXPAYER           = 'stackin/icms-taxpayer';
	public const STATE_REGISTRATION = 'stackin/state-registration';
	public const NUMBER             = 'stackin/number';
	public const NEIGHBORHOOD       = 'stackin/neighborhood';

	/**
	 * Fiscal data of the buyer of an order, or null when the order has none of these fields.
	 *
	 * @param WC_Order $order Order.
	 */
	public function read( WC_Order $order ): ?BuyerData {
		$typed = array(
			self::TAX_ID             => self::typed( $order, self::TAX_ID, 'other' ),
			self::TAXPAYER           => self::typed( $order, self::TAXPAYER, 'other' ),
			self::STATE_REGISTRATION => self::typed( $order, self::STATE_REGISTRATION, 'other' ),
			'billing_number'         => self::typed( $order, self::NUMBER, 'billing' ),
			'billing_neighborhood'   => self::typed( $order, self::NEIGHBORHOOD, 'billing' ),
			'shipping_number'        => self::typed( $order, self::NUMBER, 'shipping' ),
			'shipping_neighborhood'  => self::typed( $order, self::NEIGHBORHOOD, 'shipping' ),
		);

		return '' === implode( '', $typed ) ? null : self::from_typed( $typed, $order->get_billing_company() );
	}

	/**
	 * Checks and cleans what the buyer typed. Who says to be an ICMS taxpayer has to give the state registration.
	 *
	 * @param array<string, string> $typed        Values by field: the ids of the contact fields, and number and neighborhood by address.
	 * @param string                $company_name Company of the billing address.
	 */
	public static function from_typed( array $typed, string $company_name ): BuyerData {
		$cnpj         = TaxId::cnpj( $typed[ self::TAX_ID ] ?? '' );
		$tax_id       = '' === $cnpj ? TaxId::cpf( $typed[ self::TAX_ID ] ?? '' ) : $cnpj;
		$registration = StateRegistration::clean( $typed[ self::STATE_REGISTRATION ] ?? '' );
		$invalid      = array();

		if ( '' === $tax_id && '' !== ( $typed[ self::TAX_ID ] ?? '' ) ) {
			$invalid[] = BuyerData::TAX_ID;
		}

		if ( '' === $registration && '' !== ( $typed[ self::STATE_REGISTRATION ] ?? '' ) . ( $typed[ self::TAXPAYER ] ?? '' ) ) {
			$invalid[] = BuyerData::STATE_REGISTRATION;
		}

		return new BuyerData(
			$tax_id,
			$registration,
			'' === $cnpj ? '' : trim( $company_name ),
			$typed['billing_number'] ?? '',
			BuyerData::neighborhood( $typed['billing_neighborhood'] ?? '' ),
			$typed['shipping_number'] ?? '',
			BuyerData::neighborhood( $typed['shipping_neighborhood'] ?? '' ),
			$invalid
		);
	}

	/**
	 * Additional fields service of WooCommerce.
	 */
	public static function service(): CheckoutFields {
		return Package::container()->get( CheckoutFields::class );
	}

	/**
	 * What the buyer typed in one field. A checkbox gives 1 or empty.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $id    Id of the field.
	 * @param string   $group Group of the field: billing, shipping or other.
	 */
	private static function typed( WC_Order $order, string $id, string $group ): string {
		$value = self::service()->get_field_from_object( $id, $order, $group );

		if ( self::TAXPAYER === $id ) {
			return true === $value || '1' === $value ? '1' : '';
		}

		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}
}
