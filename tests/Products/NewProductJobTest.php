<?php
/**
 * Tests of the products of the store that enter the catalog.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests\Products;

use Stackin\WooCommerce\Images\Media;
use Stackin\WooCommerce\Invoice\Catalog;
use Stackin\WooCommerce\Invoice\ProductLink;
use Stackin\WooCommerce\Products\NewProductJob;
use Stackin\WooCommerce\Products\Options;
use Stackin\WooCommerce\Tests\Support\ConnectionKit;
use Stackin\WooCommerce\Tests\Support\OrderFactory;
use WC_Product;
use WP_UnitTestCase;

/**
 * Covers NewProductJob.
 */
final class NewProductJobTest extends WP_UnitTestCase {

	private const SCOPE = ConnectionKit::COMPANY_ID . ':homologation';

	/**
	 * A connected store.
	 *
	 * @var ConnectionKit
	 */
	private ConnectionKit $kit;

	/**
	 * Job under test.
	 *
	 * @var NewProductJob
	 */
	private NewProductJob $job;

	/**
	 * Connects the store.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->kit = new ConnectionKit();
		$this->kit->connect();
		$this->job = new NewProductJob( $this->kit->store, new Catalog( $this->kit->api ), $this->kit->accounts );
	}

	/**
	 * Without the option a published product is not queued.
	 */
	public function test_queues_nothing_while_the_option_is_off(): void {
		$product = OrderFactory::product();

		$this->job->product_saved( $product->get_id() );

		$this->assertSame( array(), $this->queued() );
	}

	/**
	 * With the option on, only a published product without an item is queued, once.
	 */
	public function test_queues_only_a_published_product_without_an_item(): void {
		$new    = OrderFactory::product();
		$linked = OrderFactory::product();
		ProductLink::save( $linked, self::SCOPE, 'item-1', array(), array() );
		$draft = OrderFactory::product( array( 'status' => 'draft' ) );
		update_option( Options::SEND_NEW, 'yes' );

		foreach ( array( $new, $linked, $draft, $new ) as $product ) {
			$this->job->product_saved( $product->get_id() );
		}

		$this->assertSame( array( array( $new->get_id(), 1, false ) ), $this->queued() );
	}

	/**
	 * The item is created once, with the link, and nothing else is sent.
	 */
	public function test_gives_an_item_to_the_product(): void {
		update_option( Options::SEND_NEW, 'yes' );
		$product = OrderFactory::product( array( 'sku' => 'CAM-9' ) );
		$this->kit->stackin->will_answer( 200, array( 'data' => array() ) )->will_answer( 200, array( 'data' => array() ) )->will_answer( 201, $this->item() );

		$this->job->run( $product->get_id() );

		$this->assertCount( 3, $this->kit->stackin->requests() );
		$this->assertSame( 'item-9', ProductLink::id( Media::fresh( $product->get_id() ) ?? $product, self::SCOPE ) );

		$this->job->run( $product->get_id() );
		$this->assertCount( 3, $this->kit->stackin->requests() );
	}

	/**
	 * The button sends the product although the option is off, and a job of the option does not.
	 */
	public function test_the_button_works_with_the_option_off(): void {
		$product = OrderFactory::product();

		$this->job->run( $product->get_id() );
		$this->assertSame( array(), $this->kit->stackin->requests() );

		$this->kit->stackin->will_answer( 200, array( 'data' => array() ) )->will_answer( 200, array( 'data' => array() ) )->will_answer( 201, $this->item() );
		$this->job->run( $product->get_id(), 1, true );

		$this->assertSame( 'item-9', ProductLink::id( Media::fresh( $product->get_id() ) ?? $product, self::SCOPE ) );
	}

	/**
	 * The scan queues the products that have no item, for the button.
	 */
	public function test_the_scan_queues_the_products_without_an_item(): void {
		$new    = OrderFactory::product();
		$linked = OrderFactory::product();
		ProductLink::save( $linked, self::SCOPE, 'item-1', array(), array() );
		OrderFactory::product( array( 'status' => 'draft' ) );

		$this->job->scan();

		$this->assertSame( array( array( $new->get_id(), 1, true ) ), $this->queued() );
	}

	/**
	 * A failure of Stackin tries again, and the product stays without an item.
	 */
	public function test_tries_again_when_stackin_fails(): void {
		$product = OrderFactory::product();
		update_option( Options::SEND_NEW, 'yes' );
		$this->kit->stackin->will_answer( 503, array( 'detail' => 'down' ) );

		$this->job->run( $product->get_id() );

		$this->assertSame( array( array( $product->get_id(), 2, false ) ), $this->queued() );
		$this->assertSame( '', ProductLink::id( Media::fresh( $product->get_id() ) ?? $product, self::SCOPE ) );
	}

	/**
	 * Arguments of the jobs that wait.
	 *
	 * @return list<array<array-key, mixed>>
	 */
	private function queued(): array {
		$jobs = as_get_scheduled_actions(
			array(
				'hook'     => NewProductJob::HOOK,
				'status'   => 'pending',
				'per_page' => 50,
			)
		);

		return array_values( array_map( static fn ( $job ): array => $job->get_args(), $jobs ) );
	}

	/**
	 * Item as Stackin answers a creation.
	 *
	 * @return array<string, string>
	 */
	private function item(): array {
		return array(
			'id'          => 'item-9',
			'kind'        => 'product',
			'description' => 'Camiseta',
			'code'        => 'CAM-9',
			'unit_price'  => '50.00',
		);
	}
}
