<?php
/**
 * Edits of a product that go to its item.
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
 * Sends the fields a product changed in the store to its item, and only those. Where both sides changed, the store wins.
 */
final class EditJob {

	public const HOOK = 'stackin_send_product_edits';
	public const SEED = 'stackin_seed_product_values';

	private const ATTEMPTS = 5;
	private const DELAY    = 5 * MINUTE_IN_SECONDS;
	private const BATCH    = 100;
	private const COLUMNS  = array(
		'name'  => 'description',
		'sku'   => 'code',
		'price' => 'unit_price',
	);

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
		add_action( self::SEED, array( $this, 'seed' ) );
		add_action( 'woocommerce_update_product', array( $this, 'product_saved' ), 20 );
		add_action( 'add_option_' . Options::SEND_EDITS, array( $this, 'option_added' ), 10, 2 );
		add_action( 'update_option_' . Options::SEND_EDITS, array( $this, 'option_updated' ), 10, 2 );
	}

	/**
	 * Queues a linked product whose name, SKU or price changed in the store. A product saved for another reason, as a stock sale is, finds nothing changed and calls nothing.
	 *
	 * @param int $product_id Id of the product.
	 */
	public function product_saved( int $product_id ): void {
		$connection = Options::sends_edits() ? $this->store->get() : null;
		$product    = null === $connection ? null : wc_get_product( $product_id );

		if ( null === $connection || ! $product instanceof WC_Product ) {
			return;
		}

		$scope = Catalog::scope( $connection );
		$link  = ProductLink::get( $product, $scope );

		if ( null === $link ) {
			return;
		}

		if ( array() !== ProductLink::changed( $product, $link ) ) {
			self::enqueue( $product_id );

			return;
		}

		ProductLink::seed( $product, $scope );
	}

	/**
	 * Starts recording the values of the products when the option is created already on.
	 *
	 * @param string $option Name of the option.
	 * @param mixed  $value  New value.
	 */
	public function option_added( string $option, mixed $value ): void {
		$this->option_updated( 'no', $value );
	}

	/**
	 * Starts recording the values of the products when the option is turned on, so that the switch writes nothing by itself.
	 *
	 * @param mixed $old   Old value.
	 * @param mixed $value New value.
	 */
	public function option_updated( mixed $old, mixed $value ): void {
		if ( 'yes' === $value && 'yes' !== $old ) {
			self::schedule_seed( 0 );
		}
	}

	/**
	 * Records the values of the linked products that have none yet, a batch at a time.
	 *
	 * @param int $after Id of the last product of the previous batch.
	 */
	public function seed( int $after = 0 ): void {
		$connection = $this->store->get();

		if ( null === $connection ) {
			return;
		}

		$scope = Catalog::scope( $connection );
		$ids   = array_values( array_filter( ImageJob::products( Catalog::META, $scope ), static fn ( int $id ): bool => $id > $after ) );

		foreach ( array_slice( $ids, 0, self::BATCH ) as $product_id ) {
			$product = Media::fresh( $product_id );

			if ( null !== $product ) {
				ProductLink::seed( $product, $scope );
			}
		}

		if ( count( $ids ) > self::BATCH ) {
			self::schedule_seed( $ids[ self::BATCH - 1 ] );
		}
	}

	/**
	 * Sends what changed in one product, while no other process does.
	 *
	 * @param int $product_id Id of the product.
	 * @param int $attempt    Which attempt this is.
	 */
	public function run( int $product_id, int $attempt = 1 ): void {
		if ( ! Options::sends_edits() || null === $this->store->get() ) {
			return;
		}

		$lock = new DatabaseLock( 0, "edits_{$product_id}" );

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
			as_unschedule_all_actions( self::SEED );
		}
	}

	/**
	 * Sends the changed fields of a product one by one, so that a refusal of one does not hold the others, and keeps what was sent.
	 *
	 * @param int $product_id Id of the product.
	 * @param int $attempt    Which attempt this is.
	 */
	private function work( int $product_id, int $attempt ): void {
		$connection = $this->store->get();
		$product    = null === $connection ? null : Media::fresh( $product_id );
		$scope      = null === $connection ? '' : Catalog::scope( $connection );
		$link       = null === $product ? null : ProductLink::get( $product, $scope );

		if ( null === $product || null === $link || 'trash' === $product->get_status() ) {
			return;
		}

		$current = ProductLink::store_values( $product );
		$store   = $link['store'];
		$stackin = $link['stackin'];
		$retry   = 0;

		foreach ( ProductLink::changed( $product, $link ) as $field ) {
			try {
				$item = $this->send( $link['id'], $field, $current[ $field ] );
			} catch ( ConnectionError ) {
				break;
			} catch ( RateLimitedError $error ) {
				$retry = max( self::DELAY * 2 ** ( $attempt - 1 ), (int) $error->retryAfter );

				break;
			} catch ( ApiError $error ) {
				if ( 404 === $error->statusCode ) {
					ProductLink::forget( $product, $scope );

					return;
				}

				if ( $error->statusCode >= 500 ) {
					$retry = self::DELAY * 2 ** ( $attempt - 1 );

					break;
				}

				wc_get_logger()->warning( "Stackin refused the {$field} of product {$product_id}: {$error->statusCode}.", array( 'source' => 'stackin' ) );
				$store[ $field ] = $current[ $field ];

				continue;
			} catch ( ConnectionFailedError | RuntimeException ) {
				$retry = self::DELAY * 2 ** ( $attempt - 1 );

				break;
			}

			$store[ $field ] = $current[ $field ];

			if ( null !== $item ) {
				$stackin[ $field ] = ProductLink::item_values( $item )[ $field ];
			}
		}

		ProductLink::save( $product, $scope, $link['id'], $store, $stackin );

		if ( $retry > 0 && $attempt < self::ATTEMPTS ) {
			self::add( $retry, $product_id, $attempt + 1 );
		}
	}

	/**
	 * Writes one field of the item. A price the store no longer has is not sent: removing it in the store does not clear it at Stackin.
	 *
	 * @param string $item_id Id of the item.
	 * @param string $field   Name, sku or price.
	 * @param string $value   Value in the store.
	 * @return CatalogItem|null The item as it is now, null when nothing was sent.
	 * @throws ConnectionError When the store is not connected.
	 * @throws ApiError When Stackin refuses the change.
	 * @throws ConnectionFailedError When Stackin does not answer.
	 * @throws RuntimeException When another process holds the lock of the renewal.
	 */
	private function send( string $item_id, string $field, string $value ): ?CatalogItem {
		if ( '' === $value && 'sku' !== $field ) {
			return null;
		}

		$changes = array( self::COLUMNS[ $field ] => '' === $value ? null : $value );
		$saved   = $this->api->call( Items::class, static fn ( Items $client ): array => $client->update( $item_id, $changes ) );

		return CatalogItem::from_array( $saved );
	}

	/**
	 * Queues a product, unless it waits.
	 *
	 * @param int $product_id Id of the product.
	 */
	private static function enqueue( int $product_id ): void {
		$waiting = as_get_scheduled_actions(
			array(
				'hook'     => self::HOOK,
				'args'     => array( $product_id, 1 ),
				'group'    => KeepAlive::GROUP,
				'status'   => ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 1,
			),
			'ids'
		);

		if ( array() === $waiting ) {
			self::add( 0, $product_id, 1 );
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

	/**
	 * Queues a batch of the recording of values.
	 *
	 * @param int $after Id of the last product of the previous batch.
	 */
	private static function schedule_seed( int $after ): void {
		as_schedule_single_action( time(), self::SEED, array( $after ), KeepAlive::GROUP );
	}
}
