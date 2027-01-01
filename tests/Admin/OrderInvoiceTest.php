<?php
/**
 * The authorized NF-e on the order screen.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests\Admin;

use RuntimeException;
use Stackin\WooCommerce\Admin\OrderInvoice;
use Stackin\WooCommerce\Invoice\InvoiceState;
use Stackin\WooCommerce\Tests\Support\ConnectionKit;
use Stackin\WooCommerce\Tests\Support\OrderFactory;
use WC_Order;
use WP_UnitTestCase;

/**
 * Covers OrderInvoice.
 */
final class OrderInvoiceTest extends WP_UnitTestCase {

	private const KEY = '42270111222333000181550010000001231123456780';

	/**
	 * Connected store.
	 *
	 * @var ConnectionKit
	 */
	private ConnectionKit $kit;

	/**
	 * What the sender got: the bytes and the file name.
	 *
	 * @var list<array{0: string, 1: string}>
	 */
	private array $sent = array();

	/**
	 * Screen under test.
	 *
	 * @var OrderInvoice
	 */
	private OrderInvoice $screen;

	/**
	 * Connects a store, signs its manager in and makes a refused request raise.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->kit    = new ConnectionKit();
		$this->sent   = array();
		$this->screen = new OrderInvoice(
			$this->kit->store,
			$this->kit->api,
			function ( string $pdf, string $name ): void {
				$this->sent[] = array( $pdf, $name );
			}
		);

		$this->kit->connect();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		add_filter(
			'wp_die_handler',
			static fn (): callable => static function ( string $message, string $title, array $args ): void {
				throw new RuntimeException( $message . '|' . ( $args['response'] ?? 0 ) );
			}
		);
	}

	/**
	 * Takes the request away.
	 */
	public function tear_down(): void {
		unset( $_GET['order_id'], $_REQUEST['_wpnonce'], $GLOBALS['wp_meta_boxes'] );
		parent::tear_down();
	}

	/**
	 * The access key carries the number and the series.
	 */
	public function test_reads_the_number_and_the_series_of_the_key(): void {
		$this->assertSame( 123, OrderInvoice::number( self::KEY ) );
		$this->assertSame( 1, OrderInvoice::series( self::KEY ) );
	}

	/**
	 * The box shows the number, the series, the key and the way to the DANFE.
	 */
	public function test_shows_the_authorized_nfe(): void {
		$order = $this->order( InvoiceState::AUTHORIZED );

		$html = get_echo( array( $this->screen, 'render' ), array( $order ) );

		$this->assertStringContainsString( 'Number:</strong> 123<br>', $html );
		$this->assertStringContainsString( 'Series:</strong> 1</p>', $html );
		$this->assertStringContainsString( 'value="' . self::KEY . '"', $html );
		$this->assertStringContainsString( 'Copy the access key', $html );
		$this->assertStringContainsString( 'Download DANFE (PDF)', $html );
		$this->assertStringContainsString( 'action=' . OrderInvoice::DOWNLOAD, $html );
		$this->assertStringContainsString( '_wpnonce=', $html );
		$this->assertStringNotContainsString( 'access-1', $html );
	}

	/**
	 * Another environment or company has no download, and the key stays readable.
	 */
	public function test_hides_the_download_of_another_connection(): void {
		$order = $this->order( InvoiceState::AUTHORIZED, 'production' );

		$html = get_echo( array( $this->screen, 'render' ), array( $order ) );

		$this->assertStringContainsString( self::KEY, $html );
		$this->assertStringNotContainsString( 'Download DANFE', $html );
	}

	/**
	 * Other screens fire the same hook with other objects.
	 */
	public function test_ignores_the_objects_of_other_screens(): void {
		$this->screen->add_box( 'comment', new \stdClass() );
		$this->screen->add_box( 'link', null );

		$this->assertArrayNotHasKey( wc_get_page_screen_id( 'shop-order' ), $GLOBALS['wp_meta_boxes'] ?? array() );
	}

	/**
	 * Only an authorized NF-e gets the box.
	 *
	 * @dataProvider statuses
	 *
	 * @param string $status   Status of the NF-e.
	 * @param bool   $is_added Whether the box appears.
	 */
	public function test_adds_the_box_only_when_authorized( string $status, bool $is_added ): void {
		$order  = $this->order( $status );
		$screen = wc_get_page_screen_id( 'shop-order' );

		$this->screen->add_box( 'shop-order', $order );

		$this->assertSame( $is_added, isset( $GLOBALS['wp_meta_boxes'][ $screen ]['side']['default']['stackin-nfe-invoice'] ) );
	}

	/**
	 * Statuses.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public static function statuses(): array {
		return array(
			'authorized' => array( InvoiceState::AUTHORIZED, true ),
			'issuing'    => array( InvoiceState::ISSUING, false ),
			'rejected'   => array( InvoiceState::REJECTED, false ),
			'cancelled'  => array( InvoiceState::CANCELLED, false ),
		);
	}

	/**
	 * The box does not print for someone who cannot edit orders.
	 */
	public function test_prints_nothing_without_the_capability(): void {
		$order = $this->order( InvoiceState::AUTHORIZED );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertSame( '', get_echo( array( $this->screen, 'render' ), array( $order ) ) );
	}

	/**
	 * The download fetches the PDF with the credential of the store and hands it to the browser.
	 */
	public function test_downloads_the_danfe(): void {
		$order = $this->order( InvoiceState::AUTHORIZED );
		$this->kit->stackin->will_answer_raw( 200, "%PDF-1.7\nbytes", array( 'Content-Type' => 'application/pdf' ) );
		$this->request( $order );

		$this->screen->handle_download();

		$this->assertSame( array( array( "%PDF-1.7\nbytes", 'danfe-' . self::KEY . '.pdf' ) ), $this->sent );
		$this->assertSame( '/api/v1/invoices/' . self::KEY . '/pdf', $this->kit->stackin->requests()[0]->getUri()->getPath() );
		$this->assertStringContainsString( 'document_type=nfe', $this->kit->stackin->requests()[0]->getUri()->getQuery() );
	}

	/**
	 * A download without a valid nonce ends before the API is called.
	 */
	public function test_refuses_a_bad_nonce(): void {
		$order                = $this->order( InvoiceState::AUTHORIZED );
		$_GET['order_id']     = (string) $order->get_id();
		$_REQUEST['_wpnonce'] = 'wrong';

		$this->expectException( RuntimeException::class );

		try {
			$this->screen->handle_download();
		} finally {
			$this->assertSame( array(), $this->sent );
			$this->assertSame( array(), $this->kit->stackin->requests() );
		}
	}

	/**
	 * A user who cannot edit orders gets a 403 even with a valid nonce.
	 */
	public function test_refuses_without_the_capability_on_download(): void {
		$order = $this->order( InvoiceState::AUTHORIZED );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->request( $order );

		$this->expectExceptionMessage( '|403' );

		$this->screen->handle_download();
	}

	/**
	 * An order without an authorized NF-e has no DANFE.
	 */
	public function test_refuses_an_order_that_is_not_authorized(): void {
		$order = $this->order( InvoiceState::REJECTED );
		$this->request( $order );

		$this->expectExceptionMessage( '|404' );

		try {
			$this->screen->handle_download();
		} finally {
			$this->assertSame( array(), $this->kit->stackin->requests() );
		}
	}

	/**
	 * When Stackin does not deliver the PDF, nothing is sent to the browser.
	 *
	 * @dataProvider failures
	 *
	 * @param callable $queue Queues the answer of Stackin.
	 */
	public function test_sends_nothing_when_stackin_does_not_deliver( callable $queue ): void {
		$order = $this->order( InvoiceState::AUTHORIZED );
		$queue( $this->kit->stackin );
		$this->request( $order );

		try {
			$this->screen->handle_download();
			$this->fail( 'The request should have ended.' );
		} catch ( RuntimeException $ended ) {
			$this->assertStringEndsWith( '|502', $ended->getMessage() );
		}

		$this->assertSame( array(), $this->sent );
	}

	/**
	 * Answers that are not a PDF.
	 *
	 * @return array<string, array{0: callable}>
	 */
	public static function failures(): array {
		return array(
			'not found' => array( static fn ( $api ) => $api->will_answer( 404, array( 'detail' => 'Not found' ) ) ),
			'server'    => array( static fn ( $api ) => $api->will_answer( 500, array( 'detail' => 'Error' ) ) ),
			'no answer' => array( static fn ( $api ) => $api->will_not_answer() ),
			'not a pdf' => array( static fn ( $api ) => $api->will_answer_raw( 200, '<html>' ) ),
		);
	}

	/**
	 * Puts a valid request of the order in the superglobals.
	 *
	 * @param WC_Order $order Order.
	 */
	private function request( WC_Order $order ): void {
		$_GET['order_id']     = (string) $order->get_id();
		$_REQUEST['_wpnonce'] = wp_create_nonce( OrderInvoice::DOWNLOAD . $order->get_id() );
	}

	/**
	 * A paid order with an NF-e in a state.
	 *
	 * @param string $status      Status of the NF-e.
	 * @param string $environment Environment the NF-e belongs to.
	 */
	private function order( string $status, string $environment = 'homologation' ): WC_Order {
		$order = OrderFactory::paid_order( array( array( OrderFactory::product(), 1 ) ) );

		$order->read_meta_data( true );
		InvoiceState::of( $order )?->to(
			$status,
			array(
				'environment' => $environment,
				'access_key'  => self::KEY,
			)
		)->save( $order );

		return $order;
	}
}
