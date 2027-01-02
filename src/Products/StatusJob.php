<?php
/**
 * Products that follow the active state of their item.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Products;

use ActionScheduler_Store;
use RuntimeException;
use Stackin\WooCommerce\Connection\Api;
use Stackin\WooCommerce\Connection\ConnectionError;
use Stackin\WooCommerce\Connection\ConnectionStore;
use Stackin\WooCommerce\Connection\DatabaseLock;
use Stackin\WooCommerce\Connection\KeepAlive;
use Stackin\WooCommerce\Images\ImageJob;
use Stackin\WooCommerce\Images\Media;
use Stackin\WooCommerce\Invoice\Catalog;
use Stackin\WooCommerce\Invoice\CatalogItem;
use Stackin\WooCommerce\Invoice\ProductLink;
use Stackin\WooCommerce\Vendor\Stackin\Errors\ApiError;
use Stackin\WooCommerce\Vendor\Stackin\Errors\ConnectionFailedError;
use Stackin\WooCommerce\Vendor\Stackin\Errors\RateLimitedError;
use Stackin\WooCommerce\Vendor\Stackin\Items;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Takes to draft the published product whose item is inactive at Stackin, and publishes again only the ones it took. Stackin wins.
 */
final class StatusJob {

	public const HOOK = 'stackin_apply_item_status';
	public const ALL  = 'stackin_apply_item_status_to_all';
	public const META = '_stackin_drafted';

	private const ATTEMPTS   = 5;
	private const DELAY      = 5 * MINUTE_IN_SECONDS;
	private const PER_MINUTE = 20;

	/**
	 * Takes its collaborators.
	 *
	 * @param ConnectionStore $store Storage of the connection.
	 * @param Api             $api   Calls to the API.
	 */
	public function __construct(
		private readonly ConnectionStore $store,
		private readonly Api $api
	) {}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( self::HOOK, array( $this, 'run' ), 10, 2 );
		add_action( self::ALL, array( $this, 'run_all' ) );
		add_filter( 'woocommerce_duplicate_product_exclude_meta', array( $this, 'exclude_from_copy' ) );
	}

	/**
	 * Keeps the mark out of the copy of a product.
	 *
	 * @param array<array-key, mixed> $keys Meta keys that a copy leaves out.
	 * @return array<array-key, mixed>
	 */
	public function exclude_from_copy( array $keys ): array {
		return array( ...$keys, self::META );
	}

	/**
	 * Queues the products that have an item.
	 *
	 * @return bool Whether it was not queued yet.
	 */
	public static function enqueue_all(): bool {
		$waiting = as_get_scheduled_actions(
			array(
				'hook'     => self::ALL,
				'group'    => KeepAlive::GROUP,
				'status'   => ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 1,
			),
			'ids'
		);

		return array() === $waiting && 0 !== as_enqueue_async_action( self::ALL, array(), KeepAlive::GROUP );
	}

	/**
	 * Spreads the products over time, so that the requests stay under the limit of Stackin.
	 */
	public function run_all(): void {
		$connection = $this->store->get();

		if ( null === $connection || ! Options::drafts_inactive() ) {
			return;
		}

		foreach ( ImageJob::products( Catalog::META, Catalog::scope( $connection ) ) as $position => $product_id ) {
			self::add( intdiv( $position, self::PER_MINUTE ) * MINUTE_IN_SECONDS, $product_id, 1 );
		}
	}

	/**
	 * Applies the state of the item to one product, while no other process does.
	 *
	 * @param int $product_id Id of the product.
	 * @param int $attempt    Which attempt this is.
	 */
	public function run( int $product_id, int $attempt = 1 ): void {
		if ( ! Options::drafts_inactive() || null === $this->store->get() ) {
			return;
		}

		$lock = new DatabaseLock( 0, "status_{$product_id}" );

		try {
			$lock->acquire();
		} catch ( RuntimeException ) {
			self::add( MINUTE_IN_SECONDS, $product_id, $attempt );

			return;
		}

		try {
			$this->work( $product_id, $attempt );
		} finally {
			$lock->release();
		}
	}

	/**
	 * Removes the pending jobs, when the plugin is deactivated.
	 */
	public static function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK );
			as_unschedule_all_actions( self::ALL );
		}
	}

	/**
	 * Reads the item of a product and changes the status of the product to match it.
	 *
	 * @param int $product_id Id of the product.
	 * @param int $attempt    Which attempt this is.
	 */
	private function work( int $product_id, int $attempt ): void {
		$connection = $this->store->get();
		$product    = null === $connection ? null : Media::fresh( $product_id );
		$item_id    = null === $connection || null === $product ? '' : Catalog::known_id( $product, $connection );

		if ( null === $product || '' === $item_id ) {
			return;
		}

		try {
			$item = CatalogItem::from_array( $this->api->call( Items::class, static fn ( Items $client ): array => $client->get( $item_id ) ) );
		} catch ( ConnectionError ) {
			return;
		} catch ( RateLimitedError $error ) {
			$this->again( $product_id, $attempt, max( self::DELAY * 2 ** ( $attempt - 1 ), (int) $error->retryAfter ) );

			return;
		} catch ( ApiError $error ) {
			if ( $error->statusCode >= 500 ) {
				$this->again( $product_id, $attempt, self::DELAY * 2 ** ( $attempt - 1 ) );
			}

			return;
		} catch ( ConnectionFailedError | RuntimeException ) {
			$this->again( $product_id, $attempt, self::DELAY * 2 ** ( $attempt - 1 ) );

			return;
		}

		self::apply( $product, $item );
	}

	/**
	 * Takes a published product to draft while its item is inactive, and publishes again the product it took to draft once the item is active.
	 *
	 * @param WC_Product  $product Product.
	 * @param CatalogItem $item    Its item.
	 */
	public static function apply( WC_Product $product, CatalogItem $item ): void {
		if ( ! $item->is_active && 'publish' === $product->get_status() ) {
			$product->set_status( 'draft' );
			$product->update_meta_data( self::META, 'yes' );
			$product->save();

			return;
		}

		if ( ! $item->is_active || 'yes' !== $product->get_meta( self::META ) ) {
			return;
		}

		if ( 'draft' === $product->get_status() ) {
			$product->set_status( 'publish' );
		}

		$product->delete_meta_data( self::META );
		$product->save();
	}

	/**
	 * Tries again later, up to the last attempt.
	 *
	 * @param int $product_id Id of the product.
	 * @param int $attempt    Which attempt this was.
	 * @param int $delay      Seconds to wait.
	 */
	private function again( int $product_id, int $attempt, int $delay ): void {
		if ( $attempt < self::ATTEMPTS ) {
			self::add( $delay, $product_id, $attempt + 1 );
		}
	}

	/**
	 * Stores the job of a product.
	 *
	 * @param int $delay      Seconds to wait.
	 * @param int $product_id Id of the product.
	 * @param int $attempt    Which attempt it is.
	 */
	private static function add( int $delay, int $product_id, int $attempt ): void {
		as_schedule_single_action( time() + $delay, self::HOOK, array( $product_id, $attempt ), KeepAlive::GROUP );
	}
}
