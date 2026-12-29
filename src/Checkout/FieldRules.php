<?php
/**
 * Rules of the fiscal fields of the checkout.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Checkout;

use Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils;
use Stackin\WooCommerce\Buyer\BrazilianMarket;
use Stackin\WooCommerce\Buyer\BuyerData;
use Stackin\WooCommerce\Connection\ConnectionStore;

defined( 'ABSPATH' ) || exit;

/**
 * When the fields appear and what a buyer has to fill in, the same for both checkouts.
 */
final class FieldRules {

	public const REQUIRE_OPTION = 'stackin_require_tax_id';
	public const BRAZIL         = 'BR';

	/**
	 * Takes the storage of the connection.
	 *
	 * @param ConnectionStore $store Storage of the connection.
	 */
	public function __construct( private readonly ConnectionStore $store ) {}

	/**
	 * Whether the classic checkout gets the fields: only in a connected store, and never next to those of Brazilian Market.
	 */
	public function apply_to_classic(): bool {
		return ! BrazilianMarket::is_active() && null !== $this->store->get();
	}

	/**
	 * Whether WooCommerce gets the additional fields. Brazilian Market has no fields in the block checkout, so there it does not matter.
	 */
	public function apply_to_blocks(): bool {
		return null !== $this->store->get() && self::has_a_checkout();
	}

	/**
	 * Whether some checkout of the store takes the fields. Next to Brazilian Market only the block checkout does.
	 */
	public static function has_a_checkout(): bool {
		return ! BrazilianMarket::is_active() || CartCheckoutUtils::is_checkout_block_default();
	}

	/**
	 * Whether a buyer in Brazil has to give a CPF or CNPJ.
	 */
	public static function requires_tax_id(): bool {
		return 'no' !== get_option( self::REQUIRE_OPTION, 'yes' );
	}

	/**
	 * What keeps a buyer from finishing the order, by field. A buyer outside Brazil has nothing to fill in.
	 *
	 * @param BuyerData $buyer   What the buyer typed.
	 * @param string    $country Country of the billing address.
	 * @return array<string, string>
	 */
	public static function errors( BuyerData $buyer, string $country ): array {
		if ( self::BRAZIL !== $country ) {
			return array();
		}

		$errors = array();

		if ( in_array( BuyerData::TAX_ID, $buyer->invalid, true ) ) {
			$errors[ BuyerData::TAX_ID ] = self::invalid_tax_id();
		} elseif ( '' === $buyer->tax_id && self::requires_tax_id() ) {
			$errors[ BuyerData::TAX_ID ] = __( 'Enter your CPF or CNPJ.', 'stackin-nfe-for-woocommerce' );
		}

		if ( in_array( BuyerData::STATE_REGISTRATION, $buyer->invalid, true ) ) {
			$errors[ BuyerData::STATE_REGISTRATION ] = self::invalid_state_registration();
		}

		return $errors;
	}

	/**
	 * Whether an NF-e would refuse the neighborhood of an address in Brazil.
	 *
	 * @param string $neighborhood What the buyer typed.
	 * @param string $country      Country of the address.
	 */
	public static function refuses_neighborhood( string $neighborhood, string $country ): bool {
		return self::BRAZIL === $country && '' !== $neighborhood && '' === BuyerData::neighborhood( $neighborhood );
	}

	/**
	 * Text for a CPF or CNPJ that is not valid.
	 */
	public static function invalid_tax_id(): string {
		return __( 'The CPF or CNPJ is not valid. Check the digits.', 'stackin-nfe-for-woocommerce' );
	}

	/**
	 * Text for a state registration that is not valid.
	 */
	public static function invalid_state_registration(): string {
		return __( 'Enter the state registration (IE) with 2 to 14 digits, or ISENTO.', 'stackin-nfe-for-woocommerce' );
	}

	/**
	 * Text for a neighborhood that is not valid.
	 */
	public static function invalid_neighborhood(): string {
		return __( 'Enter the neighborhood with at least 2 characters.', 'stackin-nfe-for-woocommerce' );
	}
}
