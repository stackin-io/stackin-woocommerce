<?php
/**
 * Second look at the orders that wait for the merchant.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests\Invoice;

use ActionScheduler_Store;
use Stackin\WooCommerce\Invoice\InvoiceState;
use Stackin\WooCommerce\Invoice\IssueSettings;
use Stackin\WooCommerce\Invoice\SecondLook;
use Stackin\WooCommerce\Tests\Support\ConnectionKit;
use Stackin\WooCommerce\Tests\Support\OrderFactory;
use WC_Order;
use WC_Product;
use WP_UnitTestCase;

/**
 * Covers SecondLook and the waits of Issuer.
 */
final class SecondLookTest extends WP_UnitTestCase {

	/**
	 * Connected store.
	 *
	 * @var ConnectionKit
	 */
	private ConnectionKit $kit;

	/**
	 * Look under test.
	 *
	 * @var SecondLook
	 */
	private SecondLook $look;

	/**
	 * Product of the orders, which have no CPF.
	 *
	 * @var WC_Product
	 */
	private WC_Product $product;

	/**
	 * Connects a store in Brazil.
	 */
	public function set_up(): void {
		parent::set_up();
		update_option( 'woocommerce_currency', 'BRL' );
		update_option( 'woocommerce_weight_unit', 'kg' );

		$this->kit = new ConnectionKit();
		$this->kit->connect();
		$this->look    = new SecondLook( $this->kit->store, $this->kit->invoices );
		$this->product = OrderFactory::product();
		$this->product->update_meta_data(
			'_stackin_item',
			array(
				'scope' => ConnectionKit::COMPANY_ID . ':homologation',
				'id'    => 'item-1',
			)
		);
		$this->product->save();
	}

	/**
	 * Eight looks, each one after twice the wait of the last, and then only a click.
	 */
	public function test_waits_longer_each_time(): void {
		$order = $this->held();
		$waits = array( $this->state( $order )->next_attempt_at - time() );

		for ( $look = 1; $look <= 8; $look++ ) {
			$this->due( $order );
			$this->prepare();
			$this->look->run();
			$waits[] = max( 0, $this->state( $order )->next_attempt_at - time() );
		}

		foreach ( array( 10, 20, 40, 80, 160, 320, 640, 1280, 0 ) as $index => $minutes ) {
			$this->assertEqualsWithDelta( $minutes * 60, $waits[ $index ], 10 );
		}

		$this->assertSame( InvoiceState::PENDING_TAX_ID, $this->state( $order )->status );
		$this->assertStringContainsString( 'Once it is solved', $this->notes( $order )[0] );
		$this->assertCount( 2, (array) preg_grep( '/NF-e: on hold/', $this->notes( $order ) ) );

		$requests = count( $this->kit->stackin->requests() );
		$this->look->run();
		$this->assertCount( $requests, $this->kit->stackin->requests() );

		$this->prepare();
		$this->kit->invoices->run( $order->get_id(), true );
		$this->assertEqualsWithDelta( time() + 600, $this->state( $order )->next_attempt_at, 10 );
	}

	/**
	 * An order whose time did not come is left alone, and the look is queued again for it.
	 */
	public function test_leaves_the_others_waiting(): void {
		$this->held();
		as_unschedule_all_actions( SecondLook::HOOK );
		$requests = count( $this->kit->stackin->requests() );

		$this->look->run();

		$this->assertCount( $requests, $this->kit->stackin->requests() );
		$this->assertTrue( as_has_scheduled_action( SecondLook::HOOK ) );
	}

	/**
	 * A run takes ten orders, the oldest first.
	 */
	public function test_takes_ten_orders(): void {
		$orders = array_map( fn (): WC_Order => $this->waiting_order(), range( 1, 11 ) );

		for ( $order = 1; $order <= 10; $order++ ) {
			$this->prepare();
		}

		$this->look->run();

		$this->assertSame( 0, $this->kit->stackin->pending() );
		$looked = array_filter( $orders, fn ( WC_Order $order ): bool => $this->state( $order )->next_attempt_at > time() );
		$this->assertCount( 10, $looked );
	}

	/**
	 * When Stackin asks for a pause the run ends.
	 */
	public function test_ends_at_a_limit(): void {
		$first  = $this->waiting_order();
		$second = $this->waiting_order();
		$this->kit->stackin->will_answer_with( 'rate_limited' );

		$this->look->run();

		$this->assertSame( 0, $this->kit->stackin->pending() );
		$this->assertCount( 1, $this->kit->stackin->requests() );
		$this->assertSame( array( InvoiceState::PENDING_TAX_ID, InvoiceState::PENDING_TAX_ID ), array( $this->state( $first )->status, $this->state( $second )->status ) );
		$this->assertTrue( as_has_scheduled_action( SecondLook::HOOK ) );
	}

	/**
	 * An order that was cancelled or refunded while it waited is not looked at again.
	 *
	 * @dataProvider closings
	 *
	 * @param string $status Status in WooCommerce.
	 */
	public function test_forgets_an_order_that_needs_a_click( string $status ): void {
		$order = $this->waiting_order();
		$order = new WC_Order( $order->get_id() );
		$order->update_status( $status );

		$this->look->run();

		$this->assertSame( array(), $this->kit->stackin->requests() );
		$this->assertSame( 0, $this->state( $order )->next_attempt_at );
		$this->assertSame( InvoiceState::PENDING_TAX_ID, $this->state( $order )->status );
	}

	/**
	 * Statuses without a payment.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function closings(): array {
		return array(
			'cancelled' => array( 'cancelled' ),
			'refunded'  => array( 'refunded' ),
			'on hold'   => array( 'on-hold' ),
		);
	}

	/**
	 * A company that was not ready is looked at again.
	 */
	public function test_looks_again_at_the_company(): void {
		$order = OrderFactory::paid_order( array( array( $this->product, 1 ) ) );
		$this->kit->stackin->will_answer( 200, array( 'data' => array() ) )->will_answer( 200, ConnectionKit::readiness( array( 'by_document_type' => array( 'nfe' => array( 'ready' => false ) ) ) ) );
		$this->kit->invoices->run( $order->get_id() );
		$this->assertSame( 'company_not_ready', $this->state( $order )->reason );

		$this->due( $order );
		$this->prepare();
		$this->look->run();

		$this->assertSame( 'tax_id_missing', $this->state( $order )->reason );
	}

	/**
	 * A run comes at the earliest time that any order needs.
	 */
	public function test_keeps_the_earliest_run(): void {
		SecondLook::unschedule();
		SecondLook::schedule( time() + 7200 );
		SecondLook::schedule( time() + 600 );
		SecondLook::schedule( time() + 3600 );

		$this->assertEqualsWithDelta( time() + 600, as_next_scheduled_action( SecondLook::HOOK ), 5 );
		SecondLook::unschedule();
		$this->assertFalse( as_has_scheduled_action( SecondLook::HOOK ) );
	}

	/**
	 * An order of another company or environment leaves the look, so it takes no place from the others.
	 */
	public function test_drops_an_order_of_another_connection(): void {
		$order = $this->waiting_order();
		$this->state( $order )->with( array( 'environment' => 'production' ) )->save( $order );
		as_unschedule_all_actions( SecondLook::HOOK );

		$this->look->run();

		$order->read_meta_data( true );
		$this->assertSame( '', $order->get_meta( InvoiceState::LOOK_META ) );
		$this->assertFalse( as_has_scheduled_action( SecondLook::HOOK ) );
	}

	/**
	 * After the store starts to issue only by hand, a held order waits for a click too.
	 */
	public function test_stops_when_the_store_issues_by_hand(): void {
		$order = $this->waiting_order();
		update_option( IssueSettings::TRIGGER_OPTION, IssueSettings::MANUAL );

		$this->look->run();

		$this->assertSame( array(), $this->kit->stackin->requests() );
		$this->assertSame( 0, $this->state( $order )->next_attempt_at );

		$this->prepare();
		$this->kit->invoices->run( $order->get_id(), true );
		$this->due( $order );
		$this->prepare();
		$this->look->run();
		$this->assertSame( 0, $this->kit->stackin->pending(), 'What the merchant asked for is looked at again.' );
	}

	/**
	 * A look that lost its job is queued by the daily run.
	 */
	public function test_recovers_a_lost_look(): void {
		$this->held();
		SecondLook::unschedule();

		$this->look->recover();
		$this->look->recover();

		$jobs = as_get_scheduled_actions(
			array(
				'hook'   => SecondLook::HOOK,
				'status' => ActionScheduler_Store::STATUS_PENDING,
			),
			'ids'
		);
		$this->assertCount( 1, $jobs );
	}

	/**
	 * A paid order without a CPF, which the job held.
	 */
	private function held(): WC_Order {
		$order = OrderFactory::paid_order( array( array( $this->product, 1 ) ) );
		$this->prepare();
		$this->kit->invoices->run( $order->get_id() );
		$this->assertSame( InvoiceState::PENDING_TAX_ID, $this->state( $order )->status );

		return $order;
	}

	/**
	 * A paid order whose look is due.
	 */
	private function waiting_order(): WC_Order {
		$order = OrderFactory::paid_order( array( array( $this->product, 1 ) ) );
		$this->state( $order )->with(
			array(
				'status'          => InvoiceState::PENDING_TAX_ID,
				'reason'          => 'tax_id_missing',
				'looks'           => 1,
				'next_attempt_at' => time() - 1,
			)
		)->save( $order );

		return $order;
	}

	/**
	 * Answers what a request needs before the order is mapped.
	 */
	private function prepare(): void {
		$item = array(
			'id'   => 'item-1',
			'kind' => 'product',
			'ncm'  => '61091000',
			'cfop' => '5102',
		);
		$this->kit->stackin->will_answer( 200, array( 'data' => array() ) )->will_answer( 200, ConnectionKit::readiness() )->will_answer( 200, $item );
	}

	/**
	 * Brings the next look to now.
	 *
	 * @param WC_Order $order Order.
	 */
	private function due( WC_Order $order ): void {
		$this->state( $order )->with( array( 'next_attempt_at' => time() - 1 ) )->save( $order );
	}

	/**
	 * State kept in the order.
	 *
	 * @param WC_Order $order Order.
	 */
	private function state( WC_Order $order ): InvoiceState {
		$order->read_meta_data( true );
		$state = InvoiceState::of( $order );
		$this->assertNotNull( $state );

		return $state;
	}

	/**
	 * Notes of an order, newest first.
	 *
	 * @param WC_Order $order Order.
	 * @return list<string>
	 */
	private function notes( WC_Order $order ): array {
		return array_column(
			wc_get_order_notes(
				array(
					'order_id' => $order->get_id(),
					'orderby'  => 'date_created_gmt',
					'order'    => 'DESC',
				)
			),
			'content'
		);
	}
}
