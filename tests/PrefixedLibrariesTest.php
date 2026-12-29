<?php
/**
 * Bundled libraries next to a stock copy.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests;

use ReflectionClass;
use ReflectionFunction;
use WP_UnitTestCase;

/**
 * Covers vendor-prefixed: the suite's own vendor/ stands for another plugin that ships stock Guzzle.
 */
final class PrefixedLibrariesTest extends WP_UnitTestCase {

	/**
	 * Both copies of a class load, each from its own directory.
	 *
	 * @dataProvider bundled_classes
	 *
	 * @param class-string $stock    Class of the stock copy.
	 * @param class-string $prefixed The same class in the bundled copy.
	 */
	public function test_loads_beside_the_stock_copy( string $stock, string $prefixed ): void {
		$this->assertStringContainsString( '/vendor/', (string) ( new ReflectionClass( $stock ) )->getFileName() );
		$this->assertStringContainsString( '/vendor-prefixed/', (string) ( new ReflectionClass( $prefixed ) )->getFileName() );
	}

	/**
	 * Classes both copies have.
	 *
	 * @return array<string, array{0: class-string, 1: class-string}>
	 */
	public static function bundled_classes(): array {
		return array(
			'SDK'    => array( \Stackin\Invoice::class, \Stackin\WooCommerce\Vendor\Stackin\Invoice::class ),
			'Guzzle' => array( \GuzzleHttp\Client::class, \Stackin\WooCommerce\Vendor\GuzzleHttp\Client::class ),
			'PSR-7'  => array( \GuzzleHttp\Psr7\Response::class, \Stackin\WooCommerce\Vendor\GuzzleHttp\Psr7\Response::class ),
		);
	}

	/**
	 * The function files of both copies run, so neither copy hides the other's.
	 */
	public function test_loads_the_functions_of_both_copies(): void {
		$stock    = new ReflectionFunction( 'trigger_deprecation' );
		$prefixed = new ReflectionFunction( 'stackin_woocommerce_vendor_trigger_deprecation' );

		$this->assertNotSame( $stock->getFileName(), $prefixed->getFileName() );
	}
}
