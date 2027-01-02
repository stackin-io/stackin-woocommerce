<?php
/**
 * Tests of the link between a product and its items.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests\Invoice;

use Stackin\WooCommerce\Invoice\Catalog;
use Stackin\WooCommerce\Invoice\CatalogItem;
use Stackin\WooCommerce\Invoice\ProductLink;
use Stackin\WooCommerce\Invoice\SaleLine;
use Stackin\WooCommerce\Tests\Support\ConnectionKit;
use Stackin\WooCommerce\Tests\Support\OrderFactory;
use WC_Product_Simple;
use WP_UnitTestCase;

/**
 * Covers ProductLink and the link Catalog makes.
 */
final class ProductLinkTest extends WP_UnitTestCase {

	private const HOMOLOGATION = ConnectionKit::COMPANY_ID . ':homologation';
	private const PRODUCTION   = ConnectionKit::COMPANY_ID . ':production';

	/**
	 * The format that kept one item with its scope becomes a map, with no base yet.
	 */
	public function test_converts_the_old_format(): void {
		$product = OrderFactory::product();
		$product->update_meta_data(
			ProductLink::META,
			array(
				'scope' => self::HOMOLOGATION,
				'id'    => 'item-1',
			)
		);
		$product->save();

		$this->assertSame(
			array(
				self::HOMOLOGATION => array(
					'id'      => 'item-1',
					'store'   => array(),
					'stackin' => array(),
				),
			),
			ProductLink::all( new WC_Product_Simple( $product->get_id() ) )
		);
		$this->assertSame( 'item-1', ProductLink::id( $product, self::HOMOLOGATION ) );
		$this->assertSame( '', ProductLink::id( $product, self::PRODUCTION ) );
	}

	/**
	 * One product keeps an item for each company and environment.
	 */
	public function test_keeps_a_link_for_each_scope(): void {
		$product = OrderFactory::product();

		ProductLink::save( $product, self::HOMOLOGATION, 'item-h', array( 'name' => 'A' ), array( 'name' => 'B' ) );
		ProductLink::save( $product, self::PRODUCTION, 'item-p', array(), array() );
		$fresh = new WC_Product_Simple( $product->get_id() );

		$this->assertSame( 'item-h', ProductLink::id( $fresh, self::HOMOLOGATION ) );
		$this->assertSame( 'item-p', ProductLink::id( $fresh, self::PRODUCTION ) );
		$link = ProductLink::get( $fresh, self::HOMOLOGATION );
		$this->assertNotNull( $link );
		$this->assertSame( array( 'name' => 'A' ), $link['store'] );
		$this->assertSame( array( 'name' => 'B' ), $link['stackin'] );
	}

	/**
	 * Garbage in the meta is no link.
	 */
	public function test_ignores_a_damaged_meta(): void {
		$product = OrderFactory::product();
		$product->update_meta_data(
			ProductLink::META,
			array(
				self::HOMOLOGATION => array( 'id' => '' ),
				'x'                => 'y',
			)
		);
		$product->save();

		$this->assertSame( array(), ProductLink::all( new WC_Product_Simple( $product->get_id() ) ) );
	}

	/**
	 * Name, SKU and price are read the way they are compared with the item.
	 */
	public function test_reads_the_values_of_both_sides(): void {
		$product = OrderFactory::product(
			array(
				'name' => '<b>Camiseta</b>',
				'sku'  => 'CAM-1',
			)
		);
		$item    = CatalogItem::from_array(
			array(
				'id'          => 'item-1',
				'kind'        => 'product',
				'description' => 'Camiseta',
				'code'        => 'CAM-1',
				'unit_price'  => '50.0000',
			)
		);

		$this->assertSame(
			array(
				'name'  => 'Camiseta',
				'sku'   => 'CAM-1',
				'price' => '50.00',
			),
			ProductLink::store_values( $product )
		);
		$this->assertSame( ProductLink::store_values( $product ), ProductLink::item_values( $item ) );
	}

	/**
	 * A product with no price has an empty one, not 0.00.
	 */
	public function test_reads_no_price_as_empty(): void {
		$this->assertSame( '', ProductLink::price( '' ) );
		$this->assertSame( '', ProductLink::price( '0' ) );
		$this->assertSame( '19.90', ProductLink::price( '19.9' ) );
	}

	/**
	 * A new item is linked with what both sides had when it was made.
	 */
	public function test_links_a_new_item_with_its_bases(): void {
		$kit        = new ConnectionKit();
		$connection = $kit->connect();
		$product    = OrderFactory::product( array( 'sku' => 'CAM-1' ) );
		$kit->stackin->will_answer( 200, array( 'data' => array() ) )->will_answer( 200, array( 'data' => array() ) );
		$kit->stackin->will_answer(
			201,
			array(
				'id'          => 'item-1',
				'kind'        => 'product',
				'description' => 'Camiseta',
				'code'        => 'CAM-1',
				'unit_price'  => '50.00',
			)
		);

		( new Catalog( $kit->api ) )->items( array( new SaleLine( $product->get_id(), 'Camiseta', 1.0, 5000, 5000 ) ), 'store-1', $connection );

		$link = ProductLink::get( new WC_Product_Simple( $product->get_id() ), Catalog::scope( $connection ) );
		$this->assertNotNull( $link );
		$this->assertSame( 'item-1', $link['id'] );
		$this->assertSame( ProductLink::store_values( $product ), $link['store'] );
		$this->assertSame( $link['store'], $link['stackin'] );
	}
}
