<?php
/**
 * Presence of the store in the Stackin panel.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests\Panel;

use Stackin\WooCommerce\Connection\ConnectionError;
use Stackin\WooCommerce\Connection\DatabaseLock;
use Stackin\WooCommerce\Panel\AccountStore;
use Stackin\WooCommerce\Panel\Panel;
use Stackin\WooCommerce\Tests\Support\ConnectionKit;
use WP_UnitTestCase;
use wpdb;

/**
 * Covers Panel, PanelClient and AccountStore.
 */
final class PanelTest extends WP_UnitTestCase {

	private const URL = 'https://loja.example/wp-json/stackin/v1/webhook';

	/**
	 * Gives the site a public webhook address.
	 */
	public function set_up(): void {
		parent::set_up();
		add_filter( 'rest_url', static fn (): string => self::URL );
	}

	/**
	 * The first sync lists the store and registers a signed endpoint for the events the plugin handles.
	 */
	public function test_lists_the_store_and_registers_the_endpoint(): void {
		$kit = new ConnectionKit();
		$kit->connect();
		update_option( 'blogname', 'Loja &amp; Cia' );
		$kit->stackin
			->will_answer( 200, array() )
			->will_answer( 200, array() )
			->will_answer( 201, array( 'id' => 'hook-1' ) );

		$this->assertSame( array(), $kit->panel->sync() );

		$account  = $kit->accounts->get();
		$requests = $kit->stackin->requests();
		$this->assertTrue( $account['listed'] );
		$this->assertSame( 'hook-1', $account['webhook_id'] );
		$this->assertSame( "PUT /api/v1/integrations/woocommerce/{$account['id']}", $requests[0]->getMethod() . ' ' . $requests[0]->getUri()->getPath() );
		$this->assertSame(
			'{"display_name":"Loja & Cia","status":"active","settings_schema":{"type":"object","properties":{}},"settings":{}}',
			(string) $requests[0]->getBody()
		);

		$endpoint = json_decode( (string) $requests[2]->getBody(), true );
		$this->assertSame( self::URL, $endpoint['url'] );
		$this->assertSame( Panel::EVENTS, $endpoint['events'] );
		$this->assertSame( 64, strlen( $endpoint['secret'] ) );
		$this->assertSame( $endpoint['secret'], $kit->accounts->webhook_secret() );
		$this->assertFalse( $kit->panel->claim_new_events() );
		$this->assertStringNotContainsString( $endpoint['secret'], (string) wp_json_encode( get_option( AccountStore::OPTION ) ) );
	}

	/**
	 * A second sync keeps the endpoint.
	 */
	public function test_keeps_a_registered_endpoint(): void {
		$kit = $this->registered();
		$kit->stackin->will_answer( 200, array() )->will_answer( 200, array( $this->endpoint( 'hook-1' ), $this->endpoint( 'other', 'https://outra.example/hook' ) ) );

		$this->assertSame( array(), $kit->panel->sync() );
		$this->assertSame( 0, $kit->stackin->pending() );
		$this->assertSame( 'hook-1', $kit->accounts->get()['webhook_id'] );
	}

	/**
	 * Other events are replaced in place.
	 */
	public function test_updates_the_events(): void {
		$kit = $this->registered();
		$kit->stackin
			->will_answer( 200, array() )
			->will_answer( 200, array( array( 'events' => array( 'integration.disconnect' ) ) + $this->endpoint( 'hook-1' ) ) )
			->will_answer( 200, array() );

		$this->assertSame( array(), $kit->panel->sync() );
		$this->assertSame( 'PATCH', $kit->stackin->requests()[2]->getMethod() );
		$this->assertSame( '{"events":["integration.disconnect","integration.order_retry","integration.order_issue","invoice.authorized","invoice.rejected","invoice.cancelled"]}', (string) $kit->stackin->requests()[2]->getBody() );
	}

	/**
	 * An update that handles other events is noticed once, and only in a store with an endpoint.
	 */
	public function test_notices_new_events_once(): void {
		$this->assertFalse( ( new ConnectionKit() )->panel->claim_new_events() );

		$kit = $this->registered();

		$this->assertTrue( $kit->panel->claim_new_events() );
		$this->assertFalse( $kit->panel->claim_new_events() );
	}

	/**
	 * An endpoint of this address whose secret is unknown is replaced, not duplicated.
	 */
	public function test_replaces_an_unknown_endpoint(): void {
		$kit = new ConnectionKit();
		$kit->connect();
		$kit->stackin
			->will_answer( 200, array() )
			->will_answer( 200, array( $this->endpoint( 'old' ), array( 'is_active' => false ) + $this->endpoint( 'inactive' ) ) )
			->will_answer( 204, array() )
			->will_answer( 201, array( 'id' => 'hook-2' ) );

		$this->assertSame( array(), $kit->panel->sync() );
		$this->assertSame( '/api/v1/webhooks/old', $kit->stackin->requests()[2]->getUri()->getPath() );
		$this->assertSame( 'hook-2', $kit->accounts->get()['webhook_id'] );
	}

	/**
	 * Each failure is named and recorded, and a refused store registers no endpoint.
	 *
	 * @dataProvider failures
	 *
	 * @param int         $status   Status of the answer.
	 * @param string|null $code     Code of the refusal.
	 * @param string      $expected Expected failure.
	 */
	public function test_records_a_refused_store( int $status, ?string $code, string $expected ): void {
		$kit = new ConnectionKit();
		$kit->connect();
		$kit->stackin->will_answer( $status, array( 'detail' => array( 'code' => $code ) ) );

		$this->assertSame( array( $expected ), $kit->panel->sync() );
		$this->assertCount( 1, $kit->stackin->requests() );
		$this->assertSame( $expected, $kit->accounts->get()['panel_error'] );
		$this->assertFalse( $kit->accounts->get()['listed'] );
	}

	/**
	 * Failures of the PUT.
	 *
	 * @return array<string, array{0: int, 1: string|null, 2: string}>
	 */
	public static function failures(): array {
		return array(
			'another company' => array( 409, 'integration_owned_elsewhere', Panel::OWNED_ELSEWHERE ),
			'another app'     => array( 403, 'integration_owned_by_another_app', Panel::ANOTHER_APP ),
			'server down'     => array( 503, null, Panel::UNREACHABLE ),
			'refused'         => array( 422, null, Panel::REFUSED ),
		);
	}

	/**
	 * Without a public HTTPS address the store is listed and the endpoint is not asked for.
	 */
	public function test_does_not_register_a_private_address(): void {
		add_filter( 'rest_url', static fn (): string => 'http://localhost:8888/wp-json/stackin/v1/webhook', 20 );
		$kit = new ConnectionKit();
		$kit->connect();
		$kit->stackin->will_answer( 200, array() );

		$this->assertSame( array( Panel::NOT_PUBLIC ), $kit->panel->sync() );
		$this->assertTrue( $kit->accounts->get()['listed'] );
		$this->assertCount( 1, $kit->stackin->requests() );
	}

	/**
	 * Addresses Stackin refuses.
	 */
	public function test_tells_public_addresses(): void {
		$this->assertTrue( Panel::is_public( self::URL ) );
		$this->assertTrue( Panel::is_public( 'https://loja.example/index.php?rest_route=/stackin/v1/webhook' ) );

		foreach ( array( 'http://loja.example', 'https://localhost', 'https://10.0.0.1', 'https://[::1]/x', 'https://loja.local', 'https://loja' ) as $url ) {
			$this->assertFalse( Panel::is_public( $url ), $url );
		}
	}

	/**
	 * Leaving removes the endpoint and the store; coming back registers one new endpoint under the same id.
	 */
	public function test_leaves_and_comes_back(): void {
		$kit = $this->registered();
		$id  = $kit->accounts->get()['id'];
		$kit->stackin->will_answer( 204, array() )->will_answer( 200, array( $this->endpoint( 'hook-1' ), $this->endpoint( 'lost' ), $this->endpoint( 'other', 'https://outra.example/hook' ) ) )->will_answer( 204, array() )->will_answer( 204, array() );

		$this->assertSame( array(), $kit->panel->leave() );
		$this->assertSame( array( 'DELETE', 'GET', 'DELETE', 'DELETE' ), array_map( static fn ( $request ): string => $request->getMethod(), $kit->stackin->requests() ) );
		$this->assertFalse( $kit->accounts->get()['listed'] );
		$this->assertSame( '', $kit->accounts->webhook_secret() );

		$kit->stackin->will_answer( 200, array() )->will_answer( 200, array() )->will_answer( 201, array( 'id' => 'hook-2' ) );
		$this->assertSame( array(), $kit->panel->sync() );
		$this->assertSame( $id, $kit->accounts->get()['id'] );
	}

	/**
	 * What Stackin did not remove stays recorded, and what is gone counts as removed.
	 */
	public function test_records_what_was_not_removed(): void {
		$kit = $this->registered();
		$kit->stackin->will_answer( 404, array() )->will_answer( 503, array() );

		$this->assertSame( array( Panel::UNREACHABLE ), $kit->panel->leave() );
		$this->assertSame( 'hook-1', $kit->accounts->get()['webhook_id'] );
		$this->assertFalse( $kit->accounts->get()['listed'] );
	}

	/**
	 * A store whose registration got no answer is removed too.
	 */
	public function test_removes_a_store_that_is_not_known_to_be_listed(): void {
		$kit = new ConnectionKit();
		$kit->connect();
		$kit->stackin->will_answer( 503, array() )->will_answer( 200, array() );

		$this->assertSame( array( Panel::UNREACHABLE ), $kit->panel->leave() );
		$this->assertSame( 'DELETE', $kit->stackin->requests()[0]->getMethod() );
	}

	/**
	 * A sync that finds another one running says so.
	 */
	public function test_tells_that_another_process_is_working(): void {
		$kit = new ConnectionKit();
		$kit->connect();
		$other = new wpdb( ...array_map( 'constant', array( 'DB_USER', 'DB_PASSWORD', 'DB_NAME', 'DB_HOST' ) ) );
		$other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', ( new DatabaseLock( 0, 'panel' ) )->name() ) );

		$this->assertSame( array( Panel::BUSY ), $kit->panel->sync() );
		$this->assertSame( array(), $kit->stackin->requests() );

		$other->close();
	}

	/**
	 * The merchant learns why the panel did not open.
	 *
	 * @dataProvider handoffs
	 *
	 * @param int    $status   Status of the answer.
	 * @param string $expected Expected reason.
	 * @param bool   $listed   Whether the store still counts as listed.
	 */
	public function test_tells_why_the_panel_did_not_open( int $status, string $expected, bool $listed ): void {
		$kit = $this->registered();
		$kit->stackin->will_answer( $status, array() );

		try {
			$kit->panel->handoff_url();
			$this->fail( 'The panel opened.' );
		} catch ( ConnectionError $error ) {
			$this->assertSame( $expected, $error->reason );
		}

		$this->assertSame( $listed, $kit->accounts->get()['listed'] );
	}

	/**
	 * Refusals of the handoff.
	 *
	 * @return array<string, array{0: int, 1: string, 2: bool}>
	 */
	public static function handoffs(): array {
		return array(
			'down'    => array( 503, ConnectionError::UNREACHABLE, true ),
			'refused' => array( 403, ConnectionError::PANEL_REFUSED, true ),
			'gone'    => array( 404, ConnectionError::NOT_LISTED, false ),
		);
	}

	/**
	 * A copy gets its own id and sends nothing; a store that moved keeps its id.
	 */
	public function test_tells_a_copy_from_a_store_that_moved(): void {
		$kit = $this->registered();
		$id  = $kit->accounts->get()['id'];
		ConnectionKit::move_site( 'https://nova.example' );

		$this->assertSame( array(), $kit->panel->sync() );
		$kit->panel->leave();
		$this->assertSame( array(), $kit->stackin->requests() );

		$kit->accounts->adopt_site();
		$this->assertSame( $id, $kit->accounts->get()['id'] );

		ConnectionKit::move_site( 'https://staging.example' );
		$this->assertNotSame( $id, $kit->accounts->get()['id'] );
		$this->assertSame( '', $kit->accounts->get()['webhook_id'] );
	}

	/**
	 * The two locks do not share a name.
	 */
	public function test_does_not_block_the_renewal_of_the_tokens(): void {
		$this->assertNotSame( ( new DatabaseLock() )->name(), ( new DatabaseLock( 0, 'panel' ) )->name() );
	}

	/**
	 * A store already listed, with an endpoint.
	 */
	private function registered(): ConnectionKit {
		$kit = new ConnectionKit();
		$kit->connect();
		$kit->accounts->update( array( 'listed' => true ) );
		$kit->accounts->keep_webhook( 'hook-1', 'secret' );

		return $kit;
	}

	/**
	 * One endpoint of GET /webhooks.
	 *
	 * @param string $id  Id of the endpoint.
	 * @param string $url Address of the endpoint.
	 * @return array<string, mixed>
	 */
	private function endpoint( string $id, string $url = self::URL ): array {
		return array(
			'id'        => $id,
			'url'       => $url,
			'events'    => Panel::EVENTS,
			'is_active' => true,
		);
	}
}
