<?php
/**
 * Fiscal fields of both checkouts.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests\Checkout;

use Stackin\WooCommerce\Buyer\BuyerData;
use Stackin\WooCommerce\Buyer\OwnFields;
use Stackin\WooCommerce\Checkout\BlockCheckout;
use Stackin\WooCommerce\Checkout\FieldRules;
use Stackin\WooCommerce\Tests\Support\ConnectionKit;
use Stackin\WooCommerce\Tests\Support\OrderFactory;
use WC_Countries;
use WC_Customer;
use WC_Order;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Covers BlockCheckout, ClassicCheckout, FieldRules and OwnFields.
 */
final class CheckoutTest extends WP_UnitTestCase {

	private const FIELDS = array( OwnFields::TAX_ID, OwnFields::TAXPAYER, OwnFields::STATE_REGISTRATION, OwnFields::NUMBER, OwnFields::NEIGHBORHOOD );

	/**
	 * Connects the store and fills the cart of a buyer in Brazil.
	 */
	public function set_up(): void {
		parent::set_up();
		update_option( 'woocommerce_bacs_settings', array( 'enabled' => 'yes' ) );
		update_option( 'woocommerce_enable_guest_checkout', 'yes' );
		WC()->payment_gateways()->init();

		$kit = new ConnectionKit();
		$kit->connect();
		( new BlockCheckout( new FieldRules( $kit->store ) ) )->add_fields();
		WC()->countries = new WC_Countries();

		wc_load_cart();
		WC()->session->set( 'customer', null );
		WC()->customer = new WC_Customer( 0, true );
		WC()->customer->set_billing_country( 'BR' );
		WC()->customer->set_shipping_country( 'BR' );
		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( OrderFactory::product( array( 'virtual' => true ) )->get_id() );
	}

	/**
	 * Removes the fields, which WooCommerce keeps between tests.
	 */
	public function tear_down(): void {
		foreach ( self::FIELDS as $id ) {
			OwnFields::service()->deregister_checkout_field( $id );
		}

		WC()->cart->empty_cart();
		WC()->customer             = new WC_Customer();
		$_POST                     = array();
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
		WC()->countries = new WC_Countries();
	}

	/**
	 * An order of the block checkout keeps the fields, and the reader returns the same data as for the other plugin.
	 */
	public function test_stores_the_fields_of_the_block_checkout(): void {
		$response = $this->place_block_order(
			array(
				OwnFields::TAX_ID             => '11.222.333/0001-81',
				OwnFields::TAXPAYER           => true,
				OwnFields::STATE_REGISTRATION => '251.040.852',
			)
		);

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		$buyer = ( new OwnFields() )->read( $this->stored( $response->get_data()['order_id'] ) );
		$this->assertInstanceOf( BuyerData::class, $buyer );
		$this->assertSame( '11222333000181', $buyer->tax_id );
		$this->assertSame( '251040852', $buyer->state_registration );
		$this->assertSame( 'Loja Teste LTDA', $buyer->company_name );
		$this->assertSame( '120', $buyer->billing_number );
		$this->assertSame( 'Centro', $buyer->billing_neighborhood );
		$this->assertSame( array(), $buyer->invalid );
	}

	/**
	 * The block checkout refuses an order with a field that is missing or not valid.
	 *
	 * @dataProvider refused
	 *
	 * @param array<string, mixed>  $contact Contact fields.
	 * @param array<string, string> $address Fields that replace the address.
	 * @param string                $message Part of the expected message.
	 */
	public function test_refuses_an_incomplete_block_order( array $contact, array $address, string $message ): void {
		$response = $this->place_block_order( $contact, $address );

		$this->assertSame( 400, $response->get_status() );
		$this->assertStringContainsString( $message, (string) wp_json_encode( $response->get_data() ) );
	}

	/**
	 * Orders that cannot be placed.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: array<string, string>, 2: string}>
	 */
	public static function refused(): array {
		$cpf = array( OwnFields::TAX_ID => '529.982.247-25' );

		return array(
			'invalid CPF'                   => array( array( OwnFields::TAX_ID => '529.982.247-26' ), array(), 'The CPF or CNPJ is not valid' ),
			'no document'                   => array( array(), array(), 'Enter your CPF or CNPJ' ),
			'taxpayer without registration' => array( $cpf + array( OwnFields::TAXPAYER => true ), array(), 'Enter the state registration' ),
			'invalid registration'          => array( $cpf + array( OwnFields::STATE_REGISTRATION => 'abc' ), array(), 'Enter the state registration' ),
			'no number'                     => array( $cpf, array( OwnFields::NUMBER => '' ), 'Number is required' ),
			'no neighborhood'               => array( $cpf, array( OwnFields::NEIGHBORHOOD => '' ), 'Neighborhood is required' ),
			'neighborhood of a dash'        => array( $cpf, array( OwnFields::NEIGHBORHOOD => '-' ), 'at least 2 characters' ),
		);
	}

	/**
	 * The merchant can leave the document optional.
	 */
	public function test_accepts_a_block_order_without_document_when_optional(): void {
		update_option( FieldRules::REQUIRE_OPTION, 'no' );

		$this->assertSame( 200, $this->place_block_order( array() )->get_status() );
	}

	/**
	 * A buyer abroad has nothing to fill in.
	 */
	public function test_asks_nothing_of_a_buyer_abroad(): void {
		$abroad   = array(
			'country'               => 'PT',
			'state'                 => '',
			'postcode'              => '1000-001',
			OwnFields::NUMBER       => '',
			OwnFields::NEIGHBORHOOD => '',
		);
		$response = $this->place_block_order( array(), $abroad );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
	}

	/**
	 * What a buyer abroad types in the fields does not stop the order.
	 */
	public function test_checks_nothing_of_a_buyer_abroad(): void {
		$response = $this->place_block_order(
			array(
				OwnFields::TAX_ID             => '123456789',
				OwnFields::STATE_REGISTRATION => 'abc',
			),
			array(
				'country'               => 'PT',
				'state'                 => '',
				'postcode'              => '1000-001',
				OwnFields::NEIGHBORHOOD => '-',
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		[ $errors ] = $this->post_classic_form(
			array(
				'billing_country'              => 'PT',
				'billing_state'                => '',
				'billing_postcode'             => '1000-001',
				'stackin_tax_id'               => '123456789',
				'stackin_state_registration'   => 'abc',
				'stackin_billing_neighborhood' => '-',
			)
		);
		$this->assertSame( array(), $errors->get_error_messages() );
	}

	/**
	 * The script of the classic checkout gets a selector and the rule of Brazil for each field that depends on the country.
	 */
	public function test_follows_the_country_in_the_classic_checkout(): void {
		$params = array(
			'locale'        => wp_json_encode( WC()->countries->get_country_locale() ),
			'locale_fields' => wp_json_encode( WC()->countries->get_country_locale_field_selectors() ),
		);

		$this->assertSame( $params, apply_filters( 'woocommerce_get_script_data', $params, 'wc-checkout' ) );

		$changed   = apply_filters( 'woocommerce_get_script_data', $params, 'wc-address-i18n' );
		$locale    = json_decode( $changed['locale'], true );
		$selectors = json_decode( $changed['locale_fields'], true );

		foreach ( array( 'stackin_tax_id', 'stackin_number', 'stackin_neighborhood' ) as $key ) {
			$this->assertArrayHasKey( $key, $selectors );
			$this->assertTrue( $locale['BR'][ $key ]['required'] );
			$this->assertArrayNotHasKey( $key, $locale['default'] );
		}
	}

	/**
	 * An order of the classic checkout keeps the same fields in the same place, also in the account of the buyer.
	 */
	public function test_stores_the_fields_of_the_classic_checkout(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		wp_set_current_user( $user_id );

		[ $errors, $data ] = $this->post_classic_form( array( 'stackin_tax_id' => '529.982.247-25' ) );
		$this->assertSame( array(), $errors->get_error_messages() );

		$order_id = WC()->checkout()->create_order( $data );
		$this->assertIsInt( $order_id );

		$buyer = ( new OwnFields() )->read( $this->stored( $order_id ) );
		$this->assertInstanceOf( BuyerData::class, $buyer );
		$this->assertSame( '52998224725', $buyer->tax_id );
		$this->assertSame( '120', $buyer->billing_number );
		$this->assertSame( 'Centro', $buyer->billing_neighborhood );

		$customer = new WC_Customer( $user_id );
		do_action( 'woocommerce_checkout_update_customer', $customer, $data );
		$this->assertSame( '52998224725', OwnFields::service()->get_field_from_object( OwnFields::TAX_ID, $customer, 'other' ) );
	}

	/**
	 * An order sent to the billing address repeats its number, and another address has its own.
	 */
	public function test_stores_the_shipping_address_of_the_classic_checkout(): void {
		$data = array(
			'stackin_tax_id'                => '52998224725',
			'stackin_billing_number'        => '120',
			'stackin_billing_neighborhood'  => 'Centro',
			'stackin_shipping_number'       => '7',
			'stackin_shipping_neighborhood' => 'Glória',
			'shipping_address_1'            => 'Rua A',
			'ship_to_different_address'     => false,
		);

		foreach ( array(
			'120' => false,
			'7'   => true,
		) as $number => $is_different ) {
			$order = new WC_Order();
			do_action( 'woocommerce_checkout_create_order', $order, array( 'ship_to_different_address' => $is_different ) + $data );

			$this->assertSame( (string) $number, ( new OwnFields() )->read( $order )?->shipping_number );
		}
	}

	/**
	 * The classic checkout refuses a form with a field that is missing or not valid.
	 *
	 * @dataProvider refused_forms
	 *
	 * @param array<string, string> $fields  Fields that replace the valid ones.
	 * @param string                $message Part of the expected message.
	 */
	public function test_refuses_an_incomplete_classic_form( array $fields, string $message ): void {
		[ $errors ] = $this->post_classic_form( $fields );

		$this->assertCount( 1, $errors->get_error_messages(), implode( ' | ', $errors->get_error_messages() ) );
		$this->assertStringContainsString( $message, $errors->get_error_message() );
	}

	/**
	 * Forms that cannot be sent.
	 *
	 * @return array<string, array{0: array<string, string>, 1: string}>
	 */
	public static function refused_forms(): array {
		$cpf = array( 'stackin_tax_id' => '52998224725' );

		return array(
			'invalid CPF'                   => array( array( 'stackin_tax_id' => '52998224726' ), 'The CPF or CNPJ is not valid' ),
			'no document'                   => array( array(), 'CPF or CNPJ</strong> is a required field' ),
			'taxpayer without registration' => array( $cpf + array( 'stackin_icms_taxpayer' => '1' ), 'Enter the state registration' ),
			'no number'                     => array( $cpf + array( 'stackin_billing_number' => '' ), 'Number</strong> is a required field' ),
			'neighborhood of a dash'        => array( $cpf + array( 'stackin_billing_neighborhood' => '-' ), 'at least 2 characters' ),
		);
	}

	/**
	 * The classic checkout asks nothing of a buyer abroad.
	 */
	public function test_accepts_a_classic_form_from_abroad(): void {
		[ $errors ] = $this->post_classic_form(
			array(
				'billing_country'              => 'PT',
				'billing_state'                => '',
				'billing_postcode'             => '1000-001',
				'stackin_billing_number'       => '',
				'stackin_billing_neighborhood' => '',
			)
		);

		$this->assertSame( array(), $errors->get_error_messages() );
	}

	/**
	 * Without a connection there is no field.
	 */
	public function test_adds_no_field_to_a_store_that_is_not_connected(): void {
		( new ConnectionKit() )->store->clear();

		$this->assertArrayNotHasKey( 'stackin_tax_id', apply_filters( 'woocommerce_checkout_fields', array( 'billing' => array() ) )['billing'] );
	}

	/**
	 * Next to Brazilian Market the classic checkout gets no field, and the block checkout keeps its own. The class stays declared, so the test runs apart.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_adds_no_field_next_to_brazilian_market(): void {
		class_alias( self::class, 'Extra_Checkout_Fields_For_Brazil' );
		$kit = new ConnectionKit();
		$kit->connect();
		$rules = new FieldRules( $kit->store );

		$this->assertFalse( $rules->apply_to_classic() );

		$page = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_content' => '[woocommerce_checkout]',
			)
		);
		update_option( 'woocommerce_checkout_page_id', $page );
		$this->assertFalse( $rules->apply_to_blocks() );
		$this->assertFalse( FieldRules::has_a_checkout() );

		wp_update_post(
			array(
				'ID'           => $page,
				'post_content' => '<!-- wp:woocommerce/checkout --><!-- /wp:woocommerce/checkout -->',
			)
		);
		$this->assertTrue( $rules->apply_to_blocks() );
	}

	/**
	 * Sends the block checkout.
	 *
	 * @param array<string, mixed>  $contact Contact fields.
	 * @param array<string, string> $address Fields that replace the address.
	 */
	private function place_block_order( array $contact, array $address = array() ): WP_REST_Response {
		add_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );
		$GLOBALS['wp_rest_server'] = null;

		$address = array_merge(
			OrderFactory::ADDRESS,
			array(
				'company'               => 'Loja Teste LTDA',
				OwnFields::NUMBER       => '120',
				OwnFields::NEIGHBORHOOD => 'Centro',
			),
			$address
		);
		$request = new WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			(string) wp_json_encode(
				array(
					'billing_address'   => $address,
					'shipping_address'  => array_diff_key( $address, array( 'email' => '' ) ),
					'additional_fields' => (object) $contact,
					'payment_method'    => 'bacs',
				)
			)
		);

		return rest_do_request( $request );
	}

	/**
	 * Posts the classic checkout and validates it as WooCommerce does.
	 *
	 * @param array<string, string> $fields Fields that replace the valid ones.
	 * @return array{0: WP_Error, 1: array<string, mixed>}
	 */
	private function post_classic_form( array $fields ): array {
		$_POST = $fields + array(
			'billing_first_name'           => 'Maria',
			'billing_last_name'            => 'Teste',
			'billing_email'                => 'maria@example.com',
			'billing_phone'                => '4733330000',
			'billing_country'              => 'BR',
			'billing_address_1'            => 'Rua das Flores',
			'billing_city'                 => 'Joinville',
			'billing_state'                => 'SC',
			'billing_postcode'             => '89201-100',
			'stackin_billing_number'       => '120',
			'stackin_billing_neighborhood' => 'Centro',
			'payment_method'               => 'bacs',
			'terms'                        => '1',
		);

		$checkout = new class() extends \WC_Checkout {
			/**
			 * Runs the validation, which WooCommerce keeps protected.
			 *
			 * @param array<string, mixed> $data   Posted fields.
			 * @param WP_Error             $errors Receives what is wrong.
			 */
			public function check( array $data, WP_Error $errors ): void {
				$this->validate_checkout( $data, $errors );
			}
		};

		$errors = new WP_Error();
		$data   = $checkout->get_posted_data();
		$checkout->check( $data, $errors );

		return array( $errors, $data );
	}

	/**
	 * An order read again from the storage.
	 *
	 * @param int $id Id of the order.
	 */
	private function stored( int $id ): WC_Order {
		$order = wc_get_order( $id );
		$this->assertInstanceOf( WC_Order::class, $order );

		return $order;
	}
}
