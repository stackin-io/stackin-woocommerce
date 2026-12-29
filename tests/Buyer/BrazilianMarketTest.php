<?php
/**
 * Fiscal data of a buyer.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests\Buyer;

use Stackin\WooCommerce\Buyer\BrazilianMarket;
use Stackin\WooCommerce\Buyer\BuyerData;
use Stackin\WooCommerce\Buyer\StateRegistration;
use Stackin\WooCommerce\Buyer\TaxId;
use Stackin\WooCommerce\Tests\Support\OrderFactory;
use WC_Order;
use WP_UnitTestCase;

/**
 * Covers BrazilianMarket, TaxId and StateRegistration.
 */
final class BrazilianMarketTest extends WP_UnitTestCase {

	/**
	 * Each combination of fields gives the document of that kind of buyer.
	 *
	 * @dataProvider buyers
	 *
	 * @param array<string, string> $meta     Fields of the order.
	 * @param BuyerData             $expected Expected data.
	 */
	public function test_reads_the_buyer( array $meta, BuyerData $expected ): void {
		$this->assertEquals( $expected, ( new BrazilianMarket() )->read( $this->order( $meta ) ) );
	}

	/**
	 * Fields as Brazilian Market stores them.
	 *
	 * @return array<string, array{0: array<string, string>, 1: BuyerData}>
	 */
	public static function buyers(): array {
		$cnpj    = '11.222.333/0001-81';
		$company = array( '_billing_persontype' => '2' );
		$person  = array( '_billing_persontype' => '1' );

		return array(
			'person'                      => array( $person + array( '_billing_cpf' => '529.982.247-25' ), new BuyerData( '52998224725' ) ),
			'company with registration'   => array(
				$company + array(
					'_billing_cnpj' => $cnpj,
					'_billing_ie'   => '251.040.852',
				),
				new BuyerData( '11222333000181', '251040852', 'Loja Teste LTDA' ),
			),
			'exempt company'              => array(
				$company + array(
					'_billing_cnpj' => $cnpj,
					'_billing_ie'   => 'Isento',
				),
				new BuyerData( '11222333000181', 'ISENTO', 'Loja Teste LTDA' ),
			),
			'company, no registration'    => array( $company + array( '_billing_cnpj' => $cnpj ), new BuyerData( '11222333000181', '', 'Loja Teste LTDA' ) ),
			'invalid registration'        => array(
				$company + array(
					'_billing_cnpj' => $cnpj,
					'_billing_ie'   => 'nao tem',
				),
				new BuyerData( '11222333000181', '', 'Loja Teste LTDA', invalid: array( BuyerData::STATE_REGISTRATION ) ),
			),
			'leftovers of the other kind' => array(
				$person + array(
					'_billing_cpf'  => '529.982.247-25',
					'_billing_cnpj' => $cnpj,
					'_billing_ie'   => '251040852',
				),
				new BuyerData( '52998224725' ),
			),
			'store of persons only'       => array( array( '_billing_cpf' => '52998224725' ), new BuyerData( '52998224725' ) ),
			'store of companies only'     => array( array( '_billing_cnpj' => $cnpj ), new BuyerData( '11222333000181', '', 'Loja Teste LTDA' ) ),
			'invalid document'            => array( $person + array( '_billing_cpf' => '529.982.247-26' ), new BuyerData( invalid: array( BuyerData::TAX_ID ) ) ),
			'no document'                 => array(
				$person + array(
					'_billing_number'        => ' 120 ',
					'_billing_neighborhood'  => 'Centro',
					'_shipping_number'       => 's/n',
					'_shipping_neighborhood' => 'Glória',
				),
				new BuyerData( '', '', '', '120', 'Centro', 's/n', 'Glória' ),
			),
		);
	}

	/**
	 * A neighborhood of one character, such as a dash, counts as absent.
	 */
	public function test_drops_a_neighborhood_of_one_character(): void {
		$order = $this->order( array( '_billing_neighborhood' => '-' ) );
		$buyer = ( new BrazilianMarket() )->read( $order );

		$this->assertInstanceOf( BuyerData::class, $buyer );
		$this->assertSame( '', $buyer->billing_neighborhood );
	}

	/**
	 * An order of another checkout has nothing to read.
	 */
	public function test_tells_an_order_without_its_fields(): void {
		$this->assertNull( ( new BrazilianMarket() )->read( $this->order( array() ) ) );
	}

	/**
	 * Only a CNPJ makes a company.
	 */
	public function test_tells_a_company_from_a_person(): void {
		$this->assertTrue( ( new BuyerData( '11222333000181' ) )->is_company() );
		$this->assertFalse( ( new BuyerData( '52998224725' ) )->is_company() );
		$this->assertFalse( ( new BuyerData() )->is_company() );
	}

	/**
	 * Check digits, also of a CNPJ with letters.
	 */
	public function test_checks_the_documents(): void {
		$this->assertSame( '12ABC34501DE35', TaxId::cnpj( '12.abc.345/01de-35' ) );
		$this->assertSame( '11222333000181', TaxId::cnpj( ' 11.222.333/0001-81 ' ) );

		foreach ( array( '', '12.ABC.345/01DE-36', '11222333000182', '1222333000181', '00000000000000', '11222333000181x', '52998224725' ) as $typed ) {
			$this->assertSame( '', TaxId::cnpj( $typed ), $typed );
		}

		foreach ( array( '', '11111111111', '5299822472', '529982247250', '52998224724', 'abc', '11222333000181' ) as $typed ) {
			$this->assertSame( '', TaxId::cpf( $typed ), $typed );
		}
	}

	/**
	 * Accepted forms of a state registration.
	 */
	public function test_cleans_the_state_registration(): void {
		$this->assertSame( '110042490114', StateRegistration::clean( '110.042.490.114' ) );
		$this->assertSame( 'ISENTO', StateRegistration::clean( ' isenta ' ) );

		foreach ( array( '', '1', '123456789012345', '12A4', '-' ) as $typed ) {
			$this->assertSame( '', StateRegistration::clean( $typed ), $typed );
		}
	}

	/**
	 * An order read again from the storage.
	 *
	 * @param array<string, string> $meta Fields of the order.
	 */
	private function order( array $meta ): WC_Order {
		$order = OrderFactory::order( array( array( OrderFactory::product(), 1 ) ) );
		$order->set_billing_company( 'Loja Teste LTDA' );

		foreach ( $meta as $key => $value ) {
			$order->update_meta_data( $key, $value );
		}

		$order->save();

		$stored = wc_get_order( $order->get_id() );
		$this->assertInstanceOf( WC_Order::class, $stored );

		return $stored;
	}
}
