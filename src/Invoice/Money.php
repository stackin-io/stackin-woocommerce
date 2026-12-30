<?php
/**
 * Amounts in cents.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Invoice;

defined( 'ABSPATH' ) || exit;

/**
 * Whole cents, so sums and shares are exact.
 */
final class Money {

	/**
	 * Cents of an amount of WooCommerce, rounded half up.
	 *
	 * @param string|float|int $amount Amount in reais.
	 */
	public static function cents( string|float|int $amount ): int {
		return (int) round( (float) $amount * 100 );
	}

	/**
	 * Amount with two decimal places.
	 *
	 * @param int $cents Amount in cents.
	 */
	public static function decimal( int $cents ): string {
		return number_format( $cents / 100, 2, '.', '' );
	}

	/**
	 * Splits an amount by weight. Each share is the rounded running total less what was given before, so the shares add up and none is negative.
	 *
	 * @param int       $cents   Amount to split.
	 * @param list<int> $weights Weight of each share.
	 * @return list<int>
	 */
	public static function prorate( int $cents, array $weights ): array {
		$whole  = array_sum( $weights );
		$shares = array();
		$passed = 0;
		$given  = 0;

		foreach ( $weights as $weight ) {
			$passed  += $weight;
			$reached  = 0 === $whole ? 0 : (int) round( $cents * $passed / $whole );
			$shares[] = $reached - $given;
			$given    = $reached;
		}

		return $shares;
	}
}
