<?php
/**
 * Products of the store that enter the catalog.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Products;

use ActionScheduler_Store;
use RuntimeException;
use Stackin\WooCommerce\Connection\Connection;
use Stackin\WooCommerce\Connection\ConnectionError;
use Stackin\WooCommerce\Connection\ConnectionStore;
use Stackin\WooCommerce\Connection\DatabaseLock;
use Stackin\WooCommerce\Connection\KeepAlive;
use Stackin\WooCommerce\Images\Media;
use Stackin\WooCommerce\Invoice\Catalog;
use Stackin\WooCommerce\Panel\AccountStore;
use Stackin\WooCommerce\Vendor\Stackin\Errors\ApiError;
use Stackin\WooCommerce\Vendor\Stackin\Errors\ConnectionFailedError;
use Stackin\WooCommerce\Vendor\Stackin\Errors\RateLimitedError;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Gives an item in the catalog to a published product that has none, when the merchant ticked the option or clicked the button.
 */
final class NewProductJob {

	public const HOOK = 'stackin_add_product_to_catalog';
	public const SCAN = 'stackin_scan_products_for_catalog';

	private const ATTEMPTS   = 5;
	private const DELAY      = 5 * MINUTE_IN_SECONDS;
	private const BATCH      = 100;
	private const PER_MINUTE = 20;

	/**
	 * Takes its collaborators.
	 *
	 * @param ConnectionStore $store    Storage of the connection.
	 * @param Catalog         $catalog  Items of the products.
	 * @param AccountStore    $accounts Id of the store at Stackin.
	 */
	public function __construct(
		private readonly ConnectionStore $store,
		private readonly Catalog $catalog,
		private readonly AccountStore $accounts
	) {}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( self::HOOK, array( $this, 'run' ), 10, 3 );
		add_action( self::SCAN, array( $this, 'scan' ) );
		add_action( 'woocommerce_new_product', array( $this, 'product_saved' ), 30 );
		add_action( 'woocommerce_update_product', array( $this, 'product_saved' ), 30 );
	}

	/**
	 * Queues a published product that has no item in the company and the environment of the connection.
	 *
	 * @param int $product_id Id of the product.
	 */
	public function product_saved( int $product_id ): void {
		$connection = Options::sends_new_products() ? $this->store->get() : null;
		$product    = null === $connection ? null : wc_get_product( $product_id );

		if ( null !== $connection && $product instanceof WC_Product && self::needs_item( $product, $connection ) ) {
			self::enqueue( $product_id, 0, false );
		}
	}

	/**
	 * Goes through the published products, a page at a time, and queues the ones without an item spread over time, so that the requests stay under the limit of Stackin.
	 *
	 * @param int $page Page of the products, from 1.
	 */
	public function scan( int $page = 1 ): void {
		$connection = $this->store->get();

		if ( null === $connection ) {
			return;
		}

		$ids = wc_get_products(
			array(
				'status'  => 'publish',
				'limit'   => self::BATCH,
				'page'    => $page,
				'orderby' => 'ID',
				'order'   => 'ASC',
				'return'  => 'ids',
			)
		);
		$ids = is_array( $ids ) ? $ids : array();
		$at  = ( $page - 1 ) * self::BATCH;

		foreach ( $ids as $product_id ) {
			$product = wc_get_product( (int) $product_id );

			if ( $product instanceof WC_Product && self::needs_item( $product, $connection ) ) {
				self::enqueue( (int) $product_id, intdiv( $at, self::PER_MINUTE ) * MINUTE_IN_SECONDS, true );
				++$at;
			}
		}

		if ( count( $ids ) >= self::BATCH ) {
			as_schedule_single_action( time(), self::SCAN, array( $page + 1 ), KeepAlive::GROUP );
		}
	}

	/**
	 * Queues the scan of every published product.
	 *
	 * @return bool Whether it was not queued yet.
	 */
	public static function enqueue_all(): bool {
		$waiting = as_get_scheduled_actions(
			array(
				'hook'     => self::SCAN,
				'group'    => KeepAlive::GROUP,
				'status'   => ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 1,
			),
			'ids'
		);

		return array() === $waiting && 0 !== as_enqueue_async_action( self::SCAN, array( 1 ), KeepAlive::GROUP );
	}

	/**
	 * Whether a product has no item yet and is on sale in the store.
	 *
	 * @param WC_Product $product    Product.
	 * @param Connection $connection Connection in force.
	 */
	public static function needs_item( WC_Product $product, Connection $connection ): bool {
		return 'publish' === $product->get_status() && '' === Catalog::known_id( $product, $connection );
	}

	/**
	 * Gives an item to one product, while no other process does.
	 *
	 * @param int  $product_id Id of the product.
	 * @param int  $attempt    Which attempt this is.
	 * @param bool $is_manual  Whether the merchant asked for it with the button.
	 */
	public function run( int $product_id, int $attempt = 1, bool $is_manual = false ): void {
		if ( null === $this->store->get() || ( ! $is_manual && ! Options::sends_new_products() ) ) {
			return;
		}

		$lock = new DatabaseLock( 0, "new_product_{$product_id}" );

		try {
			$lock->acquire();
		} catch ( RuntimeException ) {
			self::add( MINUTE_IN_SECONDS, $product_id, $attempt, $is_manual );

			return;
		}

		try {
			$this->work( $product_id, $attempt, $is_manual );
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
			as_unschedule_all_actions( self::SCAN );
		}
	}

	/**
	 * Finds or creates the item of a product, and tries again later when Stackin does not answer.
	 *
	 * @param int  $product_id Id of the product.
	 * @param int  $attempt    Which attempt this is.
	 * @param bool $is_manual  Whether the merchant asked for it with the button.
	 */
	private function work( int $product_id, int $attempt, bool $is_manual ): void {
		$connection = $this->store->get();
		$product    = null === $connection ? null : Media::fresh( $product_id );
		$account    = $this->accounts->get()['id'];

		if ( null === $connection || null === $product || '' === $account || ! self::needs_item( $product, $connection ) ) {
			return;
		}

		$retry = 0;

		try {
			$this->catalog->item( $product, $account, $connection );
		} catch ( ConnectionError ) {
			return;
		} catch ( RateLimitedError $error ) {
			$retry = max( self::DELAY * 2 ** ( $attempt - 1 ), (int) $error->retryAfter );
		} catch ( ApiError $error ) {
			if ( $error->statusCode < 500 ) {
				wc_get_logger()->warning( "Stackin refused the item of product {$product_id}: {$error->statusCode}.", array( 'source' => 'stackin' ) );

				return;
			}

			$retry = self::DELAY * 2 ** ( $attempt - 1 );
		} catch ( ConnectionFailedError | RuntimeException ) {
			$retry = self::DELAY * 2 ** ( $attempt - 1 );
		}

		if ( $retry > 0 && $attempt < self::ATTEMPTS ) {
			self::add( $retry, $product_id, $attempt + 1, $is_manual );
		}
	}

	/**
	 * Queues a product, unless it waits.
	 *
	 * @param int  $product_id Id of the product.
	 * @param int  $delay      Seconds to wait.
	 * @param bool $is_manual  Whether the merchant asked for it with the button.
	 */
	private static function enqueue( int $product_id, int $delay, bool $is_manual ): void {
		foreach ( array( true, false ) as $manual ) {
			$waiting = as_get_scheduled_actions(
				array(
					'hook'     => self::HOOK,
					'args'     => array( $product_id, 1, $manual ),
					'group'    => KeepAlive::GROUP,
					'status'   => ActionScheduler_Store::STATUS_PENDING,
					'per_page' => 1,
				),
				'ids'
			);

			if ( array() !== $waiting ) {
				return;
			}
		}

		self::add( $delay, $product_id, 1, $is_manual );
	}

	/**
	 * Stores the job of a product.
	 *
	 * @param int  $delay      Seconds to wait.
	 * @param int  $product_id Id of the product.
	 * @param int  $attempt    Which attempt it is.
	 * @param bool $is_manual  Whether the merchant asked for it with the button.
	 */
	private static function add( int $delay, int $product_id, int $attempt, bool $is_manual ): void {
		as_schedule_single_action( time() + $delay, self::HOOK, array( $product_id, $attempt, $is_manual ), KeepAlive::GROUP );
	}
}
