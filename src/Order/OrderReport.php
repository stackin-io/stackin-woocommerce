<?php
/**
 * Report of the orders to the Stackin panel.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Order;

use ActionScheduler_Store;
use DateTimeImmutable;
use RuntimeException;
use Stackin\WooCommerce\Connection\Api;
use Stackin\WooCommerce\Connection\ConnectionError;
use Stackin\WooCommerce\Connection\ConnectionStore;
use Stackin\WooCommerce\Connection\KeepAlive;
use Stackin\WooCommerce\Invoice\InvoiceState;
use Stackin\WooCommerce\Invoice\IssueSettings;
use Stackin\WooCommerce\Panel\AccountStore;
use Stackin\WooCommerce\Panel\PanelClient;
use Stackin\WooCommerce\Vendor\Stackin\Errors\ApiError;
use Stackin\WooCommerce\Vendor\Stackin\Errors\ConnectionFailedError;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Sends the state of an order in the background after each change, and again later when Stackin does not take it.
 */
final class OrderReport {

	public const HOOK = 'stackin_report_order';

	private const ATTEMPTS = 10;
	private const DELAY    = 5 * MINUTE_IN_SECONDS;

	/**
	 * Takes its collaborators.
	 *
	 * @param ConnectionStore $store    Storage of the connection.
	 * @param Api             $api      Calls to the API.
	 * @param AccountStore    $accounts Identity of the store.
	 */
	public function __construct(
		private readonly ConnectionStore $store,
		private readonly Api $api,
		private readonly AccountStore $accounts
	) {}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		foreach ( array( 'woocommerce_new_order', 'woocommerce_order_status_changed', 'woocommerce_trash_order', 'woocommerce_untrash_order' ) as $change ) {
			add_action( $change, array( $this, 'enqueue' ) );
		}

		foreach ( array( 'trashed_post', 'untrashed_post' ) as $change ) {
			add_action( $change, array( $this, 'enqueue_post' ) );
		}

		add_action( self::HOOK, array( $this, 'run' ), 10, 2 );
	}

	/**
	 * Queues the report of an order, once while it waits. A failure here never reaches the checkout.
	 *
	 * @param int $order_id Id of the order.
	 */
	public function enqueue( int $order_id ): void {
		if ( null === $this->store->get() ) {
			return;
		}

		$waiting = as_get_scheduled_actions(
			array(
				'hook'     => self::HOOK,
				'args'     => array( $order_id ),
				'group'    => KeepAlive::GROUP,
				'status'   => ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 1,
			),
			'ids'
		);

		if ( array() === $waiting ) {
			$this->schedule( time(), $order_id );
		}
	}

	/**
	 * Queues the report of an order kept as a post, whose list in the admin moves it to the trash without the hooks of WooCommerce.
	 *
	 * @param int $post_id Id of the post.
	 */
	public function enqueue_post( int $post_id ): void {
		if ( 'shop_order' === get_post_type( $post_id ) ) {
			$this->enqueue( $post_id );
		}
	}

	/**
	 * Removes the pending reports, when the plugin is deactivated.
	 */
	public static function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK );
		}
	}

	/**
	 * Sends the state the order has now.
	 *
	 * @param int $order_id Id of the order.
	 * @param int $attempt  Which attempt this is.
	 */
	public function run( int $order_id, int $attempt = 1 ): void {
		$connection = $this->store->get();

		if ( null === $connection ) {
			return;
		}

		if ( wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}

		$read_at = new DateTimeImmutable();
		$order   = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order || ! OrderState::is_reported( $order ) ) {
			return;
		}

		$account = $this->accounts->get()['id'];
		$invoice = InvoiceState::of( $order );
		$invoice = null !== $invoice && $invoice->belongs_to( $connection ) ? $invoice : null;

		$switched = switch_to_locale( get_locale() );

		try {
			$state = OrderState::of( $order, $read_at, $invoice, ! IssueSettings::is_automatic() );
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}

		try {
			$this->api->call( PanelClient::class, static fn ( PanelClient $client ) => $client->put_order( $account, (string) $order_id, $state ) );
		} catch ( ApiError $error ) {
			$this->fail( $order_id, $attempt, "status {$error->statusCode}", $error->statusCode >= 500 || in_array( $error->statusCode, array( 404, 408, 429 ), true ) );
		} catch ( ConnectionError $error ) {
			$this->fail( $order_id, $attempt, $error->reason, false );
		} catch ( ConnectionFailedError | RuntimeException ) {
			$this->fail( $order_id, $attempt, 'no answer', true );
		}
	}

	/**
	 * Logs a failed report and schedules the next attempt, each one after twice the wait of the last.
	 *
	 * @param int    $order_id Id of the order.
	 * @param int    $attempt  Which attempt failed.
	 * @param string $failure  What happened, without the text of the answer.
	 * @param bool   $is_brief Whether another attempt can work.
	 */
	private function fail( int $order_id, int $attempt, string $failure, bool $is_brief ): void {
		$this->warn( "The Stackin panel did not take order {$order_id}, attempt {$attempt}: {$failure}" );

		if ( $is_brief && $attempt < self::ATTEMPTS ) {
			$this->schedule( time() + self::DELAY * 2 ** ( $attempt - 1 ), $order_id, $attempt + 1 );
		}
	}

	/**
	 * Stores a job, and logs when Action Scheduler does not.
	 *
	 * @param int $time         When it runs.
	 * @param int $order_id     Id of the order.
	 * @param int ...$attempt   Which attempt it is, left out of the first one.
	 */
	private function schedule( int $time, int $order_id, int ...$attempt ): void {
		try {
			$job = as_schedule_single_action( $time, self::HOOK, array( $order_id, ...array_values( $attempt ) ), KeepAlive::GROUP );
		} catch ( RuntimeException ) {
			$job = 0;
		}

		if ( 0 === $job ) {
			$this->warn( "The report of order {$order_id} to the Stackin panel was not queued." );
		}
	}

	/**
	 * Logs a warning.
	 *
	 * @param string $message Text without data of the buyer.
	 */
	private function warn( string $message ): void {
		wc_get_logger()->warning( $message, array( 'source' => 'stackin' ) );
	}
}
