<?php
/**
 * Webhook endpoint of the store.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests\Webhook;

use Stackin\WooCommerce\Connection\DatabaseLock;
use Stackin\WooCommerce\Connection\KeepAlive;
use Stackin\WooCommerce\Invoice\InvoiceJob;
use Stackin\WooCommerce\Panel\AccountStore;
use Stackin\WooCommerce\Tests\Support\ConnectionKit;
use Stackin\WooCommerce\Tests\Support\OrderFactory;
use Stackin\WooCommerce\Tests\Support\SignedWebhook;
use Stackin\WooCommerce\Webhook\WebhookJob;
use Stackin\WooCommerce\Webhook\WebhookRoute;
use WP_REST_Response;
use WP_REST_Server;
use WP_UnitTestCase;
use wpdb;

/**
 * Covers WebhookRoute, WebhookJob and Signature.
 */
final class WebhookTest extends WP_UnitTestCase {

	private const ROUTE  = '/stackin/v1/webhook';
	private const SECRET = 'segredo-do-endpoint';

	/**
	 * Connected store.
	 *
	 * @var ConnectionKit
	 */
	private ConnectionKit $kit;

	/**
	 * Requests to this site that start the queue.
	 *
	 * @var list<string>
	 */
	private array $starts = array();

	/**
	 * Connects a store with an endpoint and puts its route in the server.
	 */
	public function set_up(): void {
		parent::set_up();
		remove_all_actions( WebhookJob::HOOK );

		add_filter(
			'pre_http_request',
			function ( mixed $response, array $arguments, string $url ): mixed {
				if ( ! str_contains( $url, 'as_async_request_queue_runner' ) ) {
					return $response;
				}

				$this->starts[] = $url;

				return array(
					'headers'  => array(),
					'body'     => '',
					'response' => array(
						'code'    => 200,
						'message' => '',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			10,
			3
		);

		$this->kit = new ConnectionKit();
		$this->kit->connect();
		$this->kit->accounts->update( array( 'listed' => true ) );
		$this->kit->accounts->keep_webhook( 'hook-1', self::SECRET );

		$GLOBALS['wp_rest_server'] = new WP_REST_Server();
		remove_all_actions( 'rest_api_init' );
		( new WebhookRoute( $this->kit->store, $this->kit->accounts, $this->lock() ) )->register();
		do_action( 'rest_api_init', $GLOBALS['wp_rest_server'] );
		( new WebhookJob( $this->kit->store, $this->kit->authorization, $this->kit->panel ) )->register();
	}

	/**
	 * Leaves the server to the next test.
	 */
	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	/**
	 * A valid delivery is queued once, without its data.
	 */
	public function test_queues_a_delivery_once(): void {
		$delivery = $this->delivery();

		$this->assertAnswer( 200, 'queued', $this->send( $delivery ) );
		$this->assertAnswer( 200, 'repeated', $this->send( $delivery ) );
		$this->assertAnswer( 200, 'queued', $this->send( $this->delivery( signed_at: time() - 60 ) ) );

		$jobs = $this->jobs();
		$this->assertCount( 2, $jobs );
		$this->assertContains( array( 'integration.disconnect', $delivery->delivery_id, $this->kit->store->get()?->id ), $jobs );
		$this->assertSame( array(), $this->kit->stackin->requests() );
	}

	/**
	 * A delivery that was handled is still known.
	 */
	public function test_knows_a_delivery_that_was_handled(): void {
		$delivery = $this->delivery();
		$this->send( $delivery );

		foreach ( as_get_scheduled_actions( array( 'hook' => WebhookJob::HOOK ), 'ids' ) as $id ) {
			\ActionScheduler::store()->mark_complete( $id );
		}

		$this->assertAnswer( 200, 'repeated', $this->send( $delivery ) );
	}

	/**
	 * A captured delivery does not pass again under another id, not even for a store that connected again after it.
	 */
	public function test_refuses_a_replay_under_another_id(): void {
		$delivery = $this->delivery();
		$this->send( $delivery );
		$this->kit->connect();

		$this->assertAnswer( 200, 'repeated', $this->send( $delivery->with_delivery_id( 'another' ) ) );
		$this->assertCount( 1, $this->jobs() );
	}

	/**
	 * A request that Stackin did not sign is refused.
	 *
	 * @dataProvider forgeries
	 *
	 * @param callable(SignedWebhook): SignedWebhook $forge Changes a valid delivery.
	 */
	public function test_refuses_a_forgery( callable $forge ): void {
		$response = $this->send( $forge( $this->delivery() ) );

		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 'stackin_invalid_signature', $response->get_data()['code'] );
		$this->assertSame( array(), $this->jobs() );
	}

	/**
	 * Requests without a valid signature.
	 *
	 * @return array<string, array{0: callable(SignedWebhook): SignedWebhook}>
	 */
	public static function forgeries(): array {
		$signed = static fn ( string $secret, int $at ): callable => static fn (): SignedWebhook => SignedWebhook::make( $secret, 'integration.disconnect', array(), array(), $at );

		return array(
			'wrong secret'  => array( $signed( 'outro', time() ) ),
			'old signature' => array( $signed( self::SECRET, time() - 301 ) ),
			'from later on' => array( $signed( self::SECRET, time() + 400 ) ),
			'other body'    => array( static fn ( SignedWebhook $delivery ): SignedWebhook => $delivery->with_body( str_replace( 'homologation', 'production', $delivery->body ) ) ),
		);
	}

	/**
	 * A delivery without the signature, or to a store without an endpoint, is refused.
	 */
	public function test_refuses_without_signature_or_secret(): void {
		$request = $this->delivery()->request( self::ROUTE );
		$request->remove_header( 'Stackin-Signature' );
		$this->assertSame( 401, rest_do_request( $request )->get_status() );

		$this->kit->accounts->update( array( 'webhook_secret' => '' ) );
		$this->assertSame( 401, $this->send( SignedWebhook::make( '', 'integration.disconnect', array() ) )->get_status() );
	}

	/**
	 * A signed delivery without an id is refused, because it could not be told from a repeated one.
	 */
	public function test_refuses_a_delivery_without_id(): void {
		$this->assertSame( 400, $this->send( $this->delivery()->with_delivery_id( '' ) )->get_status() );
	}

	/**
	 * What is not for this store is answered and ignored.
	 *
	 * @dataProvider strangers
	 *
	 * @param string                $event    Event name.
	 * @param array<string, mixed>  $data     Fields that replace the data.
	 * @param array<string, string> $envelope Fields that replace the envelope.
	 */
	public function test_ignores_what_is_not_for_this_store( string $event, array $data, array $envelope ): void {
		$this->assertAnswer( 200, 'ignored', $this->send( $this->delivery( $event, $data, $envelope ) ) );
		$this->assertSame( array(), $this->jobs() );
	}

	/**
	 * Deliveries of others.
	 *
	 * @return array<string, array{0: string, 1: array<string, mixed>, 2: array<string, string>}>
	 */
	public static function strangers(): array {
		return array(
			'other store'       => array( 'integration.disconnect', array( 'external_account_id' => 'outra' ), array() ),
			'other platform'    => array( 'integration.disconnect', array( 'provider' => 'shopify' ), array() ),
			'other environment' => array( 'integration.disconnect', array(), array( 'environment' => 'production' ) ),
			'other company'     => array( 'integration.disconnect', array(), array( 'company_id' => '00000000-0000-4000-8000-000000000002' ) ),
			'retry elsewhere'   => array( 'integration.order_retry', array( 'external_account_id' => 'outra' ), array() ),
			'retry of shopify'  => array( 'integration.order_retry', array( 'provider' => 'shopify' ), array() ),
			'retry of nothing'  => array( 'integration.order_retry', array(), array() ),
			'unknown order'     => array( 'integration.order_issue', array( 'external_order_id' => '999999' ), array() ),
			'not an order id'   => array( 'integration.order_issue', array( 'external_order_id' => '42abc' ), array() ),
			'other event'       => array( 'invoice.created', array(), array() ),
			'other invoice'     => array( 'invoice.authorized', array(), array() ),
			'invoice of other'  => array( 'invoice.authorized', array( 'external_reference' => 'woocommerce:outra:order:42' ), array() ),
		);
	}

	/**
	 * A notice about an invoice only queues the reading of its order, whatever it says.
	 */
	public function test_queues_the_reading_of_an_invoice(): void {
		$data = array( 'external_reference' => "woocommerce:{$this->kit->accounts->get()['id']}:order:42" );

		$this->assertAnswer( 200, 'queued', $this->send( $this->delivery( 'invoice.authorized', $data ) ) );
		$this->assertAnswer( 200, 'repeated', $this->send( $this->delivery( 'invoice.cancelled', $data ) ) );
		$this->assertSame( array(), $this->jobs() );
		$this->assertTrue( as_has_scheduled_action( InvoiceJob::CHECK, array( 42 ), KeepAlive::GROUP ) );
		$this->assertSame( array(), $this->kit->stackin->requests() );
	}

	/**
	 * Both buttons of the panel queue the NF-e of the order as a click in the store does, once, and start the queue.
	 *
	 * @dataProvider buttons
	 *
	 * @param string $event Event name.
	 */
	public function test_queues_what_the_panel_asked_for( string $event ): void {
		$order_id = OrderFactory::order( array( array( OrderFactory::product(), 1 ) ) )->get_id();
		$data     = array( 'external_order_id' => (string) $order_id );

		$this->assertAnswer( 200, 'queued', $this->send( $this->delivery( $event, $data ) ) );
		$this->assertCount( 1, $this->starts );
		$this->assertAnswer( 200, 'repeated', $this->send( $this->delivery( $event, $data, signed_at: time() - 60 ) ) );

		$this->assertCount( 1, $this->starts );
		$this->assertTrue( as_has_scheduled_action( InvoiceJob::HOOK, array( $order_id, true ), KeepAlive::GROUP ) );
		$this->assertSame( array(), $this->jobs() );
	}

	/**
	 * Stackin signs again when it repeats a delivery. One click never issues twice, also when its job already ran.
	 */
	public function test_knows_a_click_that_was_handled(): void {
		$order_id = OrderFactory::order( array( array( OrderFactory::product(), 1 ) ) )->get_id();
		$data     = array( 'external_order_id' => (string) $order_id );
		$click    = $this->delivery( 'integration.order_retry', $data );
		$this->send( $click );
		as_unschedule_all_actions( InvoiceJob::HOOK );

		$again = $this->delivery( 'integration.order_retry', $data, signed_at: time() - 60 )->with_delivery_id( $click->delivery_id );

		$this->assertAnswer( 200, 'repeated', $this->send( $again ) );
		$this->assertFalse( as_has_scheduled_action( InvoiceJob::HOOK, array( $order_id, true ), KeepAlive::GROUP ) );
	}

	/**
	 * Events of the buttons.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function buttons(): array {
		return array(
			'retry' => array( 'integration.order_retry' ),
			'issue' => array( 'integration.order_issue' ),
		);
	}

	/**
	 * A copy of the store does not take the deliveries of the original, and a request changes nothing in a store that moved.
	 */
	public function test_refuses_on_a_copy(): void {
		$delivery = $this->delivery();
		ConnectionKit::move_site( 'https://copia.example' );

		$account = get_option( AccountStore::OPTION );

		$this->assertSame( 401, $this->send( $delivery )->get_status() );
		$this->assertSame( array(), $this->jobs() );
		$this->assertSame( $account, get_option( AccountStore::OPTION ) );
	}

	/**
	 * While another process queues, Stackin is asked to send again.
	 */
	public function test_asks_for_another_delivery_when_busy(): void {
		$other = new wpdb( ...array_map( 'constant', array( 'DB_USER', 'DB_PASSWORD', 'DB_NAME', 'DB_HOST' ) ) );
		$other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $this->lock()->name() ) );

		$this->assertSame( 503, $this->send( $this->delivery() )->get_status() );
		$other->close();
	}

	/**
	 * The disconnection asked for in the panel removes the store there and ends the connection.
	 */
	public function test_disconnects(): void {
		$connection_id = (string) $this->kit->store->get()?->id;
		$this->kit->stackin->will_answer( 204, array() )->will_answer( 200, array() );

		do_action( WebhookJob::HOOK, 'integration.disconnect', 'delivery-1', $connection_id );

		$this->assertSame( 'DELETE', $this->kit->stackin->requests()[0]->getMethod() );
		$this->assertSame( array( array( 'token' => 'refresh-1' ) ), $this->kit->oauth->sent( '/oauth/revoke' ) );
		$this->assertNull( $this->kit->store->get() );

		do_action( WebhookJob::HOOK, 'integration.disconnect', 'delivery-1', $connection_id );
		$this->assertCount( 2, $this->kit->stackin->requests() );
	}

	/**
	 * While Stackin does not confirm the removal the store stays connected; the last attempt disconnects it anyway.
	 */
	public function test_tries_the_disconnection_again(): void {
		$connection_id = (string) $this->kit->store->get()?->id;
		$this->kit->stackin->will_answer( 503, array() )->will_answer( 503, array() );
		do_action( WebhookJob::HOOK, 'integration.disconnect', 'delivery-1', $connection_id );

		$this->assertNotNull( $this->kit->store->get() );
		$this->assertSame( array( array( 'integration.disconnect', 'delivery-1', $connection_id, 2 ) ), $this->jobs() );

		$this->kit->stackin->will_answer( 503, array() )->will_answer( 503, array() );
		do_action( WebhookJob::HOOK, 'integration.disconnect', 'delivery-1', $connection_id, 3 );

		$this->assertNull( $this->kit->store->get() );
		$this->assertCount( 1, $this->jobs() );
	}

	/**
	 * A job of an earlier connection does not end the one that came after it.
	 */
	public function test_leaves_a_newer_connection_alone(): void {
		$earlier = (string) $this->kit->store->get()?->id;
		$this->kit->connect();

		do_action( WebhookJob::HOOK, 'integration.disconnect', 'delivery-1', $earlier, 2 );

		$this->assertNotNull( $this->kit->store->get() );
		$this->assertSame( array(), $this->kit->stackin->requests() );
	}

	/**
	 * When the store cannot remove its connection, the job tries again.
	 */
	public function test_tries_again_when_the_connection_is_busy(): void {
		$connection_id = (string) $this->kit->store->get()?->id;
		$this->kit->stackin->will_answer( 204, array() )->will_answer( 200, array() );
		$other = new wpdb( ...array_map( 'constant', array( 'DB_USER', 'DB_PASSWORD', 'DB_NAME', 'DB_HOST' ) ) );
		$other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $this->kit->lock->name() ) );

		do_action( WebhookJob::HOOK, 'integration.disconnect', 'delivery-1', $connection_id );
		$other->close();

		$this->assertNotNull( $this->kit->store->get() );
		$this->assertSame( array( array( 'integration.disconnect', 'delivery-1', $connection_id, 2 ) ), $this->jobs() );
	}

	/**
	 * Renewed tokens belong to the same connection.
	 */
	public function test_keeps_the_id_of_the_connection(): void {
		$connection = $this->kit->store->get();

		$this->assertNotSame( '', $connection?->id );
		$this->assertSame( $connection?->id, $connection?->with_tokens( 'a', 'r', 1 )->for_current_site()->id );
	}

	/**
	 * Deactivating removes the pending jobs.
	 */
	public function test_unschedules(): void {
		$this->send( $this->delivery() );
		WebhookJob::unschedule();

		$this->assertFalse( as_has_scheduled_action( WebhookJob::HOOK, null, KeepAlive::GROUP ) );
	}

	/**
	 * A delivery for this store.
	 *
	 * @param string                $event    Event name.
	 * @param array<string, mixed>  $data     Fields that replace the data.
	 * @param array<string, string> $envelope Fields that replace the envelope.
	 * @param int|null              $signed_at Moment of the signature, now when null.
	 */
	private function delivery( string $event = 'integration.disconnect', array $data = array(), array $envelope = array(), ?int $signed_at = null ): SignedWebhook {
		$account = array(
			'provider'            => 'woocommerce',
			'external_account_id' => $this->kit->accounts->get()['id'],
		);

		return SignedWebhook::make( self::SECRET, $event, array_merge( $account, $data ), $envelope, $signed_at );
	}

	/**
	 * Hands a delivery to the route.
	 *
	 * @param SignedWebhook $delivery Delivery.
	 */
	private function send( SignedWebhook $delivery ): WP_REST_Response {
		return rest_do_request( $delivery->request( self::ROUTE ) );
	}

	/**
	 * Arguments of the pending jobs.
	 *
	 * @return list<array<array-key, mixed>>
	 */
	private function jobs(): array {
		$jobs = as_get_scheduled_actions(
			array(
				'hook'   => WebhookJob::HOOK,
				'status' => \ActionScheduler_Store::STATUS_PENDING,
			)
		);

		return array_values( array_map( static fn ( $job ): array => $job->get_args(), $jobs ) );
	}

	/**
	 * Lock of the route.
	 */
	private function lock(): DatabaseLock {
		return new DatabaseLock( 0, 'webhook' );
	}

	/**
	 * Checks an answer of the route.
	 *
	 * @param int              $code     Expected HTTP status.
	 * @param string           $status   Expected result.
	 * @param WP_REST_Response $response Answer.
	 */
	private function assertAnswer( int $code, string $status, WP_REST_Response $response ): void {
		$this->assertSame( $code, $response->get_status() );
		$this->assertSame( array( 'status' => $status ), $response->get_data() );
	}
}
