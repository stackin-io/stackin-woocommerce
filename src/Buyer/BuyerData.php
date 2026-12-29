<?php
/**
 * Fiscal data of a buyer.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Buyer;

defined( 'ABSPATH' ) || exit;

/**
 * What an NF-e needs to know about the buyer and WooCommerce does not store by itself. An absent field is empty.
 */
final class BuyerData {

	public const TAX_ID             = 'tax_id';
	public const STATE_REGISTRATION = 'state_registration';

	/**
	 * Takes the clean fields.
	 *
	 * @param string       $tax_id                CPF or CNPJ, without punctuation.
	 * @param string       $state_registration    Digits or ISENTO.
	 * @param string       $company_name          Name of the company, only when the buyer said to be one.
	 * @param string       $billing_number        Number of the billing address.
	 * @param string       $billing_neighborhood  Neighborhood of the billing address.
	 * @param string       $shipping_number       Number of the shipping address.
	 * @param string       $shipping_neighborhood Neighborhood of the shipping address.
	 * @param list<string> $invalid               Fields the buyer filled with something that is not valid, as class constants.
	 */
	public function __construct(
		public readonly string $tax_id = '',
		public readonly string $state_registration = '',
		public readonly string $company_name = '',
		public readonly string $billing_number = '',
		public readonly string $billing_neighborhood = '',
		public readonly string $shipping_number = '',
		public readonly string $shipping_neighborhood = '',
		public readonly array $invalid = array()
	) {}

	/**
	 * Neighborhood, or empty when it is a single character, which an NF-e refuses.
	 *
	 * @param string $typed What the buyer typed.
	 */
	public static function neighborhood( string $typed ): string {
		return mb_strlen( $typed ) < 2 ? '' : $typed;
	}

	/**
	 * Whether the buyer has a CNPJ.
	 */
	public function is_company(): bool {
		return 14 === strlen( $this->tax_id );
	}
}
