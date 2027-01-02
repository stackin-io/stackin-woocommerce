<?php
/**
 * Background work of the images.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Images;

use ActionScheduler_Store;
use RuntimeException;
use Stackin\WooCommerce\Connection\Connection;
use Stackin\WooCommerce\Connection\ConnectionError;
use Stackin\WooCommerce\Connection\ConnectionStore;
use Stackin\WooCommerce\Connection\DatabaseLock;
use Stackin\WooCommerce\Connection\KeepAlive;
use Stackin\WooCommerce\Invoice\Catalog;
use Stackin\WooCommerce\Panel\AccountStore;
use Stackin\WooCommerce\Vendor\Stackin\Errors\ApiError;
use Stackin\WooCommerce\Vendor\Stackin\Errors\ConnectionFailedError;
use Stackin\WooCommerce\Vendor\Stackin\Errors\RateLimitedError;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Syncs the images of the products that have an item at Stackin, when the merchant asks or, if the merchant chose it, when the images of a product change.
 */
final class ImageJob {

	public const HOOK             = 'stackin_sync_product_images';
	public const ALL              = 'stackin_sync_all_images';
	public const AUTOMATIC_OPTION = 'stackin_image_sync';

	private const ATTEMPTS   = 5;
	private const DELAY      = 5 * MINUTE_IN_SECONDS;
	private const PER_MINUTE = 20;

	/**
	 * Takes its collaborators.
	 *
	 * @param ConnectionStore $store    Storage of the connection.
	 * @param AccountStore    $accounts Identity of the store at Stackin.
	 * @param ImageSync       $sync     Syncs one product.
	 */
	public function __construct(
		private readonly ConnectionStore $store,
		private readonly AccountStore $accounts,
		private readonly ImageSync $sync
	) {}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( self::HOOK, array( $this, 'run' ), 10, 3 );
		add_action( self::ALL, array( $this, 'run_all' ) );
		add_action( 'woocommerce_update_product', array( $this, 'product_saved' ) );
		add_filter( 'woocommerce_duplicate_product_exclude_meta', array( $this, 'exclude_from_copy' ) );
	}

	/**
	 * Whether a product syncs by itself.
	 */
	public static function is_automatic(): bool {
		return 'yes' === get_option( self::AUTOMATIC_OPTION, 'no' );
	}

	/**
	 * Keeps the item and the images of a product out of its copy, which gets its own.
	 *
	 * @param array<array-key, mixed> $keys Meta keys that a copy leaves out.
	 * @return array<array-key, mixed>
	 */
	public function exclude_from_copy( array $keys ): array {
		return array( ...$keys, Catalog::META, ImageState::META, ImageState::PROBLEMS_META );
	}

	/**
	 * Queues a product whose images changed in the store.
	 *
	 * @param int $product_id Id of the product.
	 */
	public function product_saved( int $product_id ): void {
		$connection = self::is_automatic() && ! Media::is_saving() ? $this->store->get() : null;
		$product    = null === $connection ? null : wc_get_product( $product_id );

		if ( null === $connection || ! $product instanceof WC_Product ) {
			return;
		}

		$item_id = Catalog::known_id( $product, $connection );

		if ( '' !== $item_id && ImageState::of( $product, $item_id )->seen !== Media::of( $product ) ) {
			self::enqueue( $product_id );
		}
	}

	/**
	 * Queues a product that got its item at Stackin, if the merchant chose the sync.
	 *
	 * @param int $product_id Id of the product.
	 */
	public static function product_linked( int $product_id ): void {
		if ( self::is_automatic() ) {
			self::enqueue( $product_id );
		}
	}

	/**
	 * Queues every product that has an item at Stackin.
	 *
	 * @return bool Whether it was not queued yet.
	 */
	public static function enqueue_all(): bool {
		if ( self::is_waiting( self::ALL, array() ) ) {
			return false;
		}

		return 0 !== as_enqueue_async_action( self::ALL, array(), KeepAlive::GROUP );
	}

	/**
	 * Spreads the products over time, so that the requests stay under the limit of Stackin.
	 */
	public function run_all(): void {
		$connection = $this->store->get();

		if ( null === $connection ) {
			return;
		}

		foreach ( self::products( Catalog::META, Catalog::scope( $connection ) ) as $position => $product_id ) {
			self::enqueue( $product_id, intdiv( $position, self::PER_MINUTE ) * MINUTE_IN_SECONDS );
		}
	}

	/**
	 * Syncs one product, while no other process does.
	 *
	 * @param int  $product_id Id of the product.
	 * @param int  $attempt    Which attempt this is.
	 * @param bool $continues  Whether it goes on with a run that ended by time.
	 */
	public function run( int $product_id, int $attempt = 1, bool $continues = false ): void {
		$connection = $this->store->get();

		if ( null === $connection ) {
			return;
		}

		$lock = new DatabaseLock( 0, "images_{$product_id}" );

		try {
			$lock->acquire();
		} catch ( RuntimeException ) {
			self::add( MINUTE_IN_SECONDS, $product_id, $attempt, $continues );

			return;
		}

		try {
			$this->work( $product_id, $connection, $attempt, $continues );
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
	 * Products that have a meta key, oldest first.
	 *
	 * @param string $meta_key Meta key.
	 * @param string $contains Text that the value has, empty for any value.
	 * @param int    $limit    Most products, -1 for all.
	 * @return list<int>
	 */
	public static function products( string $meta_key, string $contains = '', int $limit = -1 ): array {
		return array_values(
			get_posts(
				array(
					'post_type'      => 'product',
					'post_status'    => array( 'publish', 'private', 'draft', 'pending', 'future' ),
					'posts_per_page' => $limit,
					'fields'         => 'ids',
					'orderby'        => 'ID',
					'order'          => 'ASC',
					'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
						array(
							'key'     => $meta_key,
							'value'   => $contains,
							'compare' => 'LIKE',
						),
					),
				)
			)
		);
	}

	/**
	 * Syncs one product and decides what comes next.
	 *
	 * @param int        $product_id Id of the product.
	 * @param Connection $connection Connection in force.
	 * @param int        $attempt    Which attempt this is.
	 * @param bool       $continues  Whether it goes on with a run that ended by time.
	 */
	private function work( int $product_id, Connection $connection, int $attempt, bool $continues ): void {
		$product = Media::fresh( $product_id );
		$item_id = null === $product || 'trash' === $product->get_status() ? '' : Catalog::known_id( $product, $connection );

		if ( null === $product || '' === $item_id ) {
			return;
		}

		$delay  = self::DELAY * 2 ** ( $attempt - 1 );
		$reason = ImageError::UNAVAILABLE;

		try {
			if ( $this->sync->run( $product, $item_id, $this->accounts->get()['id'], $continues ) ) {
				self::add( 0, $product_id, 1, true );
			}

			return;
		} catch ( ConnectionError ) {
			return;
		} catch ( RateLimitedError $error ) {
			$delay = max( $delay, (int) $error->retryAfter );
			$cause = '429';
		} catch ( ApiError $error ) {
			$cause = (string) $error->statusCode;

			if ( $error->statusCode < 500 ) {
				$attempt = self::ATTEMPTS;
				$reason  = ImageError::DENIED;
			}
		} catch ( ConnectionFailedError | RuntimeException ) {
			$cause = 'no answer';
		}

		if ( $attempt < self::ATTEMPTS ) {
			self::add( $delay, $product_id, $attempt + 1, $continues );

			return;
		}

		ImageState::of( $product, $item_id )->stop( $product, $reason );
		wc_get_logger()->warning( "The images of product {$product_id} were not synced with Stackin: {$cause}.", array( 'source' => 'stackin' ) );
	}

	/**
	 * Queues a product, unless it waits.
	 *
	 * @param int $product_id Id of the product.
	 * @param int $delay      Seconds to wait.
	 */
	private static function enqueue( int $product_id, int $delay = 0 ): void {
		if ( ! self::is_waiting( self::HOOK, array( $product_id, 1, false ) ) ) {
			self::add( $delay, $product_id, 1, false );
		}
	}

	/**
	 * Stores the job of a product.
	 *
	 * @param int  $delay      Seconds to wait.
	 * @param int  $product_id Id of the product.
	 * @param int  $attempt    Which attempt it is.
	 * @param bool $continues  Whether it goes on with a run that ended by time.
	 */
	private static function add( int $delay, int $product_id, int $attempt, bool $continues ): void {
		as_schedule_single_action( time() + $delay, self::HOOK, array( $product_id, $attempt, $continues ), KeepAlive::GROUP );
	}

	/**
	 * Whether a job waits.
	 *
	 * @param string         $hook      Hook of the job.
	 * @param list<int|bool> $arguments Arguments of the job.
	 */
	private static function is_waiting( string $hook, array $arguments ): bool {
		$waiting = as_get_scheduled_actions(
			array(
				'hook'     => $hook,
				'args'     => $arguments,
				'group'    => KeepAlive::GROUP,
				'status'   => ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 1,
			),
			'ids'
		);

		return array() !== $waiting;
	}
}
