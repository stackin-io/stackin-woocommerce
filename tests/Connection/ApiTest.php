<?php
/**
 * Calls with the credential of the store.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests\Connection;

use RuntimeException;
use Stackin\WooCommerce\Connection\Connection;
use Stackin\WooCommerce\Connection\ConnectionError;
use Stackin\WooCommerce\Connection\ConnectionStore;
use Stackin\WooCommerce\Tests\Support\ConnectionKit;
use Stackin\WooCommerce\Vendor\Stackin\Errors\ApiError;
use Stackin\WooCommerce\Vendor\Stackin\Invoice;
use WP_UnitTestCase;
use wpdb;

/**
 * Covers Api, RenewalLock and DatabaseLock.
 */
final class ApiTest extends WP_UnitTestCase {

	/**
	 * A valid token goes out with the company and is not renewed.
	 */
	public function test_sends_the_token_in_force(): void {
		$kit = new ConnectionKit();
		$kit->connect();
		$kit->stackin->will_answer( 200, ConnectionKit::readiness() );

		$this->readiness( $kit );

		$request = $kit->stackin->requests()[0];
		$this->assertSame( 'Bearer access-1', $request->getHeaderLine( 'Authorization' ) );
		$this->assertSame( ConnectionKit::COMPANY_ID, $request->getHeaderLine( 'X-Stackin-Company' ) );
	}

	/**
	 * An expired token is renewed once, and the new pair is stored before it is used.
	 */
	public function test_stores_the_renewed_pair_before_using_it(): void {
		$kit = new ConnectionKit();
		$kit->connect( -10 );
		$kit->stackin->will_answer( 200, $this->pair( 2 ) )->will_answer( 503, array( 'detail' => 'down' ) );

		try {
			$this->readiness( $kit );
			$this->fail( 'The refusal raised nothing.' );
		} catch ( ApiError $error ) {
			$this->assertSame( 503, $error->statusCode );
		}

		$requests = $kit->stackin->requests();
		$this->assertSame( 'https://api.stackin.io/oauth/token', (string) $requests[0]->getUri() );
		$this->assertSame( 'grant_type=refresh_token&refresh_token=refresh-1&client_id=stackin-client', (string) $requests[0]->getBody() );
		$this->assertSame( 'Bearer access-2', $requests[1]->getHeaderLine( 'Authorization' ) );
		$this->assertSame( 'refresh-2', $kit->store->get()?->refresh_token );
		$this->assertSame( ConnectionKit::COMPANY_ID, $kit->store->get()->company_id );
	}

	/**
	 * When another process renewed first, this one uses the pair it stored instead of spending the old one.
	 */
	public function test_uses_the_pair_another_process_stored(): void {
		$kit = new ConnectionKit();
		$kit->connect( -10 );
		$kit->stackin->will_answer( 200, ConnectionKit::readiness() );

		$stale = get_option( ConnectionStore::OPTION );
		$kit->store->save( new Connection( ConnectionKit::COMPANY_ID, 'Loja', '11222333000181', 'homologation', 'stackin-client', 'access-2', 'refresh-2', time() + 3600, site: Connection::current_site() ) );
		wp_cache_set( ConnectionStore::OPTION, $stale, 'options' );
		$this->assertSame( 'refresh-1', $kit->store->get()?->refresh_token );

		$this->readiness( $kit );

		$this->assertCount( 1, $kit->stackin->requests() );
		$this->assertSame( 'Bearer access-2', $kit->stackin->requests()[0]->getHeaderLine( 'Authorization' ) );
	}

	/**
	 * While another database session holds the lock, no refresh token is spent.
	 */
	public function test_waits_for_the_lock_of_another_process(): void {
		$kit = new ConnectionKit();
		$kit->connect( -10 );

		$other = new wpdb( ...array_map( 'constant', array( 'DB_USER', 'DB_PASSWORD', 'DB_NAME', 'DB_HOST' ) ) );
		$other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $kit->lock->name() ) );

		try {
			$this->readiness( $kit );
			$this->fail( 'The lock was ignored.' );
		} catch ( RuntimeException $error ) {
			$this->assertStringContainsString( 'busy', $error->getMessage() );
			$this->assertSame( array(), $kit->stackin->requests() );
		} finally {
			$other->close();
		}

		$kit->stackin->will_answer( 200, $this->pair( 2 ) )->will_answer( 200, ConnectionKit::readiness() );
		$this->readiness( $kit );
		$this->assertSame( 'refresh-2', $kit->store->get()?->refresh_token );
	}

	/**
	 * A refused renewal ends the connection and removes the tokens.
	 */
	public function test_records_a_revoked_connection(): void {
		$kit = new ConnectionKit();
		$kit->connect();
		$kit->stackin
			->will_answer( 401, array( 'detail' => 'revoked' ) )
			->will_answer( 400, array( 'detail' => array( 'error' => 'invalid_grant' ) ) );

		try {
			$this->readiness( $kit );
			$this->fail( 'The refusal raised nothing.' );
		} catch ( ConnectionError $error ) {
			$this->assertSame( ConnectionError::LOST, $error->reason );
		}

		$this->assertSame( ConnectionStore::REVOKED, $kit->store->status() );
		$this->assertNull( $kit->store->stored() );
	}

	/**
	 * A server that is down, or a refused request, does not end the connection.
	 *
	 * @dataProvider passing_failures
	 *
	 * @param int $expires_in Seconds until the access token expires.
	 * @param int $status     Status of the only answer.
	 */
	public function test_keeps_the_connection_on_other_failures( int $expires_in, int $status ): void {
		$kit = new ConnectionKit();
		$kit->connect( $expires_in );
		$kit->stackin->will_answer( $status, array( 'detail' => 'no' ) )->will_answer( $status, array( 'detail' => 'no' ) );

		try {
			$this->readiness( $kit );
			$this->fail( 'The refusal raised nothing.' );
		} catch ( ApiError $error ) {
			$this->assertSame( $status, $error->statusCode );
		}

		$this->assertSame( 'refresh-1', $kit->store->get()?->refresh_token );
	}

	/**
	 * A renewal without an answer is repeated at once, while Stackin still takes the spent token.
	 */
	public function test_repeats_an_interrupted_renewal(): void {
		$kit = new ConnectionKit();
		$kit->connect( -10 );
		$kit->stackin
			->will_answer( 504, array() )
			->will_answer( 200, $this->pair( 2 ) )
			->will_answer( 200, ConnectionKit::readiness() );

		$this->readiness( $kit );

		$this->assertSame( 'refresh-2', $kit->store->get()?->refresh_token );
		$this->assertSame( 0, $kit->stackin->pending() );
	}

	/**
	 * A pair refused right after its renewal also ends the connection.
	 */
	public function test_records_a_connection_lost_after_a_renewal(): void {
		$kit = new ConnectionKit();
		$kit->connect( -10 );
		$kit->stackin
			->will_answer( 200, $this->pair( 2 ) )
			->will_answer( 401, array( 'detail' => 'revoked' ) )
			->will_answer( 400, array( 'detail' => array( 'error' => 'invalid_grant' ) ) );

		try {
			$this->readiness( $kit );
			$this->fail( 'The refusal raised nothing.' );
		} catch ( ConnectionError $error ) {
			$this->assertSame( ConnectionError::LOST, $error->reason );
		}

		$this->assertSame( ConnectionStore::REVOKED, $kit->store->status() );
	}

	/**
	 * Failures that say nothing about the grant.
	 *
	 * @return array<string, array{0: int, 1: int}>
	 */
	public static function passing_failures(): array {
		return array(
			'renewal while the server is down' => array( -10, 503 ),
			'renewal with too many requests'   => array( -10, 429 ),
			'refused request'                  => array( 3600, 400 ),
		);
	}

	/**
	 * Without a connection nothing is sent.
	 */
	public function test_sends_nothing_before_the_connection(): void {
		$kit = new ConnectionKit();

		try {
			$this->readiness( $kit );
			$this->fail( 'The call was made.' );
		} catch ( ConnectionError $error ) {
			$this->assertSame( ConnectionError::NOT_CONNECTED, $error->reason );
		}

		$this->assertSame( array(), $kit->stackin->requests() );
	}

	/**
	 * Makes one call.
	 *
	 * @param ConnectionKit $kit Connection classes.
	 * @return array<string, mixed>
	 */
	private function readiness( ConnectionKit $kit ): array {
		return $kit->api->call( Invoice::class, static fn ( Invoice $client ): array => $client->readiness() );
	}

	/**
	 * Answer of POST /oauth/token.
	 *
	 * @param int $number Number of the pair.
	 * @return array<string, mixed>
	 */
	private function pair( int $number ): array {
		return array(
			'access_token'  => "access-{$number}",
			'refresh_token' => "refresh-{$number}",
			'expires_in'    => 3600,
		);
	}
}
