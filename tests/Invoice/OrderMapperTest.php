<?php
/**
 * Order to NF-e.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests\Invoice;

use Stackin\WooCommerce\Buyer\BuyerData;
use Stackin\WooCommerce\Invoice\CatalogItem;
use Stackin\WooCommerce\Invoice\HeldOrder;
use Stackin\WooCommerce\Invoice\OrderMapper;
use Stackin\WooCommerce\Invoice\Party;
use Stackin\WooCommerce\Invoice\RecipientAddress;
use Stackin\WooCommerce\Invoice\SaleLine;
use Stackin\WooCommerce\Tests\Support\SaleFactory;
use WP_UnitTestCase;

/**
 * Covers OrderMapper, RecipientAddress, Contact, Text and CatalogItem.
 */
final class OrderMapperTest extends WP_UnitTestCase {

	private const FISCAL_FIELDS = array( 'ncm', 'cfop', 'cest', 'tax', 'br', 'unit', 'barcode' );

	/**
	 * The whole request of a common order.
	 */
	public function test_writes_the_request(): void {
		$body = self::body();

		$this->assertSame(
			array(
				'document_type'      => 'nfe',
				'client_name'        => 'Maria Souza',
				'tax_id'             => '52998224725',
				'items'              => array(
					array(
						'item_id'     => 'item-shirt',
						'description' => 'Camiseta',
						'unit_price'  => '50',
						'product'     => array(
							'quantity'     => 2.0,
							'freight'      => 13.33,
							'discount'     => 6.67,
							'net_weight'   => '0.300',
							'gross_weight' => '0.300',
						),
					),
					array(
						'item_id'     => 'item-cap',
						'description' => 'Boné',
						'unit_price'  => '50',
						'product'     => array(
							'quantity' => 1.0,
							'freight'  => 6.67,
							'discount' => 3.33,
						),
					),
				),
				'recipient_address'  => array(
					'street'       => 'Avenida Atlântica',
					'number'       => '500',
					'neighborhood' => 'Copacabana',
					'city'         => 'Rio de Janeiro',
					'state'        => 'RJ',
					'zip_code'     => '22010000',
				),
				'external_reference' => 'woocommerce:loja:order:42',
				'presence'           => '2',
				'transport'          => array( 'freight_mode' => '0' ),
				'payments'           => array(
					array(
						'method' => '18',
						'amount' => '160.00',
					),
				),
				'client_email'       => 'maria@example.com',
				'client_phone'       => '21999990000',
			),
			$body
		);
	}

	/**
	 * The fiscal codes stay in the catalog, whatever it has.
	 */
	public function test_sends_no_fiscal_field(): void {
		foreach ( self::body()['items'] as $line ) {
			$this->assertSame( array(), array_intersect( self::FISCAL_FIELDS, array_keys( $line + $line['product'] ) ) );
		}
	}

	/**
	 * The series goes only when the store set one.
	 */
	public function test_sends_the_series_of_the_store(): void {
		$body = ( new OrderMapper( RecipientAddress::BILLING, '7' ) )->body( SaleFactory::sale(), SaleFactory::items() );

		$this->assertSame( '7', $body['series'] );
	}

	/**
	 * The price of the unit gives back the price of the line.
	 */
	public function test_keeps_the_price_of_an_uneven_line(): void {
		$line = new SaleLine( 1, 'Camiseta', 3.0, 10000, 10000 );
		$sent = self::body(
			array(
				'lines'    => array( $line ),
				'freight'  => 0,
				'discount' => 0,
				'total'    => 10000,
			)
		)['items'][0];

		$this->assertSame( '33.3333333333', $sent['unit_price'] );
		$this->assertSame( 100.0, round( (float) $sent['unit_price'] * 3, 2 ) );
		$this->assertSame( array( 'quantity' => 3.0 ), $sent['product'] );
	}

	/**
	 * A discount stays in the lines that got it.
	 */
	public function test_keeps_the_discount_in_its_line(): void {
		$items = self::body(
			array(
				'lines' => array( new SaleLine( 1, 'Camiseta', 2.0, 10000, 9000 ), new SaleLine( 2, 'Boné', 1.0, 5000, 5000 ) ),
			)
		)['items'];

		$this->assertSame( 10, (int) $items[0]['product']['discount'] );
		$this->assertArrayNotHasKey( 'discount', $items[1]['product'] );
	}

	/**
	 * Name of the buyer, from the best source the order has.
	 *
	 * @dataProvider names
	 *
	 * @param array<string, mixed> $parts    Parts of the sale.
	 * @param string               $expected Name on the NF-e.
	 */
	public function test_names_the_buyer( array $parts, string $expected ): void {
		$this->assertSame( $expected, self::body( $parts )['client_name'] );
	}

	/**
	 * Sales and the name of their buyer.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: string}>
	 */
	public static function names(): array {
		$nameless = array_merge(
			SaleFactory::BILLING,
			array(
				'first_name' => '',
				'last_name'  => ' ',
			)
		);

		return array(
			'person'              => array( array(), 'Maria Souza' ),
			'company of a CNPJ'   => array( array( 'buyer' => new BuyerData( '11222333000181', '', 'Loja LTDA' ) ), 'Loja LTDA' ),
			'CNPJ with no name'   => array( array( 'buyer' => new BuyerData( '11222333000181' ) ), 'Maria Souza' ),
			'company of the bill' => array( array( 'billing' => new Party( ...array( 'company' => 'Ateliê' ) + $nameless ) ), 'Ateliê' ),
			'long company'        => array( array( 'buyer' => new BuyerData( '11222333000181', '', str_repeat( 'a', 64 ) ) ), str_repeat( 'a', 60 ) ),
			'one letter'          => array( array( 'billing' => new Party( ...array( 'last_name' => 'A' ) + $nameless ) ), 'João Souza' ),
			'recipient'           => array( array( 'billing' => new Party( ...$nameless ) ), 'João Souza' ),
		);
	}

	/**
	 * A doubtful contact is left out.
	 *
	 * @dataProvider contacts
	 *
	 * @param string      $email E-mail of the order.
	 * @param string      $phone Phone of the order.
	 * @param string|null $sent_email E-mail on the request.
	 * @param string|null $sent_phone Phone on the request.
	 */
	public function test_sends_only_a_good_contact( string $email, string $phone, ?string $sent_email, ?string $sent_phone ): void {
		$body = self::body( compact( 'email', 'phone' ) );

		$this->assertSame( $sent_email, $body['client_email'] ?? null );
		$this->assertSame( $sent_phone, $body['client_phone'] ?? null );
	}

	/**
	 * Contacts of an order and what is sent.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string|null, 3: string|null}>
	 */
	public static function contacts(): array {
		return array(
			'good'           => array( ' compras@loja.com.br ', '+55 (11) 4000-1234', 'compras@loja.com.br', '551140001234' ),
			'blank'          => array( '', '', null, null ),
			'malformed'      => array( 'maria@', '1234', null, null ),
			'doubled dot'    => array( 'a..b@x.com', str_repeat( '9', 16 ), null, null ),
			'long label'     => array( 'a@' . str_repeat( 'a', 64 ) . '.com', '-', null, null ),
			'doubled hyphen' => array( 'a@ab--cd.com', '', null, null ),
			'punycode'       => array( 'a@xn--abc.com', '', null, null ),
			'special use'    => array( 'maria@loja.test', '', null, null ),
			'accent'         => array( 'joão@loja.com.br', '', null, null ),
			'long local'     => array( str_repeat( 'a', 65 ) . '@loja.com.br', '', null, null ),
		);
	}

	/**
	 * The store chooses the address, and the state registration goes with it.
	 */
	public function test_uses_the_address_the_store_chose(): void {
		$sale    = SaleFactory::sale( array( 'buyer' => new BuyerData( '11222333000181', 'ISENTO', 'Loja LTDA' ) ) );
		$address = ( new OrderMapper( RecipientAddress::SHIPPING ) )->body( $sale, SaleFactory::items() )['recipient_address'];

		$this->assertSame( 'Rua Augusta', $address['street'] );
		$this->assertSame( '01304001', $address['zip_code'] );
		$this->assertSame( 'ISENTO', $address['state_registration'] );
	}

	/**
	 * What fills the gaps of an address.
	 *
	 * @dataProvider addresses
	 *
	 * @param array<string, string> $billing  Fields that replace the billing address.
	 * @param array<string, string> $shipping Fields that replace the shipping address.
	 * @param array<string, string> $expected Fields on the request.
	 */
	public function test_completes_an_address( array $billing, array $shipping, array $expected ): void {
		$address = self::body( self::parties( $billing, $shipping ) )['recipient_address'];

		foreach ( $expected as $field => $value ) {
			$this->assertSame( $value, $address[ $field ] );
		}
	}

	/**
	 * Addresses of an order and what is sent.
	 *
	 * @return array<string, array{0: array<string, string>, 1: array<string, string>, 2: array<string, string>}>
	 */
	public static function addresses(): array {
		$empty = array_fill_keys( array( 'street', 'number', 'neighborhood', 'city', 'state', 'zip_code', 'country' ), '' );

		return array(
			'no number'          => array( array( 'number' => '' ), array(), array( 'number' => 'S/N' ) ),
			'complement'         => array( array( 'complement' => ' Apto 12 ' ), array( 'complement' => 'Fundos' ), array( 'complement' => 'Apto 12' ) ),
			'no billing address' => array(
				$empty,
				array(),
				array(
					'street'       => 'Rua Augusta',
					'neighborhood' => 'Consolação',
					'state'        => 'SP',
				),
			),
			'CEP of zeros'       => array(
				array(
					'street'   => '',
					'zip_code' => '00000-000',
				),
				array(),
				array( 'street' => 'Rua Augusta' ),
			),
			'same CEP'           => array(
				array( 'neighborhood' => '' ),
				array(
					'zip_code'     => '22010000',
					'neighborhood' => 'Copacabana',
				),
				array(
					'street'       => 'Avenida Atlântica',
					'neighborhood' => 'Copacabana',
				),
			),
		);
	}

	/**
	 * What an address lacks is named, never borrowed from another CEP.
	 *
	 * @dataProvider incomplete_addresses
	 *
	 * @param array<string, string> $billing Fields that replace the billing address.
	 * @param list<string>          $missing Fields the order needs.
	 */
	public function test_names_what_an_address_lacks( array $billing, array $missing ): void {
		$held = self::held( self::parties( $billing, array() ) );

		$this->assertSame( HeldOrder::PENDING_ADDRESS, $held->status );
		$this->assertSame( HeldOrder::ADDRESS_INCOMPLETE, $held->reason );
		$this->assertSame( $missing, $held->details );
	}

	/**
	 * Addresses with gaps.
	 *
	 * @return array<string, array{0: array<string, string>, 1: list<string>}>
	 */
	public static function incomplete_addresses(): array {
		return array(
			'neighborhood'  => array( array( 'neighborhood' => '' ), array( 'neighborhood' ) ),
			'one letter'    => array( array( 'neighborhood' => 'X' ), array( 'neighborhood' ) ),
			'unknown state' => array( array( 'state' => 'XX' ), array( 'state' ) ),
			'short CEP'     => array( array( 'zip_code' => '2201' ), array( 'zip_code' ) ),
			'several'       => array(
				array(
					'city'         => '',
					'neighborhood' => '',
				),
				array( 'neighborhood', 'city' ),
			),
		);
	}

	/**
	 * Who takes the goods there.
	 *
	 * @dataProvider shipping_methods
	 *
	 * @param list<string> $methods Shipping methods.
	 * @param string       $mode    Freight mode.
	 */
	public function test_tells_who_ships( array $methods, string $mode ): void {
		$this->assertSame( $mode, self::body( array( 'shipping_methods' => $methods ) )['transport']['freight_mode'] );
	}

	/**
	 * Shipping methods and freight modes.
	 *
	 * @return array<string, array{0: list<string>, 1: string}>
	 */
	public static function shipping_methods(): array {
		return array(
			'delivered'       => array( array( 'flat_rate' ), '0' ),
			'free shipping'   => array( array( 'free_shipping' ), '0' ),
			'pickup'          => array( array( 'local_pickup' ), '9' ),
			'pickup of block' => array( array( 'pickup_location' ), '9' ),
			'nothing shipped' => array( array(), '9' ),
			'both'            => array( array( 'local_pickup', 'flat_rate' ), '0' ),
		);
	}

	/**
	 * Code of each payment method.
	 *
	 * @dataProvider payments
	 *
	 * @param string      $method      Method of the order.
	 * @param string      $title       Its name.
	 * @param string      $code        Code on the NF-e.
	 * @param string|null $description Description on the NF-e.
	 */
	public function test_tells_how_it_was_paid( string $method, string $title, string $code, ?string $description ): void {
		$payments = self::body(
			array(
				'payment_method' => $method,
				'payment_title'  => $title,
			)
		)['payments'];

		$this->assertCount( 1, $payments );
		$this->assertSame( $code, $payments[0]['method'] );
		$this->assertSame( '160.00', $payments[0]['amount'] );
		$this->assertSame( $description, $payments[0]['description'] ?? null );
	}

	/**
	 * Payment methods and what is sent.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string, 3: string|null}>
	 */
	public static function payments(): array {
		return array(
			'cash'          => array( 'cod', 'Dinheiro', '01', null ),
			'cheque'        => array( 'cheque', 'Cheque', '02', null ),
			'transfer'      => array( 'bacs', 'Transferência', '18', null ),
			'gateway'       => array( 'some_gateway', '  Cartão   de crédito ', '99', 'Cartão de crédito' ),
			'long name'     => array( 'some_gateway', str_repeat( 'a', 80 ), '99', str_repeat( 'a', 60 ) ),
			'no name'       => array( 'some_gateway', '', '99', 'Outros' ),
			'other writing' => array( 'some_gateway', '支付', '99', 'Outros' ),
		);
	}

	/**
	 * A sale in doubt waits for the merchant, with its reason.
	 *
	 * @dataProvider doubts
	 *
	 * @param array<string, mixed> $parts   Parts of the sale.
	 * @param string               $reason  Reason.
	 * @param list<string>         $details What the reason names.
	 */
	public function test_holds_a_sale_in_doubt( array $parts, string $reason, array $details = array() ): void {
		$held = self::held( $parts );

		$this->assertSame( HeldOrder::AWAITING_MANUAL, $held->status );
		$this->assertSame( $reason, $held->reason );
		$this->assertSame( $details, $held->details );
	}

	/**
	 * Sales that an NF-e cannot tell.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: string, 2?: list<string>}>
	 */
	public static function doubts(): array {
		$gift    = array( new SaleLine( 1, 'Camiseta', 2.0, 15000, 14000 ), new SaleLine( 2, 'Brinde', 1.0, 0, 0 ) );
		$raised  = array( new SaleLine( 1, 'Camiseta', 2.0, 15000, 13000 ), new SaleLine( 2, 'Boné', 1.0, 1000, 2000 ) );
		$emoji   = array( new SaleLine( 1, 'Camiseta 🎉', 2.0, 15000, 14000 ) );
		$unnamed = array(
			'first_name' => '',
			'last_name'  => '',
		);

		return array(
			'dollars'         => array( array( 'currency' => 'USD' ), HeldOrder::FOREIGN_CURRENCY ),
			'no line'         => array( array( 'lines' => array() ), HeldOrder::NO_PRODUCTS ),
			'fee'             => array( array( 'has_fees' => true ), HeldOrder::HAS_FEES ),
			'tax'             => array( array( 'tax' => 150 ), HeldOrder::HAS_TAXES ),
			'refund'          => array( array( 'refunded' => 5000 ), HeldOrder::HAS_REFUNDS ),
			'gift'            => array( array( 'lines' => $gift ), HeldOrder::LINE_WITHOUT_PRICE, array( 'Brinde' ) ),
			'nothing to pay'  => array( array( 'total' => 0 ), HeldOrder::NOTHING_TO_PAY ),
			'total'           => array( array( 'total' => 15999 ), HeldOrder::TOTAL_MISMATCH ),
			'raised line'     => array(
				array(
					'lines' => $raised,
					'total' => 17000,
				),
				HeldOrder::TOTAL_MISMATCH,
			),
			'no payment'      => array( array( 'payment_method' => '' ), HeldOrder::PAYMENT_METHOD_MISSING ),
			'abroad'          => array( array( 'billing' => new Party( ...array( 'country' => 'PT' ) + SaleFactory::BILLING ) ), HeldOrder::FOREIGN_BUYER ),
			'no name'         => array( self::parties( $unnamed, $unnamed ), HeldOrder::NAME_MISSING ),
			'name of product' => array( array( 'lines' => $emoji ), HeldOrder::UNSUPPORTED_CHARACTERS, array( 'Camiseta 🎉' ) ),
			'name of buyer'   => array( self::parties( array( 'first_name' => '玛丽' ), array() ), HeldOrder::UNSUPPORTED_CHARACTERS, array( 'name' ) ),
		);
	}

	/**
	 * The merchant may still ask for the NF-e of the whole sale after a refund.
	 */
	public function test_takes_a_refunded_sale_when_asked(): void {
		$body = ( new OrderMapper() )->body( SaleFactory::sale( array( 'refunded' => 5000 ) ), SaleFactory::items(), true );

		$this->assertSame( '160.00', $body['payments'][0]['amount'] );
	}

	/**
	 * A field longer than the NF-e takes is not cut.
	 */
	public function test_waits_for_a_shorter_address(): void {
		$held = self::held( self::parties( array( 'street' => str_repeat( 'a', 61 ) ), array() ) );

		$this->assertSame( HeldOrder::PENDING_ADDRESS, $held->status );
		$this->assertSame( HeldOrder::ADDRESS_TOO_LONG, $held->reason );
		$this->assertSame( array( 'street' ), $held->details );
	}

	/**
	 * The buyer has to be identified.
	 *
	 * @dataProvider buyers
	 *
	 * @param BuyerData $buyer  Fiscal data of the buyer.
	 * @param string    $reason Reason.
	 */
	public function test_waits_for_the_tax_id( BuyerData $buyer, string $reason ): void {
		$held = self::held( array( 'buyer' => $buyer ) );

		$this->assertSame( HeldOrder::PENDING_TAX_ID, $held->status );
		$this->assertSame( $reason, $held->reason );
	}

	/**
	 * Buyers without a usable document.
	 *
	 * @return array<string, array{0: BuyerData, 1: string}>
	 */
	public static function buyers(): array {
		return array(
			'missing'      => array( new BuyerData(), HeldOrder::TAX_ID_MISSING ),
			'invalid'      => array( new BuyerData( invalid: array( BuyerData::TAX_ID ) ), HeldOrder::TAX_ID_INVALID ),
			'registration' => array( new BuyerData( '11222333000181', invalid: array( BuyerData::STATE_REGISTRATION ) ), HeldOrder::STATE_REGISTRATION_INVALID ),
		);
	}

	/**
	 * A product that is not ready at Stackin names itself.
	 *
	 * @dataProvider products
	 *
	 * @param CatalogItem|null $cap    Item of the second product.
	 * @param string           $status Status.
	 * @param string           $reason Reason.
	 * @param string           $detail What the reason names.
	 */
	public function test_waits_for_the_catalog( ?CatalogItem $cap, string $status, string $reason, string $detail ): void {
		$items = array_filter( array( 2 => $cap ) + SaleFactory::items() );

		try {
			( new OrderMapper() )->body( SaleFactory::sale(), $items );
			$this->fail( 'The order was not held.' );
		} catch ( HeldOrder $held ) {
			$this->assertSame( $status, $held->status );
			$this->assertSame( $reason, $held->reason );
			$this->assertSame( array( $detail ), $held->details );
		}
	}

	/**
	 * Items that cannot go on an NF-e.
	 *
	 * @return array<string, array{0: CatalogItem|null, 1: string, 2: string, 3: string}>
	 */
	public static function products(): array {
		return array(
			'not listed' => array( null, HeldOrder::PENDING_FISCAL_MAP, HeldOrder::PRODUCT_NOT_LISTED, 'Boné' ),
			'no codes'   => array( new CatalogItem( 'x', 'product' ), HeldOrder::PENDING_FISCAL_MAP, HeldOrder::PRODUCT_NOT_CLASSIFIED, 'Boné (NCM, CFOP)' ),
			'no CFOP'    => array( new CatalogItem( 'x', 'product', '65050022' ), HeldOrder::PENDING_FISCAL_MAP, HeldOrder::PRODUCT_NOT_CLASSIFIED, 'Boné (CFOP)' ),
			'inactive'   => array( new CatalogItem( 'x', 'product', '65050022', '5102', false ), HeldOrder::PENDING_FISCAL_MAP, HeldOrder::PRODUCT_INACTIVE, 'Boné' ),
			'service'    => array( new CatalogItem( 'x', 'service' ), HeldOrder::AWAITING_MANUAL, HeldOrder::SERVICE_ITEM, 'Boné' ),
		);
	}

	/**
	 * The panel gets each product that waits once, with its item and the codes it lacks, and none of the others.
	 */
	public function test_names_the_products_that_wait(): void {
		$items = array(
			1 => new CatalogItem( 'item-shirt', 'product', '61091000', '5102' ),
			2 => new CatalogItem( 'item-cap', 'product', '65050022', '', true, 'BONE-1', 'Boné azul' ),
			3 => new CatalogItem( 'item-pen', 'product' ),
		);
		$lines = array(
			new SaleLine( 1, 'Camiseta', 1.0, 5000, 5000 ),
			new SaleLine( 2, 'Boné', 1.0, 5000, 5000 ),
			new SaleLine( 2, 'Boné', 1.0, 5000, 4000 ),
			new SaleLine( 3, 'Caneta', 1.0, 1000, 1000, '', 'CAN-1' ),
		);
		$cap   = array(
			'item_id'    => 'item-cap',
			'sku'        => 'BONE-1',
			'name'       => 'Boné azul',
			'order_name' => 'Boné',
			'missing'    => array( 'cfop' ),
		);
		$pen   = array(
			'item_id'    => 'item-pen',
			'sku'        => 'CAN-1',
			'name'       => null,
			'order_name' => 'Caneta',
			'missing'    => array( 'ncm', 'cfop' ),
		);

		$this->assertSame( array( $cap, $pen ), self::pending( $lines, $items ) );

		unset( $items[3] );
		$absent = array_merge(
			$pen,
			array(
				'item_id' => null,
				'missing' => array(),
			)
		);

		$this->assertSame( array( $cap, $absent ), self::pending( $lines, $items ) );
	}

	/**
	 * A deactivated product is no matter of codes, and the panel gets only the text.
	 */
	public function test_names_no_product_to_classify_when_one_is_inactive(): void {
		$items = array(
			1 => new CatalogItem( 'item-shirt', 'product' ),
			2 => new CatalogItem( 'item-cap', 'product', '65050022', '5102', false ),
		);

		$this->assertSame( array(), self::pending( SaleFactory::sale()->lines, $items ) );
	}

	/**
	 * The panel takes up to 100 products, with names of up to 255 characters.
	 */
	public function test_keeps_the_limits_of_the_panel(): void {
		$lines = array_map( static fn ( int $id ): SaleLine => new SaleLine( $id, str_repeat( 'ã', 300 ), 1.0, 1000, 1000 ), range( 1, 101 ) );
		$items = array_map( static fn ( int $id ): CatalogItem => new CatalogItem( "item-{$id}", 'product' ), range( 0, 101 ) );

		$pending = self::pending( $lines, $items );

		$this->assertCount( 100, $pending );
		$this->assertSame( 255, mb_strlen( $pending[0]['order_name'] ) );
	}

	/**
	 * A line whose product was deleted waits for the merchant.
	 */
	public function test_holds_a_deleted_product(): void {
		$held = self::held( array( 'lines' => array( new SaleLine( 0, 'Antigo', 1.0, 15000, 14000 ) ) ) );

		$this->assertSame( HeldOrder::PRODUCT_DELETED, $held->reason );
		$this->assertSame( array( 'Antigo' ), $held->details );
	}

	/**
	 * An item is read as the API sends it.
	 */
	public function test_reads_an_item(): void {
		$item = CatalogItem::from_array(
			array(
				'id'          => 'item-1',
				'kind'        => 'product',
				'ncm'         => null,
				'cfop'        => '5102',
				'is_active'   => false,
				'code'        => 'CAM-1',
				'description' => 'Camiseta',
			)
		);

		$this->assertSame( array( 'CAM-1', 'Camiseta' ), array( $item->code, $item->name ) );
		$this->assertSame( array( 'NCM' ), $item->missing() );
		$this->assertFalse( $item->is_active );
		$this->assertFalse( $item->is_service() );
	}

	/**
	 * Products that a sale of some lines waits for.
	 *
	 * @param list<SaleLine>          $lines Lines.
	 * @param array<int, CatalogItem> $items Catalog item of each product.
	 * @return list<array<string, mixed>>
	 */
	private static function pending( array $lines, array $items ): array {
		$total = array_sum( array_column( $lines, 'total' ) );
		$sale  = SaleFactory::sale(
			array(
				'lines'    => $lines,
				'freight'  => 0,
				'discount' => array_sum( array_column( $lines, 'subtotal' ) ) - $total,
				'total'    => $total,
			)
		);

		try {
			( new OrderMapper() )->body( $sale, $items );
		} catch ( HeldOrder $held ) {
			return $held->pending_items;
		}

		self::fail( 'The order was not held.' );
	}

	/**
	 * Request of a sale.
	 *
	 * @param array<string, mixed> $parts Parts of the sale.
	 * @return array<string, mixed>
	 */
	private static function body( array $parts = array() ): array {
		return ( new OrderMapper() )->body( SaleFactory::sale( $parts ), SaleFactory::items() );
	}

	/**
	 * Why a sale is held.
	 *
	 * @param array<string, mixed> $parts Parts of the sale.
	 */
	private static function held( array $parts ): HeldOrder {
		try {
			self::body( $parts );
		} catch ( HeldOrder $held ) {
			return $held;
		}

		self::fail( 'The order was not held.' );
	}

	/**
	 * Both sides of the order with other fields.
	 *
	 * @param array<string, string> $billing  Fields of the billing side.
	 * @param array<string, string> $shipping Fields of the shipping side.
	 * @return array{billing: Party, shipping: Party}
	 */
	private static function parties( array $billing, array $shipping ): array {
		return array(
			'billing'  => new Party( ...$billing + SaleFactory::BILLING ),
			'shipping' => new Party( ...$shipping + SaleFactory::SHIPPING ),
		);
	}
}
