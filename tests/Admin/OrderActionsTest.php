<?php
/**
 * Actions of the orders in the admin.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests\Admin;

use Stackin\WooCommerce\Admin\OrderActions;
use Stackin\WooCommerce\Invoice\InvoiceJob;
use Stackin\WooCommerce\Invoice\InvoiceState;
use Stackin\WooCommerce\Tests\Support\ConnectionKit;
use Stackin\WooCommerce\Tests\Support\OrderFactory;
use WC_Order;
use WP_UnitTestCase;

/**
 * Covers OrderActions and InvoiceJob::ask().
 */
final class OrderActionsTest extends WP_UnitTestCase {

	/**
	 * Connected store.
	 *
	 * @var ConnectionKit
	 */
	private ConnectionKit $kit;

	/**
	 * Actions under test.
	 *
	 * @var OrderActions
	 */
	private OrderActions $actions;

	/**
	 * Connects a store and signs its manager in.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->kit = new ConnectionKit();
		$this->kit->connect();
		$this->actions = new OrderActions( $this->kit->invoices );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
	}

	/**
	 * Takes the answer of the last list away.
	 */
	public function tear_down(): void {
		unset( $_GET[ OrderActions::COUNT ], $GLOBALS['current_screen'] );
		parent::tear_down();
	}

	/**
	 * The action has a name for each status, and is not offered where it cannot work.
	 *
	 * @dataProvider labels
	 *
	 * @param string      $status   Status of the NF-e.
	 * @param string|null $expected Label, null when the action is not there.
	 */
	public function test_offers_the_action( string $status, ?string $expected ): void {
		$order = $this->order( $status );

		$this->assertSame( $expected, $this->actions->add_action( array(), $order )[ OrderActions::ACTION ] ?? null );
	}

	/**
	 * Labels by status.
	 *
	 * @return array<string, array{0: string, 1: string|null}>
	 */
	public static function labels(): array {
		return array(
			'received'   => array( InvoiceState::RECEIVED, 'Issue NF-e now' ),
			'pending'    => array( InvoiceState::PENDING_ADDRESS, 'Issue NF-e now' ),
			'issuing'    => array( InvoiceState::ISSUING, 'Issue NF-e now' ),
			'rejected'   => array( InvoiceState::REJECTED, 'Try the NF-e again' ),
			'failed'     => array( InvoiceState::FAILED, 'Try the NF-e again' ),
			'authorized' => array( InvoiceState::AUTHORIZED, null ),
			'cancelled'  => array( InvoiceState::CANCELLED, null ),
		);
	}

	/**
	 * Without a connection nothing is offered.
	 */
	public function test_offers_nothing_without_a_connection(): void {
		$order = $this->order( InvoiceState::RECEIVED );
		$this->kit->store->clear();

		$this->assertSame( array(), $this->actions->add_action( array(), $order ) );
		$this->assertSame( array(), $this->actions->add_action( array() ) );
		$this->assertSame( array(), $this->actions->add_bulk_action( array() ) );
	}

	/**
	 * Asking queues one job that knows it is a click, and sends nothing in the request of the admin.
	 */
	public function test_asks_once(): void {
		$order = $this->order( InvoiceState::REJECTED );

		$this->actions->ask( $order );
		$this->actions->ask( $order );

		$this->assertSame( array( array( $order->get_id(), true ) ), $this->asked() );
		$this->assertSame( array(), $this->kit->stackin->requests() );
	}

	/**
	 * A user who cannot edit orders asks for nothing.
	 */
	public function test_refuses_without_the_capability(): void {
		$order = $this->order( InvoiceState::RECEIVED );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->actions->ask( $order );

		$this->assertSame( 'edit.php', $this->actions->ask_many( 'edit.php', OrderActions::ACTION, array( $order->get_id() ) ) );
		$this->assertSame( array(), $this->asked() );
	}

	/**
	 * The list of either storage queues what it can and says how many.
	 *
	 * @dataProvider screens
	 *
	 * @param string $screen Id of the list.
	 */
	public function test_asks_for_many( string $screen ): void {
		$this->actions->register();
		$first  = $this->order( InvoiceState::RECEIVED );
		$second = $this->order( InvoiceState::FAILED );
		$valid  = $this->order( InvoiceState::AUTHORIZED );

		$this->assertNotFalse( has_filter( "bulk_actions-{$screen}", array( $this->actions, 'add_bulk_action' ) ) );
		$this->assertNotFalse( has_filter( "handle_bulk_actions-{$screen}", array( $this->actions, 'ask_many' ) ) );
		$this->assertArrayHasKey( OrderActions::ACTION, $this->actions->add_bulk_action( array() ) );
		$this->assertSame( 'edit.php', $this->actions->ask_many( 'edit.php', 'trash', array( $first->get_id() ) ) );

		$url = $this->actions->ask_many( 'edit.php', OrderActions::ACTION, array( $first->get_id(), (string) $second->get_id(), $valid->get_id(), 999999 ) );

		$this->assertSame( 'edit.php?stackin_queued=2', $url );
		$this->assertEqualsCanonicalizing( array( array( $first->get_id(), true ), array( $second->get_id(), true ) ), $this->asked() );

		$_GET[ OrderActions::COUNT ] = '2';
		set_current_screen( $screen );
		$this->assertStringContainsString( 'The NF-e of 2 orders was asked for.', get_echo( array( $this->actions, 'render_notice' ) ) );

		set_current_screen( 'dashboard' );
		$this->assertSame( '', get_echo( array( $this->actions, 'render_notice' ) ) );
	}

	/**
	 * Lists of orders.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function screens(): array {
		return array(
			'hpos'   => array( 'woocommerce_page_wc-orders' ),
			'legacy' => array( 'edit-shop_order' ),
		);
	}

	/**
	 * An unpaid order can be asked for, a cancelled one cannot.
	 */
	public function test_takes_an_unpaid_order(): void {
		$order = OrderFactory::order( array( array( OrderFactory::product(), 1 ) ) );
		$this->assertTrue( $this->kit->invoices->ask( $order ) );

		$order->update_status( 'cancelled' );
		$this->assertFalse( $this->kit->invoices->ask( $order ) );
	}

	/**
	 * A paid order in a state.
	 *
	 * @param string $status Status of the NF-e.
	 */
	private function order( string $status ): WC_Order {
		$order = OrderFactory::paid_order( array( array( OrderFactory::product(), 1 ) ) );
		$order->read_meta_data( true );
		InvoiceState::of( $order )?->to( $status )->save( $order );

		return $order;
	}

	/**
	 * Arguments of the jobs that a click queued.
	 *
	 * @return list<array<array-key, mixed>>
	 */
	private function asked(): array {
		$jobs = as_get_scheduled_actions(
			array(
				'hook'     => InvoiceJob::HOOK,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => -1,
			)
		);
		$args = array_map( static fn ( $job ): array => $job->get_args(), $jobs );

		return array_values( array_filter( $args, static fn ( array $arguments ): bool => isset( $arguments[1] ) ) );
	}
}
