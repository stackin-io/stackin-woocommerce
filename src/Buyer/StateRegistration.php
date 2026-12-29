<?php
/**
 * State registration of a company.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Buyer;

defined( 'ABSPATH' ) || exit;

/**
 * Cleans a typed state registration (IE).
 */
final class StateRegistration {

	public const EXEMPT = 'ISENTO';

	/**
	 * Digits of the registration, ISENTO, or empty when it is neither. Each state has its own check digits, which are not checked.
	 *
	 * @param string $typed What the buyer typed.
	 */
	public static function clean( string $typed ): string {
		$registration = strtoupper( (string) preg_replace( '#[\s./-]+#', '', $typed ) );

		if ( in_array( $registration, array( self::EXEMPT, 'ISENTA' ), true ) ) {
			return self::EXEMPT;
		}

		return 1 === preg_match( '/^\d{2,14}$/D', $registration ) ? $registration : '';
	}
}
