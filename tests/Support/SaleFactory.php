<?php
/**
 * Orders as the mapper reads them, for the tests.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests\Support;

use Stackin\WooCommerce\Buyer\BuyerData;
use Stackin\WooCommerce\Invoice\CatalogItem;
use Stackin\WooCommerce\Invoice\Party;
use Stackin\WooCommerce\Invoice\Sale;
use Stackin\WooCommerce\Invoice\SaleLine;

/**
 * Builds a complete sale whose parts a test replaces.
 */
final class SaleFactory {

	public const BILLING = array(
		'first_name'   => 'Maria',
		'last_name'    => 'Souza',
		'street'       => 'Avenida Atlântica',
		'number'       => '500',
		'neighborhood' => 'Copacabana',
		'city'         => 'Rio de Janeiro',
		'state'        => 'RJ',
		'zip_code'     => '22010-000',
		'country'      => 'BR',
	);

	public const SHIPPING = array(
		'first_name'   => 'João',
		'last_name'    => 'Souza',
		'street'       => 'Rua Augusta',
		'number'       => '1200',
		'neighborhood' => 'Consolação',
		'city'         => 'São Paulo',
		'state'        => 'SP',
		'zip_code'     => '01304-001',
		'country'      => 'BR',
	);

	/**
	 * Two shirts and a cap, with freight and discount.
	 *
	 * @param array<string, mixed> $parts Arguments of Sale that replace the defaults.
	 */
	public static function sale( array $parts = array() ): Sale {
		return new Sale(
			...array_merge(
				array(
					'reference'        => 'woocommerce:loja:order:42',
					'currency'         => 'BRL',
					'buyer'            => new BuyerData( '52998224725' ),
					'billing'          => new Party( ...self::BILLING ),
					'shipping'         => new Party( ...self::SHIPPING ),
					'email'            => 'maria@example.com',
					'phone'            => '(21) 99999-0000',
					'lines'            => array(
						new SaleLine( 1, 'Camiseta', 2.0, 10000, 9333, '0.3' ),
						new SaleLine( 2, 'Boné', 1.0, 5000, 4667 ),
					),
					'shipping_methods' => array( 'flat_rate' ),
					'freight'          => 2000,
					'discount'         => 1000,
					'tax'              => 0,
					'has_fees'         => false,
					'total'            => 16000,
					'refunded'         => 0,
					'payment_method'   => 'bacs',
					'payment_title'    => 'Transferência bancária',
				),
				$parts
			)
		);
	}

	/**
	 * Classified items of the two products.
	 *
	 * @return array<int, CatalogItem>
	 */
	public static function items(): array {
		return array(
			1 => new CatalogItem( 'item-shirt', 'product', '61091000', '5102' ),
			2 => new CatalogItem( 'item-cap', 'product', '65050022', '5102' ),
		);
	}
}
