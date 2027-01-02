<?php
/**
 * Settings tab.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests\Admin;

use RuntimeException;
use Stackin\WooCommerce\Admin\SettingsTab;
use Stackin\WooCommerce\Checkout\FieldRules;
use Stackin\WooCommerce\Images\ImageError;
use Stackin\WooCommerce\Images\ImageJob;
use Stackin\WooCommerce\Images\ImageState;
use Stackin\WooCommerce\Invoice\Catalog;
use Stackin\WooCommerce\Invoice\IssueSettings;
use Stackin\WooCommerce\Tests\Support\ConnectionKit;
use Stackin\WooCommerce\Tests\Support\OrderFactory;
use WP_UnitTestCase;
use WPDieException;

/**
 * Covers SettingsTab.
 */
final class SettingsTabTest extends WP_UnitTestCase {

	/**
	 * Turns each redirect into an exception that carries its address.
	 */
	public function set_up(): void {
		parent::set_up();

		add_filter(
			'wp_redirect',
			static function ( string $location ): string {
				if ( '' !== $location ) {
					throw new RuntimeException( $location );
				}

				return $location;
			}
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
	}

	/**
	 * Clears the request of the test.
	 */
	public function tear_down(): void {
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	/**
	 * WooCommerce lists the tab and its screen renders without a connection or a request.
	 */
	public function test_offers_the_connection(): void {
		$kit = new ConnectionKit();
		$tab = $this->tab( $kit );

		$this->assertArrayHasKey( 'stackin', $tab->add_tab( array() ) );

		$html = get_echo( array( $tab, 'render' ) );
		$this->assertStringContainsString( 'action=stackin_connect&', html_entity_decode( $html ) );
		$this->assertStringNotContainsString( 'stackin_connect_key', $html );
		$this->assertSame( array(), $kit->oauth->requests );
		$this->assertSame( array(), $kit->stackin->requests() );
	}

	/**
	 * A key in wp-config.php replaces the OAuth button and is never printed.
	 */
	public function test_offers_the_key_of_wp_config(): void {
		$html = get_echo( array( $this->tab( new ConnectionKit( 'key-secret' ) ), 'render' ) );

		$this->assertStringContainsString( 'stackin_connect_key', $html );
		$this->assertStringNotContainsString( 'key-secret', $html );
	}

	/**
	 * A connected store shows its company, environment and readiness, and no token.
	 */
	public function test_shows_the_company(): void {
		$kit = new ConnectionKit();
		$kit->connect();
		$kit->stackin->will_answer( 200, ConnectionKit::readiness() );

		$html = get_echo( array( $this->tab( $kit ), 'render' ) );

		$this->assertStringContainsString( 'Loja Teste LTDA', $html );
		$this->assertStringContainsString( '11.222.333/0001-81', $html );
		$this->assertStringContainsString( 'Homologation', $html );
		$this->assertStringContainsString( 'ready to issue NF-e', $html );
		$this->assertStringContainsString( 'May 10, 2027', $html );
		$this->assertStringNotContainsString( 'tax regime', $html );
		$this->assertStringNotContainsString( 'access-1', $html );
		$this->assertStringNotContainsString( 'refresh-1', $html );
	}

	/**
	 * The button that syncs the images queues them, and the products that failed are listed with the reason.
	 */
	public function test_syncs_the_images(): void {
		$kit = new ConnectionKit();
		$kit->connect();
		$kit->stackin->will_answer( 200, ConnectionKit::readiness() );
		$product = OrderFactory::product( array( 'name' => 'Boné <b>azul</b>' ) );
		$product->update_meta_data(
			Catalog::META,
			array(
				'scope' => ConnectionKit::COMPANY_ID . ':production',
				'id'    => 'item-1',
			)
		);
		( new ImageState( 'item-1' ) )->stop( $product, ImageError::LIMIT );

		$_REQUEST['stackin_nonce'] = wp_create_nonce( SettingsTab::SYNC_IMAGES );

		$this->click_sync_images( $kit );
		$this->assertFalse( as_has_scheduled_action( ImageJob::ALL ) );
		$kit->stackin->will_answer( 200, ConnectionKit::readiness() );
		$this->assertStringNotContainsString( 'Images that were not synced', get_echo( array( $this->tab( $kit ), 'render' ) ) );

		$product->update_meta_data(
			Catalog::META,
			array(
				'scope' => ConnectionKit::COMPANY_ID . ':homologation',
				'id'    => 'item-1',
			)
		);
		$product->save_meta_data();
		$this->click_sync_images( $kit );

		$html = get_echo( array( $this->tab( $kit ), 'render' ) );
		$this->assertTrue( as_has_scheduled_action( ImageJob::ALL ) );
		$this->assertStringContainsString( 'being synced in the background', $html );
		$this->assertStringContainsString( 'action=stackin_sync_images', html_entity_decode( $html ) );
		$this->assertStringContainsString( 'as many images as it takes', $html );
		$this->assertStringNotContainsString( '<b>azul</b>', $html );
	}

	/**
	 * The NF-e blockers and an unsupported tax regime are shown, even when the company can issue NFS-e.
	 */
	public function test_shows_what_blocks_the_company(): void {
		$kit = new ConnectionKit();
		$kit->connect();
		$kit->stackin->will_answer(
			200,
			ConnectionKit::readiness(
				array(
					'by_document_type' => array(
						'nfe' => array(
							'ready'   => false,
							'missing' => array(
								array( 'code' => 'state_registration' ),
								array(
									'code'   => 'address',
									'fields' => array( 'zip_code' ),
								),
							),
						),
					),
					'fix_url'          => 'https://app.stackin.io/company',
					'tax_regime'       => '3',
				)
			)
		);

		$html = get_echo( array( $this->tab( $kit ), 'render' ) );

		$this->assertStringContainsString( 'state registration (IE)', $html );
		$this->assertStringContainsString( 'company address (zip_code)', $html );
		$this->assertStringContainsString( 'https://app.stackin.io/company', $html );
		$this->assertStringContainsString( 'does not support the tax regime', $html );
	}

	/**
	 * A revoked connection asks for a new one, on the tab and in a notice.
	 */
	public function test_asks_to_connect_again_when_revoked(): void {
		$kit = new ConnectionKit();
		$kit->connect( -10 );
		$kit->stackin->will_answer( 400, array( 'detail' => array( 'error' => 'invalid_grant' ) ) );
		$tab = $this->tab( $kit );

		$this->assertStringContainsString( 'it was revoked or it expired', get_echo( array( $tab, 'render' ) ) );
		$this->assertStringContainsString( 'Connect again', get_echo( array( $tab, 'render_lost_notice' ) ) );
	}

	/**
	 * The button leads to the consent page of Stackin.
	 */
	public function test_redirects_to_stackin(): void {
		$kit = new ConnectionKit();
		add_filter( 'admin_url', static fn ( string $url ): string => (string) preg_replace( '#^http://[^/]+#', 'https://loja.example', $url ) );
		$_REQUEST['stackin_nonce'] = wp_create_nonce( SettingsTab::CONNECT );

		$this->assertStringStartsWith( 'https://api.stackin.io/oauth/authorize?', $this->redirect_of( array( $this->tab( $kit ), 'handle_connect' ) ) );
	}

	/**
	 * Connecting also registers the store in the panel, and the tab shows what failed there.
	 */
	public function test_registers_in_the_panel_after_connecting(): void {
		$kit = new ConnectionKit( 'key-secret' );
		$tab = $this->tab( $kit );
		$kit->stackin
			->will_answer( 200, ConnectionKit::companies() )
			->will_answer( 409, array( 'detail' => array( 'code' => 'integration_owned_elsewhere' ) ) )
			->will_answer( 200, ConnectionKit::readiness() );
		$_REQUEST['stackin_nonce'] = wp_create_nonce( SettingsTab::CONNECT_KEY );

		$this->redirect_of( array( $tab, 'handle_connect_key' ) );

		$html = get_echo( array( $tab, 'render' ) );
		$this->assertStringContainsString( 'connected to another Stackin company', $html );
		$this->assertStringContainsString( 'stackin_sync', $html );
		$this->assertStringNotContainsString( 'stackin_open_panel', $html );
	}

	/**
	 * The panel opens with the one-time code.
	 */
	public function test_opens_the_panel(): void {
		$kit = new ConnectionKit();
		$kit->connect();
		$kit->stackin->will_answer( 201, array( 'code' => 'one/time' ) );
		$_REQUEST['stackin_nonce'] = wp_create_nonce( SettingsTab::OPEN_PANEL );

		$this->assertSame(
			'https://app.stackin.io/integrations/connect?code=one%2Ftime',
			$this->redirect_of( array( $this->tab( $kit ), 'handle_open_panel' ) )
		);
	}

	/**
	 * A forged callback goes back to the tab, which says so once.
	 */
	public function test_reports_a_forged_callback(): void {
		$kit  = new ConnectionKit();
		$tab  = $this->tab( $kit );
		$_GET = array(
			'state' => array( 'x' ),
			'iss'   => 'https://api.stackin.io',
			'code'  => 'the-code',
		);

		$this->assertSame( SettingsTab::url(), $this->redirect_of( array( $tab, 'handle_callback' ) ) );
		$this->assertStringContainsString( 'does not belong to a connection you started', get_echo( array( $tab, 'render' ) ) );
		$this->assertStringNotContainsString( 'does not belong', get_echo( array( $tab, 'render' ) ) );
	}

	/**
	 * Every handler refuses a user who cannot manage WooCommerce.
	 *
	 * @dataProvider handlers
	 *
	 * @param string $handler Method of the tab.
	 * @param string $action  Action of the nonce.
	 */
	public function test_refuses_other_users( string $handler, string $action ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );
		$_REQUEST['stackin_nonce'] = wp_create_nonce( $action );

		$this->expectException( WPDieException::class );
		$this->expectExceptionMessage( 'You cannot manage the connection' );
		$this->tab( new ConnectionKit() )->$handler();
	}

	/**
	 * Every button refuses a request without its nonce.
	 *
	 * @dataProvider handlers
	 *
	 * @param string $handler Method of the tab.
	 */
	public function test_refuses_a_request_without_nonce( string $handler ): void {
		if ( 'handle_callback' === $handler ) {
			$this->assertSame( SettingsTab::url(), $this->redirect_of( array( $this->tab( new ConnectionKit() ), $handler ) ) );

			return;
		}

		$this->expectException( WPDieException::class );
		$this->tab( new ConnectionKit() )->$handler();
	}

	/**
	 * The setting of the checkout shows only in a connected store, where it can take effect.
	 */
	public function test_shows_the_checkout_setting_when_connected(): void {
		$kit = new ConnectionKit();
		$tab = $this->tab( $kit );

		$this->assertStringNotContainsString( FieldRules::REQUIRE_OPTION, get_echo( array( $tab, 'render' ) ) );
		$this->assertTrue( $GLOBALS['hide_save_button'] );
		unset( $GLOBALS['hide_save_button'] );

		$kit->connect();
		$kit->stackin->will_answer( 200, ConnectionKit::readiness() );

		$html = get_echo( array( $tab, 'render' ) );
		$this->assertStringContainsString( FieldRules::REQUIRE_OPTION, $html );
		$this->assertStringContainsString( IssueSettings::TRIGGER_OPTION, $html );
		$this->assertLessThan( strpos( $html, 'formaction' ), strpos( $html, 'name="save"' ), 'The Enter key has to save, not to press the first action of the connection.' );
		$this->assertArrayNotHasKey( 'hide_save_button', $GLOBALS );
	}

	/**
	 * The box is saved in a connected store and left alone in a disconnected one.
	 */
	public function test_saves_the_checkout_setting(): void {
		$kit = new ConnectionKit();
		$tab = $this->tab( $kit );

		$_POST = array( 'save' => 'Save changes' );
		$tab->save();
		$this->assertFalse( get_option( FieldRules::REQUIRE_OPTION ) );

		$kit->connect();
		$tab->save();
		$this->assertFalse( FieldRules::requires_tax_id() );
		$this->assertTrue( IssueSettings::is_automatic() );

		$_POST[ FieldRules::REQUIRE_OPTION ]    = '1';
		$_POST[ IssueSettings::TRIGGER_OPTION ] = IssueSettings::MANUAL;
		$_POST[ IssueSettings::SERIES_OPTION ]  = '7';
		$tab->save();
		$this->assertTrue( FieldRules::requires_tax_id() );
		$this->assertFalse( IssueSettings::is_automatic() );
		$this->assertSame( '7', IssueSettings::series() );
	}

	/**
	 * A user who cannot manage the store cannot save the setting.
	 */
	public function test_refuses_to_save_without_the_capability(): void {
		$kit = new ConnectionKit();
		$kit->connect();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->expectException( WPDieException::class );
		$this->tab( $kit )->save();
	}

	/**
	 * Handlers of admin-post.php.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function handlers(): array {
		return array(
			'connect'     => array( 'handle_connect', SettingsTab::CONNECT ),
			'connect key' => array( 'handle_connect_key', SettingsTab::CONNECT_KEY ),
			'disconnect'  => array( 'handle_disconnect', SettingsTab::DISCONNECT ),
			'same store'  => array( 'handle_same_store', SettingsTab::SAME_STORE ),
			'sync'        => array( 'handle_sync', SettingsTab::SYNC ),
			'open panel'  => array( 'handle_open_panel', SettingsTab::OPEN_PANEL ),
			'sync images' => array( 'handle_sync_images', SettingsTab::SYNC_IMAGES ),
			'callback'    => array( 'handle_callback', '' ),
		);
	}

	/**
	 * Clicks the button that syncs the images.
	 *
	 * @param ConnectionKit $kit Connection classes.
	 */
	private function click_sync_images( ConnectionKit $kit ): void {
		try {
			$this->tab( $kit )->handle_sync_images();
		} catch ( RuntimeException $redirect ) {
			$this->assertSame( SettingsTab::url(), $redirect->getMessage() );
		}
	}

	/**
	 * The tab over the fake transports.
	 *
	 * @param ConnectionKit $kit Connection classes.
	 */
	private function tab( ConnectionKit $kit ): SettingsTab {
		return new SettingsTab( $kit->store, $kit->authorization, $kit->api, $kit->panel, $kit->accounts );
	}

	/**
	 * Address a handler redirects to.
	 *
	 * @param callable(): mixed $handler Handler to run.
	 */
	private function redirect_of( callable $handler ): string {
		try {
			$handler();
		} catch ( RuntimeException $redirect ) {
			return $redirect->getMessage();
		}

		return '';
	}
}
