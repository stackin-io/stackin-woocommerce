<?php
/**
 * Background work of the NF-e.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Invoice;

use ActionScheduler_Store;
use Closure;
use RuntimeException;
use Stackin\WooCommerce\Connection\Connection;
use Stackin\WooCommerce\Connection\ConnectionStore;
use Stackin\WooCommerce\Connection\DatabaseLock;
use Stackin\WooCommerce\Connection\KeepAlive;
use Stackin\WooCommerce\Order\OrderReport;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Issues the NF-e of an order soon after its payment, and goes on with the ones in progress. One process at a time works on an order.
 */
final class InvoiceJob {

	public const HOOK  = 'stackin_issue_invoice';
	public const CHECK = 'stackin_check_invoice';

	private const BUSY_DELAY = MINUTE_IN_SECONDS;
	private const CHECKS     = 5;
	private const BATCH      = 50;

	/**
	 * Takes its collaborators.
	 *
	 * @param ConnectionStore $store  Storage of the connection.
	 * @param Issuer          $issuer Issues the NF-e.
	 * @param OrderReport     $report Report of the orders to the panel.
	 */
	public function __construct(
		private readonly ConnectionStore $store,
		private readonly Issuer $issuer,
		private readonly OrderReport $report
	) {}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'woocommerce_payment_complete', array( $this, 'order_paid' ) );
		add_action( 'woocommerce_order_status_changed', array( $this, 'status_changed' ), 10, 3 );
		add_action( self::HOOK, array( $this, 'run' ), 10, 2 );
		add_action( self::CHECK, array( $this, 'check' ), 10, 2 );
		add_action( KeepAlive::HOOK, array( $this, 'recover' ), 20 );
	}

	/**
	 * Queues the NF-e of an order that became paid. Going from one paid status to another issues nothing.
	 *
	 * @param int    $order_id Id of the order.
	 * @param string $from     Last status.
	 * @param string $to       New status.
	 */
	public function status_changed( int $order_id, string $from, string $to ): void {
		$paid = wc_get_is_paid_statuses();

		if ( in_array( $to, $paid, true ) && ! in_array( $from, $paid, true ) ) {
			$this->order_paid( $order_id );
		}
	}

	/**
	 * Queues the NF-e of a paid order, once while it waits. The state it leaves in the order finds a job that gets lost.
	 *
	 * @param int $order_id Id of the order.
	 */
	public function order_paid( int $order_id ): void {
		$connection = $this->store->get();

		if ( null === $connection || ! IssueSettings::is_automatic() || self::is_waiting( self::HOOK, array( $order_id ) ) ) {
			return;
		}

		$order = wc_get_order( $order_id );

		if ( $order instanceof WC_Order && null === InvoiceState::of( $order ) ) {
			$this->issuer->first_state( $order, $connection )->save( $order );
		}

		self::add( time(), self::HOOK, array( $order_id ) );
	}

	/**
	 * Issues the NF-e of an order, or goes on with it.
	 *
	 * @param int  $order_id  Id of the order.
	 * @param bool $is_manual Whether the merchant asked for it.
	 */
	public function run( int $order_id, bool $is_manual = false ): void {
		$this->work( $order_id, $is_manual );
	}

	/**
	 * Does the work of an order now.
	 *
	 * @param int  $order_id  Id of the order.
	 * @param bool $is_manual Whether the merchant asked for it.
	 * @return bool Whether Stackin takes more requests now.
	 */
	public function work( int $order_id, bool $is_manual = false ): bool {
		$arguments = $is_manual ? array( $order_id, true ) : array( $order_id );
		$is_open   = true;

		$this->work_on(
			$order_id,
			self::HOOK,
			$arguments,
			function ( WC_Order $order, Connection $connection ) use ( $is_manual, &$is_open ): void {
				$is_open = $this->issuer->issue( $order, $connection, $is_manual );
			}
		);

		return $is_open;
	}

	/**
	 * Queues the NF-e that the merchant asked for.
	 *
	 * @param WC_Order $order Order.
	 * @return bool Whether it is queued.
	 */
	public function ask( WC_Order $order ): bool {
		$arguments = array( $order->get_id(), true );

		if ( ! $this->accepts( $order ) ) {
			return false;
		}

		return self::is_waiting( self::HOOK, $arguments ) || self::add( time(), self::HOOK, $arguments );
	}

	/**
	 * Whether the merchant can ask for the NF-e of an order.
	 *
	 * @param WC_Order $order Order.
	 */
	public function accepts( WC_Order $order ): bool {
		$connection = $this->store->get();

		return null !== $connection && $this->issuer->accepts( $order, $connection );
	}

	/**
	 * Whether the store is connected.
	 */
	public function is_connected(): bool {
		return null !== $this->store->get();
	}

	/**
	 * Reads what became of an NF-e, after a notice of Stackin.
	 *
	 * @param int $order_id Id of the order.
	 * @param int $attempt  Which attempt this is.
	 */
	public function check( int $order_id, int $attempt = 1 ): void {
		$this->work_on(
			$order_id,
			self::CHECK,
			array( $order_id, $attempt ),
			function ( WC_Order $order, Connection $connection ) use ( $order_id, $attempt ): void {
				if ( ! $this->issuer->check( $order, $connection ) && $attempt < self::CHECKS ) {
					self::add( time() + 5 * MINUTE_IN_SECONDS * 2 ** ( $attempt - 1 ), self::CHECK, array( $order_id, $attempt + 1 ) );
				}
			}
		);
	}

	/**
	 * Queues again the NF-e that lost their jobs, when the plugin was deactivated or the store disconnected.
	 */
	public function recover(): void {
		if ( null === $this->store->get() ) {
			return;
		}

		$statuses = array(
			InvoiceState::ISSUING  => array_keys( wc_get_order_statuses() ),
			InvoiceState::RECEIVED => wc_get_is_paid_statuses(),
		);

		foreach ( $statuses as $status => $order_statuses ) {
			$orders = wc_get_orders(
				array(
					'limit'      => self::BATCH,
					'return'     => 'ids',
					'orderby'    => 'date',
					'order'      => 'DESC',
					'status'     => $order_statuses,
					'meta_key'   => InvoiceState::STATUS_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value' => $status, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				)
			);

			foreach ( is_array( $orders ) ? $orders : array() as $order_id ) {
				if ( is_int( $order_id ) && ! self::is_waiting( self::HOOK, array( $order_id ) ) ) {
					self::add( time(), self::HOOK, array( $order_id ) );
				}
			}
		}
	}

	/**
	 * Queues the reading of an NF-e.
	 *
	 * @param int $order_id Id of the order.
	 * @return bool Whether it was not queued yet.
	 * @throws RuntimeException When Action Scheduler does not store the job.
	 */
	public static function enqueue_check( int $order_id ): bool {
		return self::enqueue( self::CHECK, array( $order_id ) );
	}

	/**
	 * Queues the NF-e that the merchant asked for in the panel. The job reports the order also when it changes nothing, which ends the wait in the panel.
	 *
	 * @param int $order_id Id of the order.
	 * @return bool Whether it was not queued yet.
	 * @throws RuntimeException When Action Scheduler does not store the job.
	 */
	public static function enqueue_ask( int $order_id ): bool {
		return self::enqueue( self::HOOK, array( $order_id, true ) );
	}

	/**
	 * Replaces the next step of an order.
	 *
	 * @param int $order_id Id of the order.
	 * @param int $time     When it runs, zero for never.
	 */
	public static function schedule( int $order_id, int $time ): void {
		as_unschedule_all_actions( self::HOOK, array( $order_id ), KeepAlive::GROUP );

		if ( $time > 0 ) {
			self::add( $time, self::HOOK, array( $order_id ) );
		}
	}

	/**
	 * Removes the pending jobs, when the plugin is deactivated.
	 */
	public static function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK );
			as_unschedule_all_actions( self::CHECK );
		}
	}

	/**
	 * Works on an order while no other process does, and reports it to the panel.
	 *
	 * @param int                                 $order_id  Id of the order.
	 * @param string                              $hook      Hook of the job.
	 * @param list<int|bool>                      $arguments Arguments of the job.
	 * @param Closure(WC_Order, Connection): void $work      What to do.
	 */
	private function work_on( int $order_id, string $hook, array $arguments, Closure $work ): void {
		$connection = $this->store->get();

		if ( null === $connection ) {
			return;
		}

		$lock = new DatabaseLock( 0, "order_{$order_id}" );

		try {
			$lock->acquire();
		} catch ( RuntimeException ) {
			self::add( time() + self::BUSY_DELAY, $hook, $arguments );

			return;
		}

		try {
			if ( wp_cache_supports( 'flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}

			$order = wc_get_order( $order_id );

			if ( $order instanceof WC_Order ) {
				$work( $order, $connection );
			}
		} finally {
			$lock->release();
		}

		$this->report->enqueue( $order_id );
	}

	/**
	 * Queues a job to run at once, unless it waits.
	 *
	 * @param string         $hook      Hook of the job.
	 * @param list<int|bool> $arguments Arguments of the job.
	 * @return bool Whether it was not queued yet.
	 * @throws RuntimeException When Action Scheduler does not store the job.
	 */
	private static function enqueue( string $hook, array $arguments ): bool {
		if ( self::is_waiting( $hook, $arguments ) ) {
			return false;
		}

		if ( 0 === as_enqueue_async_action( $hook, $arguments, KeepAlive::GROUP ) ) {
			throw new RuntimeException( 'The work on the NF-e was not queued.' );
		}

		return true;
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

	/**
	 * Stores a job, and logs when Action Scheduler does not.
	 *
	 * @param int            $time      When it runs.
	 * @param string         $hook      Hook of the job.
	 * @param list<int|bool> $arguments Arguments of the job.
	 * @return bool Whether it is stored.
	 */
	private static function add( int $time, string $hook, array $arguments ): bool {
		try {
			$job = as_schedule_single_action( $time, $hook, $arguments, KeepAlive::GROUP );
		} catch ( RuntimeException ) {
			$job = 0;
		}

		if ( 0 === $job ) {
			wc_get_logger()->warning( "The NF-e of order {$arguments[0]} was not queued.", array( 'source' => 'stackin' ) );
		}

		return 0 !== $job;
	}
}
