<?php
/**
 * One of the two addresses of an order.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Invoice;

defined( 'ABSPATH' ) || exit;

/**
 * The billing or the shipping side of an order. An absent field is empty.
 */
final class Party {

	/**
	 * Takes the fields as the order has them.
	 *
	 * @param string $first_name   First name.
	 * @param string $last_name    Last name.
	 * @param string $company      Company.
	 * @param string $street       Street.
	 * @param string $number       Number.
	 * @param string $complement   Second line of the address.
	 * @param string $neighborhood Neighborhood.
	 * @param string $city         City.
	 * @param string $state        Two letters of the state.
	 * @param string $zip_code     CEP, with or without punctuation.
	 * @param string $country      Two letters of the country.
	 */
	public function __construct(
		public readonly string $first_name = '',
		public readonly string $last_name = '',
		public readonly string $company = '',
		public readonly string $street = '',
		public readonly string $number = '',
		public readonly string $complement = '',
		public readonly string $neighborhood = '',
		public readonly string $city = '',
		public readonly string $state = '',
		public readonly string $zip_code = '',
		public readonly string $country = ''
	) {}

	/**
	 * First and last name.
	 */
	public function full_name(): string {
		return trim( trim( $this->first_name ) . ' ' . trim( $this->last_name ) );
	}
}
