<?php
/**
 * Second look at the orders that wait for the merchant.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Invoice;

use ActionScheduler_Store;
use RuntimeException;
use Stackin\WooCommerce\Connection\ConnectionStore;
use Stackin\WooCommerce\Connection\KeepAlive;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Tries again the orders whose data or products the merchant may have corrected, a few in each run.
 */
final class SecondLook {

	public const HOOK = 'stackin_second_look';

	private const BATCH = 10;
	private const PAUSE = 10 * MINUTE_IN_SECONDS;

	/**
	 * Takes its collaborators.
	 *
	 * @param ConnectionStore $store Storage of the connection.
	 * @param InvoiceJob      $jobs  Work of each order.
	 */
	public function __construct(
		private readonly ConnectionStore $store,
		private readonly InvoiceJob $jobs
	) {}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( self::HOOK, array( $this, 'run' ) );
		add_action( KeepAlive::HOOK, array( $this, 'recover' ), 20 );
	}

	/**
	 * Looks at the orders whose time has come. The run ends when Stackin asks for a pause.
	 */
	public function run(): void {
		if ( null === $this->store->get() ) {
			return;
		}

		$due   = self::orders( time(), self::BATCH );
		$pause = count( $due ) < self::BATCH ? self::PAUSE : MINUTE_IN_SECONDS;

		foreach ( $due as $order_id ) {
			$is_open = $this->jobs->work( $order_id );
			$order   = wc_get_order( $order_id );

			if ( $order instanceof WC_Order ) {
				InvoiceState::drop_look( $order );
			}

			if ( ! $is_open ) {
				$pause = self::PAUSE;

				break;
			}
		}

		if ( array() !== self::orders( PHP_INT_MAX, 1 ) ) {
			self::schedule( time() + $pause );
		}
	}

	/**
	 * Queues the look again when its job was lost, as when the plugin was deactivated.
	 */
	public function recover(): void {
		if ( null !== $this->store->get() && array() !== self::orders( PHP_INT_MAX, 1 ) ) {
			self::schedule( time() );
		}
	}

	/**
	 * Queues the next run, unless an earlier one waits. A failure here never reaches who called it: the daily run queues it again.
	 *
	 * @param int $time When it runs.
	 */
	public static function schedule( int $time ): void {
		$waiting = as_get_scheduled_actions(
			array(
				'hook'     => self::HOOK,
				'group'    => KeepAlive::GROUP,
				'status'   => ActionScheduler_Store::STATUS_PENDING,
				'orderby'  => 'date',
				'order'    => 'ASC',
				'per_page' => 1,
			)
		);

		foreach ( $waiting as $job ) {
			$date = $job->get_schedule()->get_date();

			if ( null === $date || $date->getTimestamp() <= $time ) {
				return;
			}
		}

		as_unschedule_all_actions( self::HOOK, array(), KeepAlive::GROUP );

		try {
			as_schedule_single_action( $time, self::HOOK, array(), KeepAlive::GROUP );
		} catch ( RuntimeException ) {
			wc_get_logger()->warning( 'The second look at the orders was not queued.', array( 'source' => 'stackin' ) );
		}
	}

	/**
	 * Removes the pending run, when the plugin is deactivated.
	 */
	public static function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK );
		}
	}

	/**
	 * Orders to look at until a moment, the oldest first.
	 *
	 * @param int $until Moment.
	 * @param int $limit Most orders to read.
	 * @return list<int>
	 */
	private static function orders( int $until, int $limit ): array {
		$orders = wc_get_orders(
			array(
				'limit'        => $limit,
				'return'       => 'ids',
				'orderby'      => 'date',
				'order'        => 'ASC',
				'status'       => array_keys( wc_get_order_statuses() ),
				'meta_key'     => InvoiceState::LOOK_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'   => $until, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'meta_compare' => '<=',
				'meta_type'    => 'NUMERIC',
			)
		);

		return array_values( array_filter( is_array( $orders ) ? $orders : array(), 'is_int' ) );
	}
}
