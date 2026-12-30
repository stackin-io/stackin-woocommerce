<?php
/**
 * Texts about the NF-e of an order.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests\Invoice;

use DateTimeImmutable;
use ReflectionClass;
use ReflectionClassConstant;
use Stackin\WooCommerce\Invoice\ApiOutcome;
use Stackin\WooCommerce\Invoice\HeldOrder;
use Stackin\WooCommerce\Invoice\InvoiceState;
use Stackin\WooCommerce\Invoice\Issuer;
use Stackin\WooCommerce\Invoice\ReasonText;
use Stackin\WooCommerce\Order\OrderState;
use Stackin\WooCommerce\Tests\Support\OrderFactory;
use WP_UnitTestCase;

/**
 * Covers ReasonText and the statuses of OrderState.
 */
final class ReasonTextTest extends WP_UnitTestCase {

	/**
	 * Every reason a class can give has a text.
	 */
	public function test_explains_every_reason(): void {
		$statuses = array( 'AWAITING_MANUAL', 'PENDING_FISCAL_MAP', 'PENDING_TAX_ID', 'PENDING_ADDRESS', 'FAILED' );
		$reasons  = array_diff_key( ( new ReflectionClass( HeldOrder::class ) )->getConstants(), array_flip( $statuses ) );
		$reasons += ( new ReflectionClass( ApiOutcome::class ) )->getConstants( ReflectionClassConstant::IS_PUBLIC );
		$reasons += array( Issuer::UNREACHABLE, Issuer::NOT_ANSWERED, Issuer::DENIED );

		foreach ( $reasons as $reason ) {
			$state = $this->state( InvoiceState::AWAITING_MANUAL, $reason );
			$this->assertNotSame( '', ReasonText::reason( $state ), $reason );
		}
	}

	/**
	 * What is missing is named.
	 *
	 * @dataProvider missing
	 *
	 * @param string       $status   Status of the order.
	 * @param string       $reason   Code of the reason.
	 * @param list<string> $details  What is missing.
	 * @param string       $expected Part of the text.
	 */
	public function test_names_what_is_missing( string $status, string $reason, array $details, string $expected ): void {
		$text = ReasonText::reason( $this->state( $status, $reason, $details ) );

		$this->assertStringContainsString( $expected, $text );
		$this->assertStringContainsString( 'Once it is solved', $text );
	}

	/**
	 * Pending statuses with their details.
	 *
	 * @return array<string, array{0: string, 1: string, 2: list<string>, 3: string}>
	 */
	public static function missing(): array {
		return array(
			'products' => array( InvoiceState::PENDING_FISCAL_MAP, HeldOrder::PRODUCT_NOT_CLASSIFIED, array( 'Camiseta', 'Boné' ), 'Camiseta, Boné' ),
			'document' => array( InvoiceState::PENDING_TAX_ID, HeldOrder::TAX_ID_MISSING, array(), 'no CPF or CNPJ' ),
			'address'  => array( InvoiceState::PENDING_ADDRESS, HeldOrder::ADDRESS_INCOMPLETE, array( 'neighborhood', 'zip_code' ), 'neighborhood, CEP' ),
		);
	}

	/**
	 * Each status reaches the panel as the API takes it.
	 *
	 * @dataProvider statuses
	 *
	 * @param string $status   Status of the NF-e.
	 * @param string $expected Status in the panel.
	 */
	public function test_reports_each_status( string $status, string $expected ): void {
		$order = OrderFactory::paid_order( array( array( OrderFactory::product(), 1 ) ) );

		$this->assertSame( $expected, OrderState::of( $order, new DateTimeImmutable(), $this->state( $status ) )['status'] );
	}

	/**
	 * Statuses of the plugin and of the panel.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function statuses(): array {
		$same = array( 'received', 'awaiting_manual', 'pending_fiscal_map', 'pending_tax_id', 'pending_address', 'issuing', 'authorized', 'rejected', 'failed', 'cancelled' );

		return array_combine( $same, array_map( static fn ( string $status ): array => array( $status, $status ), $same ) ) + array( 'needs_support' => array( 'needs_support', 'failed' ) );
	}

	/**
	 * A state with a reason.
	 *
	 * @param string       $status  Status of the NF-e.
	 * @param string       $reason  Code of the reason.
	 * @param list<string> $details What the reason names.
	 */
	private function state( string $status, string $reason = '', array $details = array() ): InvoiceState {
		return new InvoiceState( 'empresa', 'homologation', 'woocommerce:loja:order:1', $status, reason: $reason, details: $details );
	}
}
