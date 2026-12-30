<?php
/**
 * Report of the orders to the Stackin panel.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests\Order;

use ActionScheduler;
use ActionScheduler_Store;
use Automattic\WooCommerce\Utilities\OrderUtil;
use DateTimeImmutable;
use Stackin\WooCommerce\Invoice\IssueSettings;
use Stackin\WooCommerce\Order\OrderReport;
use Stackin\WooCommerce\Tests\Support\ConnectionKit;
use Stackin\WooCommerce\Tests\Support\OrderFactory;
use WC_Order;
use WP_Locale_Switcher;
use WP_UnitTestCase;

/**
 * Covers OrderReport, OrderState and PanelClient::put_order().
 */
final class OrderReportTest extends WP_UnitTestCase {

	private const FIELDS = array( 'external_order_number', 'status', 'reason_code', 'reason_message', 'fix_url', 'invoice_ids', 'next_attempt_at', 'updated_at' );

	/**
	 * Connected store.
	 *
	 * @var ConnectionKit
	 */
	private ConnectionKit $kit;

	/**
	 * Report under test.
	 *
	 * @var OrderReport
	 */
	private OrderReport $report;

	/**
	 * Connects a store. The plugin itself already listens to the orders.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->kit = new ConnectionKit();
		$this->kit->connect();
		$this->report = new OrderReport( $this->kit->store, $this->kit->api, $this->kit->accounts );
	}

	/**
	 * A new order is queued once, whatever else changes before the report goes out.
	 */
	public function test_queues_an_order_once(): void {
		$order = $this->order();
		$this->assertSame( array( array( $order->get_id() ) ), $this->waiting() );

		$order->payment_complete( 'test-transaction' );
		$this->assertSame( array( array( $order->get_id() ) ), $this->waiting() );
		$this->assertSame( array(), $this->kit->stackin->requests() );
	}

	/**
	 * Each later change queues a report of its own.
	 *
	 * @dataProvider changes
	 *
	 * @param callable(WC_Order): mixed $change Changes a paid order.
	 */
	public function test_queues_each_change( callable $change ): void {
		$order = OrderFactory::paid_order( array( array( OrderFactory::product(), 1 ) ) );
		$this->finish_jobs();

		$change( $order );

		$this->assertSame( array( array( $order->get_id() ) ), $this->waiting() );
	}

	/**
	 * Changes of a paid order.
	 *
	 * @return array<string, array{0: callable(WC_Order): mixed}>
	 */
	public static function changes(): array {
		return array(
			'completed' => array( static fn ( WC_Order $order ) => $order->update_status( 'completed' ) ),
			'cancelled' => array( static fn ( WC_Order $order ) => $order->update_status( 'cancelled' ) ),
			'refunded'  => array(
				static fn ( WC_Order $order ) => wc_create_refund(
					array(
						'order_id' => $order->get_id(),
						'amount'   => $order->get_total(),
					)
				),
			),
		);
	}

	/**
	 * A store that is not connected queues and sends nothing.
	 */
	public function test_does_nothing_without_a_connection(): void {
		$this->kit->store->clear();
		$order = $this->order();

		$this->report->run( $order->get_id() );

		$this->assertSame( array(), $this->waiting() );
		$this->assertSame( array(), $this->kit->stackin->requests() );
	}

	/**
	 * The text of the reason goes out in the language of the site, not of the user who runs the job.
	 */
	public function test_reports_in_the_language_of_the_site(): void {
		$order = $this->order();
		$order->set_status( 'refunded' );
		$order->save();
		$this->kit->stackin->will_answer( 200, array() );
		$site = static fn (): string => 'pt_BR';
		add_filter( 'locale', $site );
		wp_set_current_user(
			self::factory()->user->create(
				array(
					'role'   => 'administrator',
					'locale' => 'en_US',
				)
			)
		);
		set_current_screen( 'dashboard' );
		unload_textdomain( 'stackin-nfe-for-woocommerce', true );
		$available                     = static fn ( array $languages ): array => array_merge( $languages, array( 'pt_BR' ) );
		add_filter( 'get_available_languages', $available );
		$original                      = $GLOBALS['wp_locale_switcher'];
		$GLOBALS['wp_locale_switcher'] = new WP_Locale_Switcher();
		$GLOBALS['wp_locale_switcher']->init();

		$this->report->run( $order->get_id() );

		remove_filter( 'locale', array( $GLOBALS['wp_locale_switcher'], 'filter_locale' ) );
		$GLOBALS['wp_locale_switcher'] = $original;
		remove_filter( 'get_available_languages', $available );
		remove_filter( 'locale', $site );
		unset( $GLOBALS['current_screen'] );
		unload_textdomain( 'stackin-nfe-for-woocommerce', true );
		$this->assertSame( 'O pedido foi reembolsado.', $this->bodies()[0]['reason_message'] );
	}

	/**
	 * The report has the whole state, in the route of the store.
	 *
	 * @dataProvider states
	 *
	 * @param string      $status   Status in WooCommerce.
	 * @param string      $expected Status in the panel.
	 * @param string|null $reason   Code of the reason.
	 */
	public function test_sends_the_whole_state( string $status, string $expected, ?string $reason ): void {
		$order = $this->order();
		$order->set_status( $status );
		$order->save();
		$this->kit->stackin->will_answer( 200, array() );

		$this->report->run( $order->get_id() );

		$request = $this->kit->stackin->requests()[0];
		$body    = $this->bodies()[0];
		$account = $this->kit->accounts->get()['id'];
		$this->assertSame( "PUT /api/v1/integrations/woocommerce/{$account}/orders/{$order->get_id()}", $request->getMethod() . ' ' . $request->getUri()->getPath() );
		$this->assertSame( self::FIELDS, array_keys( $body ) );
		$this->assertSame( $order->get_order_number(), $body['external_order_number'] );
		$this->assertSame( $expected, $body['status'] );
		$this->assertSame( $reason, $body['reason_code'] );
		$this->assertSame( null === $reason, null === $body['reason_message'] );
		$this->assertSame( array(), $body['invoice_ids'] );
		$this->assertNull( $body['fix_url'] );
		$this->assertNull( $body['next_attempt_at'] );
	}

	/**
	 * Statuses of WooCommerce and what the panel shows.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string|null}>
	 */
	public static function states(): array {
		return array(
			'created'   => array( 'pending', 'pending_payment', null ),
			'on hold'   => array( 'on-hold', 'pending_payment', null ),
			'failed'    => array( 'failed', 'pending_payment', 'payment_failed' ),
			'paid'      => array( 'processing', 'received', null ),
			'completed' => array( 'completed', 'received', null ),
			'cancelled' => array( 'cancelled', 'cancelled', null ),
			'refunded'  => array( 'refunded', 'cancelled', 'refunded' ),
		);
	}

	/**
	 * In a store that does not issue by itself a paid order waits for the merchant.
	 */
	public function test_reports_an_order_that_waits_for_the_merchant(): void {
		update_option( IssueSettings::TRIGGER_OPTION, IssueSettings::MANUAL );
		$order = OrderFactory::paid_order( array( array( OrderFactory::product(), 1 ) ) );
		$this->kit->stackin->will_answer( 200, array() );

		$this->report->run( $order->get_id() );

		$this->assertSame( array( 'awaiting_manual', 'waits_for_click' ), array( $this->bodies()[0]['status'], $this->bodies()[0]['reason_code'] ) );
		$this->assertSame( $order->get_edit_order_url(), $this->bodies()[0]['fix_url'] );
	}

	/**
	 * An order in the trash is cancelled in the panel, and comes back when it is restored.
	 */
	public function test_reports_an_order_in_the_trash(): void {
		$id = $this->order()->get_id();
		$this->finish_jobs();
		$this->kit->stackin->will_answer( 200, array() )->will_answer( 200, array() );

		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			( new WC_Order( $id ) )->delete();
		} else {
			wp_trash_post( $id );
		}

		$this->assertSame( array( array( $id ) ), $this->waiting() );
		$this->report->run( $id );
		$this->finish_jobs();

		( new WC_Order( $id ) )->untrash();

		$this->assertSame( array( array( $id ) ), $this->waiting() );
		$this->report->run( $id );
		$this->assertSame( array( 'cancelled', 'pending_payment' ), array_column( $this->bodies(), 'status' ) );
		$this->assertSame( array( 'trashed', null ), array_column( $this->bodies(), 'reason_code' ) );
	}

	/**
	 * Other posts in the trash queue nothing.
	 */
	public function test_ignores_other_posts(): void {
		wp_trash_post( self::factory()->post->create() );

		$this->assertSame( array(), $this->waiting() );
	}

	/**
	 * A status of another plugin counts by its payment.
	 */
	public function test_reads_the_payment_of_an_unknown_status(): void {
		add_filter( 'wc_order_statuses', static fn ( array $statuses ): array => $statuses + array( 'wc-packing' => 'Packing' ) );
		$paid   = OrderFactory::paid_order( array( array( OrderFactory::product(), 1 ) ) );
		$unpaid = $this->order();
		$this->kit->stackin->will_answer( 200, array() )->will_answer( 200, array() );

		foreach ( array( $paid, $unpaid ) as $order ) {
			$order->set_status( 'packing' );
			$order->save();
			$this->report->run( $order->get_id() );
		}

		$this->assertSame( array( 'received', 'pending_payment' ), array_column( $this->bodies(), 'status' ) );
	}

	/**
	 * Repeating a report replaces the same order, with a time that never goes back.
	 */
	public function test_repeats_a_report_safely(): void {
		$order = $this->order();
		$this->kit->stackin->will_answer( 200, array() )->will_answer( 200, array() );

		$this->report->run( $order->get_id() );
		$this->report->run( $order->get_id() );

		$paths  = array_map( static fn ( $request ): string => $request->getUri()->getPath(), $this->kit->stackin->requests() );
		$bodies = $this->bodies();
		$this->assertSame( $paths[0], $paths[1] );
		$this->assertGreaterThan( new DateTimeImmutable( $bodies[0]['updated_at'] ), new DateTimeImmutable( $bodies[1]['updated_at'] ) );
		unset( $bodies[0]['updated_at'], $bodies[1]['updated_at'] );
		$this->assertSame( $bodies[0], $bodies[1] );
	}

	/**
	 * Drafts of the block checkout and orders that are gone are not reported.
	 */
	public function test_skips_what_is_not_an_order(): void {
		$draft = $this->order();
		$draft->set_status( 'checkout-draft' );
		$draft->save();

		$this->report->run( $draft->get_id() );
		$this->report->run( 999999 );

		$this->assertSame( array(), $this->kit->stackin->requests() );
	}

	/**
	 * No field carries data of the buyer.
	 */
	public function test_sends_nothing_about_the_buyer(): void {
		$order = $this->order();
		$order->update_meta_data( '_billing_cpf', '529.982.247-25' );
		$order->set_customer_note( 'Entregar para Maria' );
		$order->save();

		foreach ( array( 'pending', 'processing', 'failed', 'cancelled', 'refunded' ) as $status ) {
			$order->set_status( $status );
			$order->save();
			$this->kit->stackin->will_answer( 200, array() );
			$this->report->run( $order->get_id() );
		}

		$this->assertCount( 5, $this->kit->stackin->requests() );

		foreach ( $this->kit->stackin->requests() as $request ) {
			foreach ( array_filter( array( ...array_values( OrderFactory::ADDRESS ), '529.982.247-25', 'Entregar' ), static fn ( string $value ): bool => strlen( $value ) > 2 ) as $value ) {
				$this->assertStringNotContainsStringIgnoringCase( $value, (string) $request->getBody() );
			}
		}
	}

	/**
	 * A failure that can pass is tried again later, and the retry sends the state of that moment.
	 *
	 * @dataProvider brief_failures
	 *
	 * @param int $status Status of the answer.
	 */
	public function test_tries_again_later( int $status ): void {
		$order = $this->order();
		$this->finish_jobs();
		$this->kit->stackin->will_answer( $status, array() )->will_answer( 200, array() );

		$this->report->run( $order->get_id() );
		$this->assertSame( array( array( $order->get_id(), 2 ) ), $this->waiting() );

		$order->update_status( 'cancelled' );
		$this->report->run( $order->get_id(), 2 );
		$this->assertSame( array( 'pending_payment', 'cancelled' ), array_column( $this->bodies(), 'status' ) );
	}

	/**
	 * Answers that can change.
	 *
	 * @return array<string, array{0: int}>
	 */
	public static function brief_failures(): array {
		return array(
			'server down'      => array( 503 ),
			'too many calls'   => array( 429 ),
			'store not listed' => array( 404 ),
		);
	}

	/**
	 * A connection that fails is tried again.
	 */
	public function test_tries_again_without_an_answer(): void {
		$order = $this->order();
		$this->finish_jobs();
		$this->kit->stackin->will_not_answer();

		$this->report->run( $order->get_id() );

		$this->assertSame( array( array( $order->get_id(), 2 ) ), $this->waiting() );
	}

	/**
	 * A connection that Stackin ended is not tried again.
	 */
	public function test_stops_when_the_connection_is_lost(): void {
		$this->kit->connect( -10 );
		$order = $this->order();
		$this->finish_jobs();
		$this->kit->stackin->will_answer( 400, array( 'error' => 'invalid_grant' ) );

		$this->report->run( $order->get_id() );

		$this->assertNull( $this->kit->store->get() );
		$this->assertSame( array(), $this->waiting() );
	}

	/**
	 * An order is saved even when its report cannot be queued, and the log tells it.
	 */
	public function test_does_not_break_an_order_that_is_not_queued(): void {
		$logged = array();
		add_filter( 'pre_as_schedule_single_action', static fn (): int => 0 );
		add_filter(
			'woocommerce_logger_log_message',
			static function ( $message ) use ( &$logged ) {
				$logged[] = $message;

				return $message;
			}
		);

		$order = $this->order();

		$this->assertGreaterThan( 0, $order->get_id() );
		$this->assertContains( "The report of order {$order->get_id()} to the Stackin panel was not queued.", $logged );
	}

	/**
	 * A refusal and the last attempt end the report.
	 */
	public function test_gives_up(): void {
		$order = $this->order();
		$this->finish_jobs();
		$this->kit->stackin->will_answer( 422, array() )->will_answer( 503, array() );

		$this->report->run( $order->get_id() );
		$this->report->run( $order->get_id(), 10 );

		$this->assertCount( 2, $this->kit->stackin->requests() );
		$this->assertSame( array(), $this->waiting() );
	}

	/**
	 * Deactivating the plugin removes first reports and retries.
	 */
	public function test_removes_the_pending_reports(): void {
		$order = $this->order();
		as_schedule_single_action( time() + 60, OrderReport::HOOK, array( $order->get_id(), 2 ), 'stackin' );
		$this->assertCount( 2, $this->waiting() );

		OrderReport::unschedule();

		$this->assertSame( array(), $this->waiting() );
	}

	/**
	 * Saves an unpaid order.
	 */
	private function order(): WC_Order {
		return OrderFactory::order( array( array( OrderFactory::product(), 1 ) ) );
	}

	/**
	 * Bodies sent to the API, oldest first.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function bodies(): array {
		return array_map( static fn ( $request ): array => json_decode( (string) $request->getBody(), true ), $this->kit->stackin->requests() );
	}

	/**
	 * Arguments of the reports that wait.
	 *
	 * @return list<array<array-key, mixed>>
	 */
	private function waiting(): array {
		$jobs = as_get_scheduled_actions(
			array(
				'hook'     => OrderReport::HOOK,
				'status'   => ActionScheduler_Store::STATUS_PENDING,
				'per_page' => -1,
			)
		);

		return array_values( array_map( static fn ( $job ): array => $job->get_args(), $jobs ) );
	}

	/**
	 * Marks every waiting report as done.
	 */
	private function finish_jobs(): void {
		$jobs = as_get_scheduled_actions(
			array(
				'hook'     => OrderReport::HOOK,
				'status'   => ActionScheduler_Store::STATUS_PENDING,
				'per_page' => -1,
			),
			'ids'
		);

		foreach ( $jobs as $id ) {
			ActionScheduler::store()->mark_complete( $id );
		}
	}
}
