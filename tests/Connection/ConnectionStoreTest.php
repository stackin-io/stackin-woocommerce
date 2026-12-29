<?php
/**
 * Storage of the connection.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests\Connection;

use Stackin\WooCommerce\Connection\Cipher;
use Stackin\WooCommerce\Connection\Connection;
use Stackin\WooCommerce\Connection\ConnectionStore;
use Stackin\WooCommerce\Tests\Support\ConnectionKit;
use WP_UnitTestCase;

/**
 * Covers ConnectionStore, Cipher and Connection.
 */
final class ConnectionStoreTest extends WP_UnitTestCase {

	/**
	 * The database holds no token in clear text, and the store reads the connection back.
	 */
	public function test_keeps_the_tokens_encrypted(): void {
		$kit        = new ConnectionKit();
		$connection = $kit->connect();
		$option     = (string) get_option( ConnectionStore::OPTION );

		$this->assertStringNotContainsString( 'access-1', $option );
		$this->assertStringNotContainsString( 'access-1', (string) base64_decode( $option, true ) );
		$this->assertEquals( $connection, $kit->store->get() );
		$this->assertSame( ConnectionStore::CONNECTED, $kit->store->status() );
	}

	/**
	 * A dump of the connection shows no token.
	 */
	public function test_hides_the_tokens_from_a_dump(): void {
		$dump = print_r( ( new ConnectionKit() )->connect(), true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r

		$this->assertStringNotContainsString( 'access-1', $dump );
		$this->assertStringNotContainsString( 'refresh-1', $dump );
	}

	/**
	 * A dump of an object that holds the storage does not show the API key.
	 */
	public function test_hides_the_api_key_from_a_dump(): void {
		$dump = print_r( new ConnectionKit( 'key-1' ), true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r

		$this->assertStringContainsString( 'ConnectionStore', $dump );
		$this->assertStringNotContainsString( 'key-1', $dump );
	}

	/**
	 * Other salts make the connection unreadable, not a fatal error.
	 */
	public function test_does_not_read_with_other_salts(): void {
		$kit = new ConnectionKit();
		$kit->connect();

		add_filter( 'salt', static fn (): string => 'other-salt' );

		$this->assertNull( $kit->store->get() );
		$this->assertSame( ConnectionStore::UNREADABLE, $kit->store->status() );
	}

	/**
	 * A text that encrypt() did not write is refused.
	 */
	public function test_refuses_a_changed_text(): void {
		$cipher = new Cipher();

		$this->assertNull( $cipher->decrypt( 'not base64!' ) );
		$this->assertNull( $cipher->decrypt( 'c2hvcnQ=' ) );
		$this->assertNull( $cipher->decrypt( base64_encode( str_repeat( 'x', 80 ) ) ) );
	}

	/**
	 * A copy of the site at another address has no connection; another scheme is the same site.
	 */
	public function test_is_not_connected_at_another_address(): void {
		$kit = new ConnectionKit();
		$kit->connect();

		ConnectionKit::move_site( str_replace( 'http://', 'https://', (string) get_option( 'home' ) ) );
		$this->assertSame( ConnectionStore::CONNECTED, $kit->store->status() );

		ConnectionKit::move_site( 'https://staging.example' );
		$this->assertNull( $kit->store->get() );
		$this->assertSame( ConnectionStore::OTHER_SITE, $kit->store->status() );
	}

	/**
	 * The key of wp-config.php wins over the tokens, and a changed key asks for a new connection.
	 */
	public function test_the_constant_overrides_the_tokens(): void {
		( new ConnectionKit() )->connect();

		$with_key = new ConnectionStore( new Cipher(), 'key-1' );
		$this->assertNull( $with_key->get() );
		$this->assertSame( ConnectionStore::OTHER_KEY, $with_key->status() );

		$with_key->save( new Connection( ConnectionKit::COMPANY_ID, 'Loja', '11222333000181', 'homologation', key_fingerprint: $with_key->key_fingerprint(), site: Connection::current_site() ) );
		$this->assertSame( ConnectionStore::CONNECTED, $with_key->status() );
		$this->assertSame( ConnectionStore::OTHER_KEY, ( new ConnectionStore( new Cipher(), 'key-2' ) )->status() );
		$this->assertSame( ConnectionStore::NONE, ( new ConnectionStore( new Cipher() ) )->status() );
	}
}
