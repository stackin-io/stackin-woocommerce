<?php
/**
 * Privacy tools of WordPress.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests\Privacy;

use Stackin\WooCommerce\Buyer\BrazilianMarket;
use Stackin\WooCommerce\Buyer\OwnFields;
use Stackin\WooCommerce\Invoice\InvoiceState;
use Stackin\WooCommerce\Invoice\OrderReader;
use Stackin\WooCommerce\Privacy\PersonalData;
use Stackin\WooCommerce\Tests\Support\OrderFactory;
use WC_Customer;
use WC_Order;
use WP_UnitTestCase;

/**
 * Covers PersonalData.
 */
final class PersonalDataTest extends WP_UnitTestCase {

	private const EMAIL      = 'maria@example.com';
	private const ACCESS_KEY = '35261200000000000000550010000000011000000011';

	/**
	 * Privacy tools under test.
	 *
	 * @var PersonalData
	 */
	private PersonalData $privacy;

	/**
	 * Builds the tools with the sources of the plugin.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->privacy = new PersonalData( new OrderReader( array( new OwnFields(), new BrazilianMarket() ) ) );
	}

	/**
	 * The plugin is in both lists of WordPress, and its eraser runs before the ones of WooCommerce.
	 */
	public function test_is_listed_in_the_tools_of_wordpress(): void {
		$this->assertArrayHasKey( PersonalData::GROUP, apply_filters( 'wp_privacy_personal_data_exporters', array() ) );
		$this->assertSame( PersonalData::GROUP, array_key_first( apply_filters( 'wp_privacy_personal_data_erasers', array( 'woocommerce-customer-data' => array() ) ) ) );
	}

	/**
	 * An export takes ten orders at a time and ends on the last page.
	 */
	public function test_exports_in_pages(): void {
		$ids = array();

		for ( $i = 0; $i < 12; ++$i ) {
			$ids[] = $this->order( self::EMAIL )->get_id();
		}

		$this->order( 'other@example.com' );

		$first  = $this->privacy->export( self::EMAIL, 1 );
		$second = $this->privacy->export( self::EMAIL, 2 );
		$third  = $this->privacy->export( self::EMAIL, 3 );

		$this->assertCount( 10, $first['data'] );
		$this->assertFalse( $first['done'] );
		$this->assertCount( 2, $second['data'] );
		$this->assertTrue( $second['done'] );
		$this->assertSame( array(), $third['data'] );
		$this->assertSame( $ids, array_map( static fn ( array $item ): int => (int) substr( $item['item_id'], strlen( 'stackin-nfe-orders-' ) ), array_merge( $first['data'], $second['data'] ) ) );
	}

	/**
	 * An export gives the number of the order, the NF-e the plugin keeps and the CPF the order carried, and nothing else.
	 */
	public function test_exports_what_the_plugin_keeps(): void {
		$order = $this->order( self::EMAIL );
		$this->keep( $order );
		$order->update_meta_data( '_billing_cpf', '529.982.247-25' );
		$order->save();

		$lines = array_column( $this->privacy->export( self::EMAIL )['data'][0]['data'], 'value', 'name' );

		$this->assertSame(
			array(
				'Order number'    => (string) $order->get_order_number(),
				'CPF or CNPJ'     => '52998224725',
				'NF-e status'     => InvoiceState::AUTHORIZED,
				'NF-e access key' => self::ACCESS_KEY,
			),
			$lines
		);
		$this->assertStringNotContainsString( 'encrypted-request', (string) wp_json_encode( $lines ) );
	}

	/**
	 * An order that the plugin never touched exports only its number.
	 */
	public function test_exports_an_order_without_an_nfe(): void {
		$order = $this->order( self::EMAIL );

		$this->assertSame(
			array(
				array(
					'name'  => 'Order number',
					'value' => (string) $order->get_order_number(),
				),
			),
			$this->privacy->export( self::EMAIL )['data'][0]['data']
		);
	}

	/**
	 * An erasure drops the request and the fields of the checkout, keeps the access key and the status, and says so.
	 */
	public function test_erases_and_retains_the_fiscal_record(): void {
		$order = $this->order( self::EMAIL );
		$this->keep( $order );

		$result = $this->privacy->erase( self::EMAIL );

		$this->assertTrue( $result['items_removed'] );
		$this->assertTrue( $result['items_retained'] );
		$this->assertTrue( $result['done'] );
		$this->assertCount( 1, $result['messages'] );
		$this->assertStringContainsString( (string) $order->get_order_number(), $result['messages'][0] );

		$state = InvoiceState::of( $this->fresh( $order ) );

		$this->assertSame( '', $state?->body );
		$this->assertSame( self::ACCESS_KEY, $state->access_key );
		$this->assertSame( InvoiceState::AUTHORIZED, $state->status );

		foreach ( PersonalData::keys() as $key ) {
			$this->assertSame( '', (string) $this->fresh( $order )->get_meta( $key ) );
		}
	}

	/**
	 * A second erasure finds nothing to remove, and an order without an NF-e retains nothing.
	 */
	public function test_erasure_counts(): void {
		$order = $this->order( self::EMAIL );
		$this->keep( $order );
		$this->privacy->erase( self::EMAIL );

		$again = $this->privacy->erase( self::EMAIL );

		$this->assertFalse( $again['items_removed'] );
		$this->assertTrue( $again['items_retained'] );

		$bare = $this->order( 'bare@example.com' );
		$none = $this->privacy->erase( 'bare@example.com' );

		$this->assertSame( array( false, false, array() ), array( $none['items_removed'], $none['items_retained'], $none['messages'] ) );
		$this->assertSame( 0, $this->privacy->erase_order( $bare ) );
	}

	/**
	 * An erasure takes ten orders at a time.
	 */
	public function test_erases_in_pages(): void {
		for ( $i = 0; $i < 11; ++$i ) {
			$this->keep( $this->order( self::EMAIL ) );
		}

		$first  = $this->privacy->erase( self::EMAIL, 1 );
		$second = $this->privacy->erase( self::EMAIL, 2 );

		$this->assertFalse( $first['done'] );
		$this->assertCount( 10, $first['messages'] );
		$this->assertTrue( $second['done'] );
		$this->assertCount( 1, $second['messages'] );
	}

	/**
	 * An erasure also drops the fields the checkout saved in the account of the buyer.
	 */
	public function test_erases_the_account_of_the_buyer(): void {
		$user_id  = self::factory()->user->create( array( 'user_email' => self::EMAIL ) );
		$customer = new WC_Customer( $user_id );
		OwnFields::service()->persist_field_for_customer( OwnFields::TAX_ID, '52998224725', $customer, 'other' );
		$customer->save();

		$this->assertTrue( $this->privacy->erase( self::EMAIL )['items_removed'] );
		$this->assertSame( '', (string) ( new WC_Customer( $user_id ) )->get_meta( PersonalData::keys()[0] ) );
	}

	/**
	 * The anonymization of an order by WooCommerce drops the same data.
	 */
	public function test_follows_the_anonymization_of_woocommerce(): void {
		$order = $this->order( self::EMAIL );
		$this->keep( $order );

		$this->privacy->register();

		$this->assertNotFalse( has_action( 'woocommerce_privacy_remove_order_personal_data', array( $this->privacy, 'forget_order' ) ) );
		$this->privacy->forget_order( $order );

		$fresh = $this->fresh( $order );
		$state = InvoiceState::of( $fresh );

		$this->assertSame( '', $state?->body );
		$this->assertSame( self::ACCESS_KEY, $state->access_key );
		$this->assertSame( '', (string) $fresh->get_meta( PersonalData::keys()[0] ) );
	}

	/**
	 * The suggested text names what is sent, why, and links the policy of Stackin.
	 */
	public function test_suggests_a_policy_text(): void {
		$text = PersonalData::policy();

		$this->assertStringContainsString( 'href="https://app.stackin.io/privacy"', $text );
		$this->assertStringContainsString( 'href="https://app.stackin.io/terms"', $text );
		$this->assertStringContainsString( 'CPF or CNPJ', $text );
		$this->assertStringContainsString( 'issues the NF-e', $text );
	}

	/**
	 * The order as the database has it.
	 *
	 * @param WC_Order $order Order.
	 */
	private function fresh( WC_Order $order ): WC_Order {
		$fresh = wc_get_order( $order->get_id() );

		$this->assertInstanceOf( WC_Order::class, $fresh );

		return $fresh;
	}

	/**
	 * A paid order of a buyer, with the fields of the checkout.
	 *
	 * @param string $email E-mail of the buyer.
	 */
	private function order( string $email ): WC_Order {
		$order = OrderFactory::paid_order( array( array( OrderFactory::product(), 1 ) ) );
		$order->set_billing_email( $email );
		$order->save();

		return $order;
	}

	/**
	 * Gives an order an authorized NF-e with its request, and the fields of the checkout.
	 *
	 * @param WC_Order $order Order.
	 */
	private function keep( WC_Order $order ): void {
		( new InvoiceState( 'company', 'homologation', 'ref-' . $order->get_id(), InvoiceState::AUTHORIZED, body: 'encrypted-request', invoice_id: 'invoice', access_key: self::ACCESS_KEY ) )->save( $order );

		foreach ( PersonalData::keys() as $key ) {
			$order->update_meta_data( $key, '1' );
		}

		$order->save();
	}
}
