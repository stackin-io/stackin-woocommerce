<?php
/**
 * Tests of the products that follow the active state of their item.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests\Products;

use Stackin\WooCommerce\Images\Media;
use Stackin\WooCommerce\Invoice\CatalogItem;
use Stackin\WooCommerce\Invoice\ProductLink;
use Stackin\WooCommerce\Products\Options;
use Stackin\WooCommerce\Products\StatusJob;
use Stackin\WooCommerce\Tests\Support\ConnectionKit;
use Stackin\WooCommerce\Tests\Support\OrderFactory;
use WC_Product;
use WP_UnitTestCase;

/**
 * Covers StatusJob.
 */
final class StatusJobTest extends WP_UnitTestCase {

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
	 * @var StatusJob
	 */
	private StatusJob $job;

	/**
	 * Connects the store.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->kit = new ConnectionKit();
		$this->kit->connect();
		$this->job = new StatusJob( $this->kit->store, $this->kit->api );
	}

	/**
	 * An inactive item takes the product to draft, and an active one publishes only the product the plugin took.
	 */
	public function test_follows_the_item_and_publishes_only_what_it_drafted(): void {
		$product = OrderFactory::product();

		StatusJob::apply( $this->fresh( $product ), new CatalogItem( 'item-1', 'product', is_active: false ) );
		$this->assertSame( 'draft', $this->fresh( $product )->get_status() );

		StatusJob::apply( $this->fresh( $product ), new CatalogItem( 'item-1', 'product' ) );
		$this->assertSame( 'publish', $this->fresh( $product )->get_status() );

		$own = OrderFactory::product( array( 'status' => 'draft' ) );
		StatusJob::apply( $own, new CatalogItem( 'item-2', 'product' ) );
		$this->assertSame( 'draft', $this->fresh( $own )->get_status() );
	}

	/**
	 * A product the merchant published again loses the mark, so a later draft of the merchant stays theirs.
	 */
	public function test_forgets_the_mark_of_a_product_published_by_hand(): void {
		$product = OrderFactory::product();
		StatusJob::apply( $this->fresh( $product ), new CatalogItem( 'item-1', 'product', is_active: false ) );
		$drafted = $this->fresh( $product );
		$drafted->set_status( 'publish' );
		$drafted->save();

		StatusJob::apply( $this->fresh( $product ), new CatalogItem( 'item-1', 'product' ) );
		$again = $this->fresh( $product );
		$again->set_status( 'draft' );
		$again->save();
		StatusJob::apply( $this->fresh( $product ), new CatalogItem( 'item-1', 'product' ) );

		$this->assertSame( 'draft', $this->fresh( $product )->get_status() );
	}

	/**
	 * A product already in draft is not marked, so it stays the merchant's.
	 */
	public function test_does_not_mark_a_draft(): void {
		$product = OrderFactory::product( array( 'status' => 'draft' ) );

		StatusJob::apply( $product, new CatalogItem( 'item-1', 'product', is_active: false ) );
		StatusJob::apply( $this->fresh( $product ), new CatalogItem( 'item-1', 'product' ) );

		$this->assertSame( 'draft', $this->fresh( $product )->get_status() );
	}

	/**
	 * With the option off the job reads nothing and changes nothing.
	 */
	public function test_does_nothing_while_the_option_is_off(): void {
		$product = $this->linked();

		$this->job->run( $product->get_id() );
		$this->job->run_all();

		$this->assertSame( array(), $this->kit->stackin->requests() );
		$this->assertSame( 'publish', $this->fresh( $product )->get_status() );
	}

	/**
	 * With the option on the job reads the item and drafts the product.
	 */
	public function test_drafts_the_product_of_an_inactive_item(): void {
		update_option( Options::DRAFT_INACTIVE, 'yes' );
		$product = $this->linked();
		$this->kit->stackin->will_answer(
			200,
			array(
				'id'          => 'item-1',
				'kind'        => 'product',
				'is_active'   => false,
				'description' => 'Camiseta',
			)
		);

		$this->job->run( $product->get_id() );

		$this->assertCount( 1, $this->kit->stackin->requests() );
		$this->assertSame( 'draft', $this->fresh( $product )->get_status() );
	}

	/**
	 * The button queues the products that have an item in this company and environment.
	 */
	public function test_queues_the_linked_products(): void {
		update_option( Options::DRAFT_INACTIVE, 'yes' );
		$product = $this->linked();
		OrderFactory::product();

		$this->job->run_all();

		$jobs = as_get_scheduled_actions(
			array(
				'hook'     => StatusJob::HOOK,
				'status'   => 'pending',
				'per_page' => 10,
			)
		);
		$this->assertSame( array( array( $product->get_id(), 1 ) ), array_values( array_map( static fn ( $job ): array => $job->get_args(), $jobs ) ) );
	}

	/**
	 * Reads the product again.
	 *
	 * @param WC_Product $product Product.
	 */
	private function fresh( WC_Product $product ): WC_Product {
		$fresh = Media::fresh( $product->get_id() );
		$this->assertNotNull( $fresh );

		return $fresh;
	}

	/**
	 * Saves a product linked to an item.
	 */
	private function linked(): WC_Product {
		$product = OrderFactory::product();
		ProductLink::save( $product, self::SCOPE, 'item-1', array(), array() );

		return $product;
	}
}
