<?php
/**
 * Amounts in cents.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests\Invoice;

use Stackin\WooCommerce\Invoice\Money;
use WP_UnitTestCase;

/**
 * Covers Money.
 */
final class MoneyTest extends WP_UnitTestCase {

	/**
	 * Amounts of WooCommerce become whole cents, and back.
	 */
	public function test_counts_cents(): void {
		$this->assertSame( 1990, Money::cents( '19.90' ) );
		$this->assertSame( 57, Money::cents( 0.57 ) );
		$this->assertSame( 0, Money::cents( '' ) );
		$this->assertSame( '1234.50', Money::decimal( 123450 ) );
	}

	/**
	 * Shares follow the weights and always add up.
	 *
	 * @dataProvider splits
	 *
	 * @param int       $cents    Amount to split.
	 * @param list<int> $weights  Weight of each share.
	 * @param list<int> $expected Shares.
	 */
	public function test_splits_an_amount( int $cents, array $weights, array $expected ): void {
		$this->assertSame( $expected, Money::prorate( $cents, $weights ) );
	}

	/**
	 * Amounts, weights and shares.
	 *
	 * @return array<string, array{0: int, 1: list<int>, 2: list<int>}>
	 */
	public static function splits(): array {
		return array(
			'uneven cents'   => array( 1000, array( 1, 1, 1 ), array( 333, 334, 333 ) ),
			'by weight'      => array( 2000, array( 10000, 5000 ), array( 1333, 667 ) ),
			'nothing'        => array( 0, array( 5, 5 ), array( 0, 0 ) ),
			'fewer than one' => array( 1, array( 1, 1, 1 ), array( 0, 1, 0 ) ),
			'no weight'      => array( 0, array( 0, 0 ), array( 0, 0 ) ),
			'no share'       => array( 500, array( 0, 5 ), array( 0, 500 ) ),
		);
	}

	/**
	 * No split loses a cent or gives a negative share.
	 */
	public function test_never_loses_a_cent(): void {
		$weights = array( 3, 1999, 1, 450, 77 );

		for ( $cents = 0; $cents < 500; $cents += 7 ) {
			$shares = Money::prorate( $cents, $weights );

			$this->assertSame( $cents, array_sum( $shares ) );
			$this->assertSame( array(), array_filter( $shares, static fn ( int $share ): bool => $share < 0 ) );
		}
	}
}
