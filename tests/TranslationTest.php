<?php
/**
 * Portuguese translation bundled in the plugin.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests;

use Stackin\WooCommerce\Admin\OrderActions;
use Stackin\WooCommerce\Invoice\HeldOrder;
use Stackin\WooCommerce\Invoice\InvoiceState;
use Stackin\WooCommerce\Invoice\ReasonText;
use Stackin\WooCommerce\Plugin;
use Stackin\WooCommerce\Tests\Support\ConnectionKit;
use Stackin\WooCommerce\Tests\Support\OrderFactory;
use WP_UnitTestCase;

/**
 * Covers the files of languages/ and how the plugin loads them.
 */
final class TranslationTest extends WP_UnitTestCase {

	private const DOMAIN = 'stackin-nfe-for-woocommerce';

	/**
	 * Puts the site in Brazilian Portuguese and loads the translations of the plugin.
	 */
	public function set_up(): void {
		parent::set_up();
		add_filter( 'locale', array( $this, 'portuguese' ) );
		unload_textdomain( self::DOMAIN, true );
		( new Plugin( dirname( __DIR__ ) . '/stackin-nfe-for-woocommerce.php' ) )->load_translations();
	}

	/**
	 * Gives the other tests their English back.
	 */
	public function tear_down(): void {
		remove_filter( 'locale', array( $this, 'portuguese' ) );
		unload_textdomain( self::DOMAIN, true );
		parent::tear_down();
	}

	/**
	 * Locale of the site under test.
	 */
	public function portuguese(): string {
		return 'pt_BR';
	}

	/**
	 * The text of a reason comes out in Portuguese.
	 */
	public function test_translates_the_reasons(): void {
		$this->assertStringStartsWith( 'O pedido não está em reais.', ReasonText::reason( $this->state( HeldOrder::FOREIGN_CURRENCY ) ) );
		$this->assertTrue( is_textdomain_loaded( self::DOMAIN ) );
		$this->assertStringContainsString( 'O pedido não tem o CPF ou CNPJ do comprador.', ReasonText::reason( $this->state( HeldOrder::TAX_ID_MISSING ) ) );
		$this->assertStringContainsString( 'O pedido não tem forma de pagamento.', ReasonText::reason( $this->state( HeldOrder::PAYMENT_METHOD_MISSING ) ) );
		$this->assertStringContainsString( 'Depois de resolvido, escolha a NF-e nas ações do pedido.', ReasonText::reason( $this->state( HeldOrder::NAME_MISSING ) ) );
	}

	/**
	 * The notes and the names of fields come out in Portuguese.
	 */
	public function test_translates_the_notes(): void {
		$this->assertStringStartsWith( 'NF-e: retida.', ReasonText::note( $this->state() ) );
		$this->assertStringContainsString( 'bairro, CEP', ReasonText::reason( $this->state( HeldOrder::ADDRESS_INCOMPLETE, array( 'neighborhood', 'zip_code' ) ) ) );
	}

	/**
	 * The actions of the order come out in Portuguese.
	 */
	public function test_translates_the_actions_of_the_order(): void {
		$kit = new ConnectionKit();
		$kit->connect();
		$actions = new OrderActions( $kit->invoices );
		$order   = OrderFactory::paid_order( array( array( OrderFactory::product(), 1 ) ) );

		$this->assertSame( 'Emitir NF-e agora', $actions->add_action( array(), $order )[ OrderActions::ACTION ] );
		$this->assertSame( 'Emitir NF-e agora', $actions->add_bulk_action( array() )[ OrderActions::ACTION ] );
	}

	/**
	 * Plural forms follow Portuguese.
	 */
	public function test_translates_the_plural(): void {
		$domain   = get_translations_for_domain( self::DOMAIN );
		$singular = 'The NF-e of %s order was asked for. The result comes in the notes of the order.';
		$plural   = 'The NF-e of %s orders was asked for. The results come in the notes of each order.';
		$one      = $domain->translate_plural( $singular, $plural, 1 );
		$many     = $domain->translate_plural( $singular, $plural, 2 );

		$this->assertStringStartsWith( 'A NF-e de %s pedido', $one );
		$this->assertStringStartsWith( 'As NF-e de %s pedidos', $many );
	}

	/**
	 * A language without a file stays in English.
	 */
	public function test_other_languages_stay_in_english(): void {
		remove_filter( 'locale', array( $this, 'portuguese' ) );
		unload_textdomain( self::DOMAIN, true );

		$this->assertStringStartsWith( 'The order is not in reais.', ReasonText::reason( $this->state( HeldOrder::FOREIGN_CURRENCY ) ) );
	}

	/**
	 * A held order with a reason.
	 *
	 * @param string       $reason  Code of the reason.
	 * @param list<string> $details What the reason names.
	 */
	private function state( string $reason = '', array $details = array() ): InvoiceState {
		return new InvoiceState( 'empresa', 'homologation', 'woocommerce:loja:order:1', InvoiceState::AWAITING_MANUAL, reason: $reason, details: $details );
	}
}
