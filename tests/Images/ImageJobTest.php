<?php
/**
 * Background work of the images.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests\Images;

use Stackin\WooCommerce\Connection\Api;
use Stackin\WooCommerce\Images\ImageDownload;
use Stackin\WooCommerce\Images\ImageError;
use Stackin\WooCommerce\Images\ImageJob;
use Stackin\WooCommerce\Images\ImageState;
use Stackin\WooCommerce\Images\ImageSync;
use Stackin\WooCommerce\Images\Media;
use Stackin\WooCommerce\Plugin;
use Stackin\WooCommerce\Invoice\Catalog;
use Stackin\WooCommerce\Tests\Support\ConnectionKit;
use Stackin\WooCommerce\Tests\Support\FakeGallery;
use Stackin\WooCommerce\Tests\Support\OrderFactory;
use WC_Product;
use WP_UnitTestCase;

/**
 * Covers ImageJob.
 */
final class ImageJobTest extends WP_UnitTestCase {

	/**
	 * A connected store.
	 *
	 * @var ConnectionKit
	 */
	private ConnectionKit $kit;

	/**
	 * Job under test.
	 *
	 * @var ImageJob
	 */
	private ImageJob $job;

	/**
	 * Connects the store.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->kit = new ConnectionKit();
		$this->kit->connect();
		$this->job = new ImageJob( $this->kit->store, $this->kit->accounts, new ImageSync( $this->kit->api, new Media( new ImageDownload() ) ) );
	}

	/**
	 * The merchant's request queues only the products of the catalog, once each.
	 */
	public function test_queues_the_products_of_the_catalog(): void {
		$linked = $this->linked();
		$this->linked( array(), 'outra:homologation' );
		OrderFactory::product();

		$this->assertTrue( ImageJob::enqueue_all() );
		$this->assertFalse( ImageJob::enqueue_all() );

		$this->job->run_all();
		$this->job->run_all();

		$this->assertSame( array( array( $linked->get_id(), 1, false ) ), $this->queued() );
	}

	/**
	 * A change of the images queues the product only when the merchant chose it.
	 */
	public function test_follows_the_choice_of_the_merchant(): void {
		$product = $this->linked( array( 'image_id' => self::factory()->attachment->create() ) );

		$this->job->product_saved( $product->get_id() );
		$this->assertSame( array(), $this->queued() );

		update_option( ImageJob::AUTOMATIC_OPTION, 'yes' );
		$this->job->product_saved( $product->get_id() );
		$this->assertSame( array( array( $product->get_id(), 1, false ) ), $this->queued() );
	}

	/**
	 * Saving a product without changing its images queues nothing.
	 */
	public function test_ignores_a_save_that_changes_no_image(): void {
		update_option( ImageJob::AUTOMATIC_OPTION, 'yes' );
		$attachment = self::factory()->attachment->create();
		$product    = $this->linked( array( 'image_id' => $attachment ) );
		( new ImageState( 'item-1', seen: array( $attachment ) ) )->save( $product );

		$this->job->product_saved( $product->get_id() );

		$this->assertSame( array(), $this->queued() );
	}

	/**
	 * A busy Stackin gets the product again later, and the merchant is told after the last try.
	 */
	public function test_tries_again_and_then_tells(): void {
		$product = $this->linked();
		$this->kit->stackin->will_answer( 503, array( 'detail' => 'busy' ) )->will_answer( 503, array( 'detail' => 'busy' ) );

		$this->job->run( $product->get_id() );
		$this->assertSame( array( array( $product->get_id(), 2, false ) ), $this->queued() );

		$this->job->run( $product->get_id(), 5 );
		$this->assertCount( 1, $this->queued() );
		$this->assertSame( array( ImageError::UNAVAILABLE ), ImageState::problems( $this->fresh( $product ) ) );
	}

	/**
	 * The time that Stackin asks for is respected, and a refused permission is told at once.
	 */
	public function test_waits_what_stackin_asks_and_does_not_insist_on_a_refusal(): void {
		$product = $this->linked();
		$this->kit->stackin->will_answer( 429, array( 'detail' => 'slow down' ), array( 'Retry-After' => '7200' ) )->will_answer( 403, array( 'detail' => 'no' ) );

		$this->job->run( $product->get_id() );
		$this->assertGreaterThan( time() + 7000, as_next_scheduled_action( ImageJob::HOOK ) );

		$this->job->run( $product->get_id() );
		$this->assertCount( 1, $this->queued() );
		$this->assertSame( array( ImageError::DENIED ), ImageState::problems( $this->fresh( $product ) ) );
	}

	/**
	 * What does not fit the time of a run goes on in another job.
	 */
	public function test_goes_on_in_another_job(): void {
		$attachment = self::factory()->attachment->create_object(
			array(
				'file'           => 'a.png',
				'post_mime_type' => 'image/png',
			)
		);
		$product    = $this->linked( array( 'image_id' => $attachment ) );
		$gallery    = new FakeGallery();
		$api        = new Api( $this->kit->store, $this->kit->lock, $gallery->attach( ... ) );

		$gallery->reference = "woocommerce:{$this->kit->accounts->get()['id']}:product:{$product->get_id()}";
		( new ImageJob( $this->kit->store, $this->kit->accounts, new ImageSync( $api, new Media( new ImageDownload() ), 0 ) ) )->run( $product->get_id() );

		$this->assertSame( array( array( $product->get_id(), 1, true ) ), $this->queued() );
	}

	/**
	 * A product that cannot sync is not queued again by a save that changes no image.
	 */
	public function test_does_not_insist_on_every_save(): void {
		update_option( ImageJob::AUTOMATIC_OPTION, 'yes' );
		$product = $this->linked( array( 'image_id' => self::factory()->attachment->create() ) );
		$this->kit->stackin->will_answer( 404, array( 'detail' => array( 'code' => 'ITEM_NOT_FOUND' ) ) );
		$this->job->run( $product->get_id() );

		$this->job->product_saved( $product->get_id() );

		$this->assertSame( array(), $this->queued() );
	}

	/**
	 * The plugin adds the hooks, and deactivating it removes what waits.
	 */
	public function test_is_part_of_the_plugin(): void {
		$this->assertTrue( has_action( ImageJob::HOOK ) );
		$this->assertTrue( has_action( ImageJob::ALL ) );
		$this->assertContains( Catalog::META, apply_filters( 'woocommerce_duplicate_product_exclude_meta', array(), array() ) );

		ImageJob::enqueue_all();
		$this->kit->store->clear();
		( new Plugin( dirname( __DIR__, 2 ) . '/stackin-nfe-for-woocommerce.php' ) )->deactivate();
		$this->assertFalse( as_has_scheduled_action( ImageJob::ALL ) );
	}

	/**
	 * An item deleted at Stackin is told and not tried again.
	 */
	public function test_tells_that_the_item_is_gone(): void {
		$product = $this->linked();
		$this->kit->stackin->will_answer( 404, array( 'detail' => array( 'code' => 'ITEM_NOT_FOUND' ) ) );

		$this->job->run( $product->get_id() );

		$this->assertSame( array(), $this->queued() );
		$this->assertSame( array( ImageError::ITEM_GONE ), ImageState::problems( $this->fresh( $product ) ) );
	}

	/**
	 * A product without an item, one of another company and one in the trash ask nothing.
	 */
	public function test_asks_nothing_about_a_product_without_an_item(): void {
		$this->job->run( OrderFactory::product()->get_id() );

		$other = $this->linked( array(), 'outra:homologation' );
		$this->job->run( $other->get_id() );

		$trashed = $this->linked();
		$trashed->delete();
		$this->job->run( $trashed->get_id() );

		$this->assertSame( array(), $this->kit->stackin->requests() );
	}

	/**
	 * A copy of a product does not take its item.
	 */
	public function test_a_copy_starts_without_the_item(): void {
		$this->assertSame( array( 'other', Catalog::META, ImageState::META, ImageState::PROBLEMS_META ), $this->job->exclude_from_copy( array( 'other' ) ) );
	}

	/**
	 * Arguments of the jobs that wait.
	 *
	 * @return list<array<array-key, mixed>>
	 */
	private function queued(): array {
		$jobs = as_get_scheduled_actions(
			array(
				'hook'     => ImageJob::HOOK,
				'status'   => 'pending',
				'per_page' => 50,
			)
		);

		return array_values( array_map( static fn ( $job ): array => $job->get_args(), $jobs ) );
	}

	/**
	 * Saves a product that has an item.
	 *
	 * @param array<string, mixed> $props Product properties that replace the defaults.
	 * @param string               $scope Company and environment of the item.
	 */
	private function linked( array $props = array(), string $scope = ConnectionKit::COMPANY_ID . ':homologation' ): WC_Product {
		$product = OrderFactory::product( $props );
		$product->update_meta_data(
			Catalog::META,
			array(
				'scope' => $scope,
				'id'    => 'item-1',
			)
		);
		$product->save_meta_data();

		return $product;
	}

	/**
	 * The product as the database has it.
	 *
	 * @param WC_Product $product Product.
	 */
	private function fresh( WC_Product $product ): WC_Product {
		return Media::fresh( $product->get_id() ) ?? $product;
	}
}
