<?php
/**
 * Removal of the plugin.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests;

use Stackin\WooCommerce\Checkout\FieldRules;
use Stackin\WooCommerce\Connection\Authorization;
use Stackin\WooCommerce\Connection\ConnectionStore;
use Stackin\WooCommerce\Connection\OAuthServer;
use Stackin\WooCommerce\Images\ImageJob;
use Stackin\WooCommerce\Invoice\IssueSettings;
use Stackin\WooCommerce\Invoice\ProductLink;
use Stackin\WooCommerce\Panel\AccountStore;
use Stackin\WooCommerce\Tests\Support\ConnectionKit;
use Stackin\WooCommerce\Tests\Support\OrderFactory;
use Stackin\WooCommerce\Uninstaller;
use WC_Product_Simple;
use WP_UnitTestCase;

/**
 * Covers Uninstaller.
 */
final class UninstallerTest extends WP_UnitTestCase {

	/**
	 * The grant is revoked and no option stays.
	 */
	public function test_leaves_nothing_behind(): void {
		$kit = new ConnectionKit();
		$kit->connect();
		$kit->accounts->update( array( 'listed' => true ) );
		$kit->accounts->keep_webhook( 'hook-1', 'secret' );
		$kit->stackin->will_answer( 204, array() )->will_answer( 200, array() );
		update_option( Authorization::CLIENT_OPTION, array( 'client_id' => 'stackin-client' ), false );
		update_option( FieldRules::REQUIRE_OPTION, 'no' );
		update_option( IssueSettings::TRIGGER_OPTION, IssueSettings::MANUAL );
		update_option( IssueSettings::ADDRESS_OPTION, 'shipping' );
		update_option( IssueSettings::SERIES_OPTION, '2' );
		update_option( ImageJob::AUTOMATIC_OPTION, 'yes' );

		$product = OrderFactory::product();
		ProductLink::save( $product, 'company:homologation', 'item-1', array(), array() );

		( new Uninstaller( new OAuthServer(), $kit->store, $kit->panel ) )->run();

		$this->assertSame( array(), ProductLink::all( new WC_Product_Simple( $product->get_id() ) ) );
		$this->assertSame( array( array( 'token' => 'refresh-1' ) ), $kit->oauth->sent( '/oauth/revoke' ) );
		$this->assertFalse( get_option( ConnectionStore::OPTION ) );
		$this->assertFalse( get_option( Authorization::CLIENT_OPTION ) );
		$this->assertFalse( get_option( AccountStore::OPTION ) );
		$this->assertFalse( get_option( FieldRules::REQUIRE_OPTION ) );
		$this->assertFalse( get_option( IssueSettings::TRIGGER_OPTION ) );
		$this->assertFalse( get_option( IssueSettings::ADDRESS_OPTION ) );
		$this->assertFalse( get_option( IssueSettings::SERIES_OPTION ) );
		$this->assertFalse( get_option( ImageJob::AUTOMATIC_OPTION ) );
		$this->assertSame( 0, $kit->stackin->pending() );
	}

	/**
	 * Deleting the plugin on a copy does not revoke the connection of the original store.
	 */
	public function test_leaves_the_original_store_connected(): void {
		$kit = new ConnectionKit();
		$kit->connect();
		ConnectionKit::move_site( 'https://staging.example' );

		( new Uninstaller( new OAuthServer(), $kit->store, $kit->panel ) )->run();

		$this->assertSame( array(), $kit->oauth->requests );
		$this->assertFalse( get_option( ConnectionStore::OPTION ) );
	}
}
