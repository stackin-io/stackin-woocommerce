<?php
/**
 * Daily use of the connection.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests\Connection;

use Stackin\WooCommerce\Connection\KeepAlive;
use Stackin\WooCommerce\Tests\Support\ConnectionKit;
use WP_UnitTestCase;

/**
 * Covers KeepAlive.
 */
final class KeepAliveTest extends WP_UnitTestCase {

	/**
	 * The daily run exists only while the store is connected.
	 */
	public function test_follows_the_connection(): void {
		$kit  = new ConnectionKit();
		$keep = new KeepAlive( $kit->store, $kit->panel );

		$keep->schedule();
		$this->assertFalse( $this->is_scheduled() );

		$kit->connect();
		$keep->schedule();
		$this->assertTrue( $this->is_scheduled() );

		$kit->store->clear();
		$keep->schedule();
		$this->assertFalse( $this->is_scheduled() );
	}

	/**
	 * The run renews an expired pair, and a failure of the panel does not break the schedule.
	 */
	public function test_renews_the_pair(): void {
		$kit = new ConnectionKit();
		$kit->connect( -10 );
		$kit->stackin->will_answer(
			200,
			array(
				'access_token'  => 'access-2',
				'refresh_token' => 'refresh-2',
				'expires_in'    => 3600,
			)
		)->will_answer( 503, array( 'detail' => 'down' ) );

		( new KeepAlive( $kit->store, $kit->panel ) )->run();

		$this->assertSame( 'refresh-2', $kit->store->get()?->refresh_token );
	}

	/**
	 * A new title of the site is sent soon, only by a connected store.
	 */
	public function test_sends_a_new_title(): void {
		$kit = new ConnectionKit();
		update_option( 'blogname', 'Loja Um' );
		$this->assertFalse( $this->is_scheduled() );

		$kit->connect();
		update_option( 'blogname', 'Loja Dois' );
		$this->assertTrue( $this->is_scheduled() );
	}

	/**
	 * Whether the daily run is scheduled.
	 */
	private function is_scheduled(): bool {
		return as_has_scheduled_action( KeepAlive::HOOK, array(), KeepAlive::GROUP );
	}
}
