<?php
/**
 * Tests of the edits that go from the store to the catalog.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests\Products;

use Stackin\WooCommerce\Images\Media;
use Stackin\WooCommerce\Invoice\Catalog;
use Stackin\WooCommerce\Invoice\ProductLink;
use Stackin\WooCommerce\Products\EditJob;
use Stackin\WooCommerce\Products\Options;
use Stackin\WooCommerce\Tests\Support\ConnectionKit;
use Stackin\WooCommerce\Tests\Support\OrderFactory;
use WC_Product;
use WC_Product_Variable;
use WP_UnitTestCase;

/**
 * Covers EditJob.
 */
final class EditJobTest extends WP_UnitTestCase {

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
	 * @var EditJob
	 */
	private EditJob $job;

	/**
	 * Connects the store and turns the option on.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->kit = new ConnectionKit();
		$this->kit->connect();
		$this->job = new EditJob( $this->kit->store, $this->kit->api );
		update_option( Options::SEND_EDITS, 'yes' );
	}

	/**
	 * Without the option nothing is queued and nothing is sent.
	 */
	public function test_does_nothing_while_the_option_is_off(): void {
		update_option( Options::SEND_EDITS, 'no' );
		$product = $this->linked();
		$product->set_regular_price( '60.00' );
		$product->save();

		$this->job->product_saved( $product->get_id() );
		$this->job->run( $product->get_id() );

		$this->assertSame( array(), $this->queued() );
		$this->assertSame( array(), $this->kit->stackin->requests() );
	}

	/**
	 * Only the field that changed is sent, and the echo of the save finds nothing.
	 */
	public function test_sends_only_the_field_that_changed(): void {
		$product = $this->linked();
		$product->set_regular_price( '60.00' );
		$product->save();

		$this->job->product_saved( $product->get_id() );
		$this->assertSame( array( array( $product->get_id(), 1 ) ), $this->queued() );

		$this->kit->stackin->will_answer( 200, $this->item( array( 'unit_price' => '60.00' ) ) );
		$this->job->run( $product->get_id() );

		$requests = $this->kit->stackin->requests();
		$this->assertCount( 1, $requests );
		$this->assertSame( 'PATCH', $requests[0]->getMethod() );
		$this->assertSame( array( 'unit_price' => '60.00' ), json_decode( (string) $requests[0]->getBody(), true ) );

		$link = ProductLink::get( Media::fresh( $product->get_id() ) ?? $product, self::SCOPE );
		$this->assertNotNull( $link );
		$this->assertSame( '60.00', ( $link['store']['price'] ?? null ) );
		$this->assertSame( '60.00', ( $link['stackin']['price'] ?? null ) );

		$this->job->run( $product->get_id() );
		$this->assertCount( 1, $this->kit->stackin->requests() );
	}

	/**
	 * Name, SKU and price go to their own columns.
	 */
	public function test_sends_each_changed_field_to_its_column(): void {
		$product = $this->linked();
		$product->set_name( 'Camiseta nova' );
		$product->set_sku( 'CAM-2' );
		$product->save();
		$this->kit->stackin->will_answer( 200, $this->item( array( 'description' => 'Camiseta nova' ) ) )->will_answer( 200, $this->item( array( 'code' => 'CAM-2' ) ) );

		$this->job->run( $product->get_id() );

		$bodies = array_map( static fn ( $request ): array => json_decode( (string) $request->getBody(), true ), $this->kit->stackin->requests() );
		$this->assertSame( array( array( 'description' => 'Camiseta nova' ), array( 'code' => 'CAM-2' ) ), $bodies );
	}

	/**
	 * A save that only changes the stock calls nothing.
	 */
	public function test_ignores_a_save_that_changes_only_the_stock(): void {
		$product = $this->linked();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 3 );
		$product->save();

		$this->job->product_saved( $product->get_id() );
		$this->job->run( $product->get_id() );

		$this->assertSame( array(), $this->queued() );
		$this->assertSame( array(), $this->kit->stackin->requests() );
	}

	/**
	 * A product linked in another environment, or not linked, is left alone.
	 */
	public function test_ignores_a_product_of_another_link(): void {
		$other = $this->linked( array(), 'outra:production' );
		$other->set_regular_price( '61.00' );
		$other->save();
		$plain = OrderFactory::product();
		$plain->set_regular_price( '62.00' );
		$plain->save();

		$this->job->product_saved( $other->get_id() );
		$this->job->product_saved( $plain->get_id() );

		$this->assertSame( array(), $this->queued() );
	}

	/**
	 * A link from before the bases is filled by the first save, which sends nothing.
	 */
	public function test_records_the_values_of_an_old_link_without_sending(): void {
		$product = OrderFactory::product();
		$product->update_meta_data(
			ProductLink::META,
			array(
				'scope' => self::SCOPE,
				'id'    => 'item-1',
			)
		);
		$product->save();

		$this->job->product_saved( $product->get_id() );

		$this->assertSame( array(), $this->queued() );
		$link = ProductLink::get( Media::fresh( $product->get_id() ) ?? $product, self::SCOPE );
		$this->assertNotNull( $link );
		$this->assertSame( ProductLink::store_values( $product ), $link['store'] );
		$this->assertSame( array(), $link['stackin'] );
	}

	/**
	 * Turning the option on records the values and sends nothing.
	 */
	public function test_turning_the_option_on_records_and_writes_nothing(): void {
		update_option( Options::SEND_EDITS, 'no' );
		$product = OrderFactory::product();
		$product->update_meta_data(
			ProductLink::META,
			array(
				'scope' => self::SCOPE,
				'id'    => 'item-1',
			)
		);
		$product->save();
		$this->job->register();

		update_option( Options::SEND_EDITS, 'yes' );
		$this->assertNotNull( as_next_scheduled_action( EditJob::SEED, array( 0 ) ) );

		$this->job->seed();

		$link = ProductLink::get( Media::fresh( $product->get_id() ) ?? $product, self::SCOPE );
		$this->assertNotNull( $link );
		$this->assertSame( ProductLink::store_values( $product ), $link['store'] );
		$this->assertSame( array(), $this->kit->stackin->requests() );
	}

	/**
	 * A price taken out of the product is not cleared at Stackin.
	 */
	public function test_does_not_clear_a_price(): void {
		$product = $this->linked();
		$product->set_regular_price( '' );
		$product->save();

		$this->job->run( $product->get_id() );

		$this->assertSame( array(), $this->kit->stackin->requests() );
		$link = ProductLink::get( Media::fresh( $product->get_id() ) ?? $product, self::SCOPE );
		$this->assertNotNull( $link );
		$this->assertSame( '', ( $link['store']['price'] ?? null ) );
	}

	/**
	 * A refusal of one field does not hold the others, and is not sent again.
	 */
	public function test_a_refused_field_does_not_block_the_rest(): void {
		$product = $this->linked();
		$product->set_sku( 'CAM-2' );
		$product->set_regular_price( '60.00' );
		$product->save();
		$this->kit->stackin->will_answer( 409, array( 'detail' => 'duplicated' ) )->will_answer( 200, $this->item( array( 'unit_price' => '60.00' ) ) );
		EditJob::unschedule();

		$this->job->run( $product->get_id() );

		$this->assertCount( 2, $this->kit->stackin->requests() );
		$this->assertSame( array(), $this->queued() );
		$link = ProductLink::get( Media::fresh( $product->get_id() ) ?? $product, self::SCOPE );
		$this->assertNotNull( $link );
		$this->assertSame( 'CAM-2', ( $link['store']['sku'] ?? null ) );
		$this->assertSame( 'CAM-1', ( $link['stackin']['sku'] ?? null ) );
	}

	/**
	 * A busy Stackin gets the product again later, and the values stay to be compared.
	 */
	public function test_tries_again_when_stackin_is_busy(): void {
		$product = $this->linked();
		$product->set_regular_price( '60.00' );
		$product->save();
		$this->kit->stackin->will_answer( 503, array( 'detail' => 'busy' ) );
		EditJob::unschedule();

		$this->job->run( $product->get_id() );

		$this->assertSame( array( array( $product->get_id(), 2 ) ), $this->queued() );
		$link = ProductLink::get( Media::fresh( $product->get_id() ) ?? $product, self::SCOPE );
		$this->assertNotNull( $link );
		$this->assertSame( '50.00', ( $link['store']['price'] ?? null ) );
	}

	/**
	 * An item deleted at Stackin ends the link, so the product enters the catalog again when it is sold.
	 */
	public function test_forgets_a_deleted_item(): void {
		$product = $this->linked();
		$product->set_regular_price( '60.00' );
		$product->save();
		$this->kit->stackin->will_answer( 404, array( 'detail' => 'gone' ) );

		$this->job->run( $product->get_id() );

		$this->assertSame( '', ProductLink::id( Media::fresh( $product->get_id() ) ?? $product, self::SCOPE ) );
	}

	/**
	 * A variable product has no price of its own to send.
	 */
	public function test_a_variable_product_has_no_price(): void {
		$product = new WC_Product_Variable();
		$product->set_name( 'Camiseta' );
		$product->save();

		$this->assertSame( '', ProductLink::store_values( $product )['price'] );
	}

	/**
	 * Arguments of the jobs that wait.
	 *
	 * @return list<array<array-key, mixed>>
	 */
	private function queued(): array {
		$jobs = as_get_scheduled_actions(
			array(
				'hook'     => EditJob::HOOK,
				'status'   => 'pending',
				'per_page' => 50,
			)
		);

		return array_values( array_map( static fn ( $job ): array => $job->get_args(), $jobs ) );
	}

	/**
	 * Item as Stackin answers a change.
	 *
	 * @param array<string, string> $changes What the item has after the change.
	 * @return array<string, string>
	 */
	private function item( array $changes ): array {
		return $changes + array(
			'id'          => 'item-1',
			'kind'        => 'product',
			'description' => 'Camiseta',
			'code'        => 'CAM-1',
			'unit_price'  => '50.00',
		);
	}

	/**
	 * Saves a product linked to an item with the values of both sides seen.
	 *
	 * @param array<string, mixed> $props Product properties that replace the defaults.
	 * @param string               $scope Company and environment of the item.
	 */
	private function linked( array $props = array(), string $scope = self::SCOPE ): WC_Product {
		$product = OrderFactory::product( array( 'sku' => 'CAM-1' ) + $props );
		ProductLink::save( $product, $scope, 'item-1', ProductLink::store_values( $product ), ProductLink::store_values( $product ) );

		return $product;
	}
}
