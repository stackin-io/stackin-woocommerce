<?php
/**
 * Issuing of the NF-e of an order.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests\Invoice;

use ActionScheduler;
use ActionScheduler_Store;
use DateTimeImmutable;
use Stackin\WooCommerce\Buyer\OwnFields;
use Stackin\WooCommerce\Connection\Connection;
use Stackin\WooCommerce\Connection\DatabaseLock;
use Stackin\WooCommerce\Invoice\Catalog;
use Stackin\WooCommerce\Invoice\HeldOrder;
use Stackin\WooCommerce\Invoice\InvoiceJob;
use Stackin\WooCommerce\Invoice\InvoiceState;
use Stackin\WooCommerce\Invoice\IssueSettings;
use Stackin\WooCommerce\Invoice\SecondLook;
use Stackin\WooCommerce\Order\OrderReport;
use Stackin\WooCommerce\Order\OrderState;
use Stackin\WooCommerce\Tests\Support\ConnectionKit;
use Stackin\WooCommerce\Tests\Support\FakeStackin;
use Stackin\WooCommerce\Tests\Support\OrderFactory;
use WC_Order;
use WC_Product;
use WP_UnitTestCase;
use wpdb;

/**
 * Covers InvoiceJob, Issuer, InvoiceState, ApiOutcome, Catalog and ReasonText.
 */
final class InvoiceJobTest extends WP_UnitTestCase {

	private const KEY     = '42261211222333000181550010000000421123456789';
	private const INVOICE = '00000000-0000-4000-8000-0000000000b1';

	/**
	 * Connected store.
	 *
	 * @var ConnectionKit
	 */
	private ConnectionKit $kit;

	/**
	 * Product with a classified item.
	 *
	 * @var WC_Product
	 */
	private WC_Product $product;

	/**
	 * Connects a store in Brazil with one classified product.
	 */
	public function set_up(): void {
		parent::set_up();
		update_option( 'woocommerce_currency', 'BRL' );
		update_option( 'woocommerce_weight_unit', 'kg' );

		$this->kit = new ConnectionKit();
		$this->kit->connect();
		$this->kit->accounts->keep_webhook( 'hook-1', 'segredo' );
		$this->product = OrderFactory::product();
		$this->product->update_meta_data(
			Catalog::META,
			array(
				'scope' => ConnectionKit::COMPANY_ID . ':homologation',
				'id'    => 'item-1',
			)
		);
		$this->product->save();
	}

	/**
	 * Paying an order queues its NF-e once, however many hooks tell it.
	 */
	public function test_queues_a_paid_order_once(): void {
		$order = $this->paid();
		$this->assertSame( array( array( $order->get_id() ) ), $this->waiting() );

		$this->finish_jobs();
		$order->update_status( 'completed' );
		$this->assertSame( array(), $this->waiting() );
	}

	/**
	 * An order that is not paid queues nothing.
	 *
	 * @dataProvider unpaid
	 *
	 * @param string $status Status in WooCommerce.
	 */
	public function test_leaves_an_unpaid_order_alone( string $status ): void {
		$order = $this->order();
		$order->update_status( $status );

		$this->assertSame( array(), $this->waiting() );
		$this->kit->invoices->run( $order->get_id() );
		$this->assertSame( array(), $this->kit->stackin->requests() );
	}

	/**
	 * Statuses without a payment.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function unpaid(): array {
		return array(
			'on hold'   => array( 'on-hold' ),
			'failed'    => array( 'failed' ),
			'cancelled' => array( 'cancelled' ),
		);
	}

	/**
	 * A store that does not issue, or is not connected, queues nothing.
	 */
	public function test_queues_nothing_when_turned_off(): void {
		update_option( IssueSettings::TRIGGER_OPTION, IssueSettings::MANUAL );
		$this->paid();
		$this->assertSame( array(), $this->waiting() );

		delete_option( IssueSettings::TRIGGER_OPTION );
		$this->kit->store->clear();
		$this->paid();
		$this->assertSame( array(), $this->waiting() );
	}

	/**
	 * One request issues, and running the job again only reads.
	 */
	public function test_issues_once(): void {
		$order = $this->paid();
		$this->prepare()->stackin->will_answer_with( 'invoice_issued' );

		$this->kit->invoices->run( $order->get_id() );
		$this->kit->invoices->run( $order->get_id() );

		$sent = $this->sent();
		$this->assertCount( 1, $sent );
		$this->assertSame( $this->reference( $order ) . ':1', $sent[0]->getHeaderLine( 'Idempotency-Key' ) );
		$body = json_decode( (string) $sent[0]->getBody(), true );
		$this->assertSame( $this->reference( $order ), $body['external_reference'] );
		$this->assertSame( 'item-1', $body['items'][0]['item_id'] );

		$state = $this->state( $order );
		$this->assertSame( InvoiceState::ISSUING, $state->status );
		$this->assertSame( self::INVOICE, $state->invoice_id );
		$this->assertSame( '', $state->body );
		$this->assertEqualsWithDelta( time() + 1800, $state->next_attempt_at, 5 );
	}

	/**
	 * The status comes from Stackin, never from the answer of the request, and the key is kept.
	 */
	public function test_reads_the_authorization(): void {
		$order = $this->issued();
		$this->kit->stackin->will_answer( 200, $this->rows( $order, 'issued' ) );

		$this->kit->invoices->check( $order->get_id() );

		$state = $this->state( $order );
		$this->assertSame( InvoiceState::AUTHORIZED, $state->status );
		$this->assertSame( self::KEY, $state->access_key );
		$this->assertSame( array(), $this->waiting() );
		$this->assertStringContainsString( self::KEY, $this->notes( $order ) );
		$this->assertStringContainsString( 'without fiscal value', $this->notes( $order ) );

		$this->kit->invoices->run( $order->get_id(), true );
		$this->assertCount( 1, $this->sent() );
	}

	/**
	 * An authorized NF-e that was cancelled at Stackin is cancelled here.
	 */
	public function test_reads_the_cancellation(): void {
		$order = $this->issued();
		$this->kit->stackin->will_answer( 200, $this->rows( $order, 'issued' ) )->will_answer( 200, $this->rows( $order, 'cancelled' ) );

		$this->kit->invoices->check( $order->get_id() );
		$this->kit->invoices->check( $order->get_id() );

		$this->assertSame( InvoiceState::CANCELLED, $this->state( $order )->status );
	}

	/**
	 * When Stackin does not answer a reading, it is tried later and the state stays.
	 */
	public function test_reads_again_later(): void {
		$order = $this->issued();
		$this->kit->stackin->will_answer( 503, array() );

		$this->kit->invoices->check( $order->get_id() );

		$this->assertSame( InvoiceState::ISSUING, $this->state( $order )->status );
		$this->assertTrue( as_has_scheduled_action( InvoiceJob::CHECK, array( $order->get_id(), 2 ), 'stackin' ) );
	}

	/**
	 * An answer that leaves the outcome open repeats the same request with the same key.
	 *
	 * @dataProvider open_outcomes
	 *
	 * @param int|null $status Status of the answer, null without one.
	 */
	public function test_repeats_the_same_request( ?int $status ): void {
		$order = $this->paid();
		$this->prepare();
		null === $status ? $this->kit->stackin->will_not_answer() : $this->kit->stackin->will_answer( $status, array( 'detail' => 'x' ) );
		$this->kit->invoices->run( $order->get_id() );

		$state = $this->state( $order );
		$this->assertSame( InvoiceState::ISSUING, $state->status );
		$this->assertEqualsWithDelta( time() + 900, $state->next_attempt_at, 5 );
		$this->assertStringNotContainsString( 'Maria', (string) wp_json_encode( $order->get_meta( InvoiceState::META ) ) );

		$this->product->set_name( 'Outro nome' );
		$this->product->save();
		$this->due( $order );
		$this->kit->stackin->will_answer( 200, array( 'data' => array() ) )->will_answer_with( 'invoice_issued' );
		$this->kit->invoices->run( $order->get_id() );

		$sent = $this->sent();
		$this->assertCount( 2, $sent );
		$this->assertSame( $sent[0]->getHeaderLine( 'Idempotency-Key' ), $sent[1]->getHeaderLine( 'Idempotency-Key' ) );
		$this->assertSame( (string) $sent[0]->getBody(), (string) $sent[1]->getBody() );
		$this->assertSame( self::INVOICE, $this->state( $order )->invoice_id );
	}

	/**
	 * Answers that do not say whether the NF-e exists.
	 *
	 * @return array<string, array{0: int|null}>
	 */
	public static function open_outcomes(): array {
		return array(
			'timeout'        => array( null ),
			'in flight'      => array( 409 ),
			'too many calls' => array( 429 ),
			'plan limit'     => array( 402 ),
			'transport'      => array( 502 ),
			'paused'         => array( 503 ),
		);
	}

	/**
	 * After six tries without an answer the plugin stops and asks for the support.
	 */
	public function test_stops_after_six_tries(): void {
		$order = $this->paid();
		$this->prepare()->stackin->will_not_answer();
		$this->kit->invoices->run( $order->get_id() );
		$waits = array( $this->state( $order )->next_attempt_at - time() );

		for ( $try = 2; $try <= 6; $try++ ) {
			$this->due( $order );
			$this->kit->stackin->will_answer( 200, array( 'data' => array() ) )->will_not_answer();
			$this->kit->invoices->run( $order->get_id() );
			$waits[] = max( 0, $this->state( $order )->next_attempt_at - time() );
		}

		foreach ( array( 15, 30, 60, 120, 240, 0 ) as $index => $minutes ) {
			$this->assertEqualsWithDelta( $minutes * 60, $waits[ $index ], 10 );
		}

		$this->assertSame( InvoiceState::NEEDS_SUPPORT, $this->state( $order )->status );
		$this->assertStringContainsString( 'support@stackin.io', $this->notes( $order ) );
		$this->assertSame( array(), $this->waiting() );
		$this->assertCount( 6, $this->sent() );

		$report = $this->report( $order );
		$this->assertSame( 'failed', $report['status'] );
		$this->assertSame( 'needs_support', $report['reason_code'] );
	}

	/**
	 * A document that may exist is asked for at the SEFAZ, and never sent again while it may be there.
	 */
	public function test_asks_the_sefaz_about_an_unknown_outcome(): void {
		$order = $this->unknown();
		$this->kit->stackin->will_answer( 200, array( 'data' => array() ) )->will_answer(
			200,
			array(
				'status_code' => '100',
				'protocol'    => '1',
				'cancelled'   => false,
			)
		);

		$this->kit->invoices->run( $order->get_id() );

		$this->assertCount( 1, $this->sent() );
		$this->assertSame( InvoiceState::AUTHORIZED, $this->state( $order )->status );
		$this->assertSame( self::KEY, $this->state( $order )->access_key );
	}

	/**
	 * A document the SEFAZ does not have starts another attempt, with another key.
	 */
	public function test_starts_again_when_the_sefaz_has_nothing(): void {
		$order = $this->unknown();
		$this->kit->stackin->will_answer( 200, array( 'data' => array() ) )->will_answer( 200, array( 'status_code' => '217' ) );
		$this->kit->invoices->run( $order->get_id() );
		$this->assertCount( 1, $this->sent() );
		$this->assertSame( InvoiceState::ISSUING, $this->state( $order )->status, 'The SEFAZ may still be receiving it.' );

		$this->state( $order )->with(
			array(
				'next_attempt_at' => 0,
				'sent_at'         => time() - 3600,
			)
		)->save( $order );
		$this->kit->stackin->will_answer( 200, array( 'data' => array() ) )->will_answer( 200, array( 'status_code' => '217' ) );
		$this->kit->invoices->run( $order->get_id() );
		$this->assertSame( array( array( $order->get_id() ) ), $this->waiting() );

		$this->prepare()->stackin->will_answer_with( 'invoice_issued' );
		$this->kit->invoices->run( $order->get_id() );

		$this->assertSame( $this->reference( $order ) . ':2', $this->keys()[1] );
	}

	/**
	 * An order that was cancelled while the outcome was open is looked up, and not sent again.
	 */
	public function test_does_not_repeat_a_cancelled_order(): void {
		$order = $this->paid();
		$this->prepare()->stackin->will_not_answer();
		$this->kit->invoices->run( $order->get_id() );
		$order = new WC_Order( $order->get_id() );
		$order->update_status( 'cancelled' );
		$this->due( $order );
		$this->kit->stackin->will_answer( 200, array( 'data' => array() ) );

		$this->kit->invoices->run( $order->get_id() );

		$this->assertCount( 1, $this->sent() );
		$this->assertSame( 0, $this->kit->stackin->pending() );
	}

	/**
	 * A refusal ends the attempt with its reason, and only a click issues again.
	 */
	public function test_records_a_rejection(): void {
		$order = $this->paid();
		$this->prepare()->stackin->will_answer(
			422,
			array(
				'detail' => 'SEFAZ rejected',
				'error'  => array(
					'code'       => '539',
					'message'    => 'Rejeição: endereço de Rua das Flores inválido',
					'guidance'   => 'Corrija o cadastro.',
					'invoice_id' => self::INVOICE,
				),
			)
		)->will_answer( 409, array( 'detail' => 'x' ) );
		$this->kit->invoices->run( $order->get_id() );

		$state = $this->state( $order );
		$this->assertSame( array( InvoiceState::REJECTED, 'sefaz_rejected', self::INVOICE, '' ), array( $state->status, $state->reason, $state->invoice_id, $state->body ) );
		$this->assertSame( 'Rejeição: endereço de *** inválido Corrija o cadastro.', $state->message );

		$this->kit->invoices->run( $order->get_id() );
		$this->assertCount( 1, $this->sent() );

		$this->kit->stackin->will_answer( 200, $this->rows( $order, 'rejected' ) );
		$this->prepare( false )->stackin->will_answer_with( 'invoice_issued' );
		$this->kit->invoices->run( $order->get_id(), true );

		$this->assertSame( $this->reference( $order ) . ':2', $this->keys()[1] );
		$this->assertSame( array( self::INVOICE ), $this->state( $order )->past_ids );
	}

	/**
	 * A name with accents stays out of the reason and of the notes, whatever the letter case of the answer.
	 */
	public function test_masks_a_name_with_accents_in_another_case(): void {
		$order = $this->order();
		$order->set_billing_first_name( 'José' );
		$order->set_billing_last_name( 'Conceição' );
		$order->set_billing_address_1( 'Praça (Sé) 1/2' );
		$order->payment_complete( 'test-transaction' );
		$this->prepare()->stackin->will_answer(
			422,
			array(
				'detail' => 'SEFAZ rejected',
				'error'  => array(
					'code'    => '539',
					'message' => 'Rejeição: JOSÉ CONCEIÇÃO, PRAÇA (SÉ) 1/2, cadastro de CONCEIÇÃO inválido',
				),
			)
		);

		$this->kit->invoices->run( $order->get_id() );

		$this->assertSame( 'Rejeição: ***, ***, cadastro de *** inválido', $this->state( $order )->message );

		$notes = implode( ' ', array_column( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' ) );
		$this->assertStringContainsString( 'cadastro de *** inválido', $notes );
		$this->assertStringNotContainsString( 'CONCEIÇÃO', $notes );
	}

	/**
	 * The reason of a rejection is what Stackin explains about it.
	 */
	public function test_explains_a_rejection(): void {
		$order = $this->issued();
		$this->kit->stackin->will_answer( 200, $this->rows( $order, 'rejected' ) )->will_answer(
			200,
			array(
				'id'          => self::INVOICE,
				'status'      => 'known',
				'code'        => '539',
				'message'     => 'Duplicidade de NF-e.',
				'explanation' => 'O destinatário Maria Teste já tem a nota.',
				'steps'       => array( 'Confira o número.', 'Emita de novo.' ),
			)
		);

		$this->kit->invoices->check( $order->get_id() );

		$this->assertStringContainsString( '/invoices/' . self::INVOICE . '/rejection', $this->kit->stackin->requests()[5]->getUri()->getPath() );
		$this->assertSame( '539 Duplicidade de NF-e. O destinatário *** já tem a nota. Confira o número. Emita de novo.', $this->state( $order )->message );
		$report = $this->report( $order );
		$this->assertSame( array( 'rejected', 'sefaz_rejected' ), array( $report['status'], $report['reason_code'] ) );
		$this->assertStringContainsString( 'Emita de novo. To try again', $report['reason_message'] );
	}

	/**
	 * Before issuing again Stackin is asked, and a live NF-e is taken instead.
	 */
	public function test_takes_a_live_invoice(): void {
		$order = $this->paid();
		$this->kit->stackin->will_answer( 200, $this->rows( $order, 'issued' ) );

		$this->kit->invoices->run( $order->get_id(), true );

		$this->assertSame( InvoiceState::AUTHORIZED, $this->state( $order )->status );
		$this->assertSame( array(), $this->sent() );
	}

	/**
	 * Other refusals.
	 *
	 * @dataProvider refusals
	 *
	 * @param int                     $status   Status of the answer.
	 * @param array<array-key, mixed> $body     Answer.
	 * @param string                  $expected Status of the order.
	 * @param string                  $reason   Code of the reason.
	 */
	public function test_records_other_refusals( int $status, array $body, string $expected, string $reason ): void {
		$order = $this->paid();
		$this->prepare()->stackin->will_answer( $status, $body );

		$this->kit->invoices->run( $order->get_id() );

		$state = $this->state( $order );
		$this->assertSame( array( $expected, $reason ), array( $state->status, $state->reason ) );
		$this->assertSame( array(), $this->waiting() );
		$this->assertSame( 'pending_fiscal_map' === $expected, as_has_scheduled_action( SecondLook::HOOK ) );
	}

	/**
	 * Answers that refuse the request.
	 *
	 * @return array<string, array{0: int, 1: array<array-key, mixed>, 2: string, 3: string}>
	 */
	public static function refusals(): array {
		return array(
			'inactive item' => array( 422, FakeStackin::fixture( 'item_inactive' )['body'], 'pending_fiscal_map', 'item_refused' ),
			'item tax'      => array( 422, FakeStackin::fixture( 'item_tax_required' )['body'], 'pending_fiscal_map', 'item_refused' ),
			'cfop'          => array(
				422,
				array(
					'detail' => array(
						'code'    => 'CFOP_INCONSISTENT_WITH_DESTINATION',
						'field'   => 'items[0].cfop',
						'message' => 'x',
					),
				),
				'pending_fiscal_map',
				'cfop_other_destination',
			),
			'reused key'    => array( 422, array( 'detail' => "Idempotency-Key 'x' was already used for a different request body." ), 'failed', 'key_reused' ),
			'bad field'     => array(
				422,
				array(
					'detail' => array(
						array(
							'loc'   => array( 'body', 'tax_id' ),
							'msg'   => 'invalid',
							'input' => '52998224725',
						),
					),
				),
				'failed',
				'request_refused',
			),
			'configuration' => array( 400, array( 'detail' => 'No certificate' ), 'failed', 'request_refused' ),
		);
	}

	/**
	 * The text of a refused field has no value of the buyer.
	 */
	public function test_keeps_the_buyer_out_of_the_reasons(): void {
		$order = $this->paid();
		$this->prepare()->stackin->will_answer( ...array_slice( self::refusals()['bad field'], 0, 2 ) );
		$this->kit->invoices->run( $order->get_id() );

		$this->assertSame( 'body.tax_id: invalid', $this->state( $order )->message );
		$this->assertStringNotContainsString( '52998224725', (string) wp_json_encode( $this->report( $order ) ) );
	}

	/**
	 * A company that cannot issue sends nothing, and the panel gets the page that solves it.
	 *
	 * @dataProvider companies
	 *
	 * @param array<string, mixed> $company Fields of GET /company.
	 * @param string               $reason  Code of the reason.
	 */
	public function test_checks_the_company( array $company, string $reason ): void {
		$order = $this->paid();
		$this->kit->stackin->will_answer( 200, array( 'data' => array() ) )->will_answer( 200, ConnectionKit::readiness( $company ) );

		$this->kit->invoices->run( $order->get_id() );

		$this->assertSame( InvoiceState::FAILED, $this->state( $order )->status );
		$this->assertSame( $reason, $this->state( $order )->reason );
		$this->assertSame( $company['fix_url'] ?? null, $this->report( $order )['fix_url'] );
	}

	/**
	 * Companies that cannot issue.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: string}>
	 */
	public static function companies(): array {
		return array(
			'not ready'  => array(
				array(
					'by_document_type' => array( 'nfe' => array( 'ready' => false ) ),
					'fix_url'          => 'https://app.stackin.io/company',
				),
				HeldOrder::COMPANY_NOT_READY,
			),
			'tax regime' => array( array( 'tax_regime' => '3' ), HeldOrder::TAX_REGIME_UNSUPPORTED ),
		);
	}

	/**
	 * A product without fiscal codes goes to the catalog without any, and holds the order.
	 */
	public function test_lists_a_new_product_and_holds_the_order(): void {
		$product = OrderFactory::product( array( 'sku' => 'CAM-1' ) );
		$order   = $this->paid( $product );
		$none    = array( 'data' => array() );
		$this->kit->stackin
			->will_answer( 200, $none )
			->will_answer( 200, ConnectionKit::readiness() )
			->will_answer( 200, $none )
			->will_answer( 200, $none )
			->will_answer(
				409,
				array(
					'detail' => array(
						'code'    => 'ITEM_EXISTS',
						'message' => 'x',
					),
				)
			)
			->will_answer(
				201,
				$this->item(
					array(
						'ncm'         => null,
						'description' => 'Camiseta do catálogo',
					)
				)
			);

		$this->kit->invoices->run( $order->get_id() );

		$requests = $this->kit->stackin->requests();
		$first    = json_decode( (string) $requests[4]->getBody(), true );
		$second   = json_decode( (string) $requests[5]->getBody(), true );
		$this->assertSame( array( 'CAM-1', null ), array( $first['code'] ?? null, $second['code'] ?? null ) );
		$this->assertSame( 'woocommerce', $second['source'] );
		$this->assertArrayNotHasKey( 'ncm', array_filter( $second ) );
		$this->assertArrayNotHasKey( 'cfop', array_filter( $second ) );

		$report = $this->report( $order );
		$this->assertSame( 'pending_fiscal_map', $report['status'] );
		$this->assertSame( 'https://app.stackin.io/invoices/products', $report['fix_url'] );
		$this->assertStringContainsString( 'Camiseta', $report['reason_message'] );
		$this->assertSame(
			array(
				array(
					'item_id'    => 'item-1',
					'sku'        => 'CAM-1',
					'name'       => 'Camiseta do catálogo',
					'order_name' => 'Camiseta',
					'missing'    => array( 'ncm' ),
				),
			),
			$report['pending_items']
		);
		$this->assertSame( array(), $this->sent() );
	}

	/**
	 * An order held by an earlier version goes to the panel as before, and names its products after the next try. Once they are classified it names none.
	 */
	public function test_names_the_products_of_an_order_already_held(): void {
		$order = $this->paid();
		$kept  = get_object_vars( $this->state( $order )->to( InvoiceState::PENDING_FISCAL_MAP, array( 'reason' => HeldOrder::PRODUCT_NOT_CLASSIFIED ) ) );
		unset( $kept['pending_items'] );
		$order->update_meta_data( InvoiceState::META, $kept + array( 'order_id' => $order->get_id() ) );
		$order->save();
		$this->assertArrayNotHasKey( 'pending_items', $this->report( $order ) );

		$this->kit->stackin
			->will_answer( 200, array( 'data' => array() ) )
			->will_answer( 200, ConnectionKit::readiness() )
			->will_answer( 200, $this->item( array( 'cfop' => null ) ) );
		$this->kit->invoices->run( $order->get_id(), true );
		$this->assertSame( array( array( 'cfop' ) ), array_column( $this->report( $order )['pending_items'], 'missing' ) );

		$order->update_status( 'cancelled' );
		$this->assertArrayNotHasKey( 'pending_items', $this->report( $order ) );

		$order->update_status( 'processing' );
		$this->prepare()->stackin->will_answer_with( 'invoice_issued' );
		$this->kit->invoices->run( $order->get_id(), true );
		$this->assertSame( 'issuing', $this->report( $order )['status'] );
		$this->assertArrayNotHasKey( 'pending_items', $this->report( $order ) );
	}

	/**
	 * What the merchant has to correct in the order links to it.
	 */
	public function test_holds_an_order_without_a_document(): void {
		$order = OrderFactory::paid_order( array( array( $this->product, 1 ) ) );
		$this->prepare();

		$this->kit->invoices->run( $order->get_id() );

		$report = $this->report( $order );
		$this->assertSame( 'pending_tax_id', $report['status'] );
		$this->assertSame( $order->get_edit_order_url(), $report['fix_url'] );
	}

	/**
	 * A click that ends in the same state, or that issues nothing, still reaches the panel, each time with a later moment. The panel waits for that.
	 */
	public function test_reports_a_click_that_changes_nothing(): void {
		$order  = OrderFactory::paid_order( array( array( $this->product, 1 ) ) );
		$report = new OrderReport( $this->kit->store, $this->kit->api, $this->kit->accounts );
		$sent   = array();

		foreach ( array( false, true ) as $is_manual ) {
			$this->finish_jobs( OrderReport::HOOK );
			$this->prepare();
			$this->kit->invoices->run( $order->get_id(), $is_manual );
			$this->assertTrue( as_has_scheduled_action( OrderReport::HOOK, array( $order->get_id() ), 'stackin' ) );

			$this->kit->stackin->will_answer( 200, array() );
			$report->run( $order->get_id() );
			$this->assertSame( 0, $this->kit->stackin->pending() );
			$sent[] = json_decode( (string) array_reverse( $this->kit->stackin->requests() )[0]->getBody(), true );
		}

		$this->assertSame( array( 'pending_tax_id', 'pending_tax_id' ), array_column( $sent, 'status' ) );
		$this->assertGreaterThan( $sent[0]['updated_at'], $sent[1]['updated_at'] );

		( new WC_Order( $order->get_id() ) )->update_status( 'cancelled' );
		$this->finish_jobs( OrderReport::HOOK );
		$this->kit->invoices->run( $order->get_id(), true );

		$this->assertTrue( as_has_scheduled_action( OrderReport::HOOK, array( $order->get_id() ), 'stackin' ) );
	}

	/**
	 * When Stackin is out before anything was sent, the order waits as received and is tried again.
	 */
	public function test_waits_for_stackin_before_sending(): void {
		$order = $this->paid();
		$this->kit->stackin->will_answer( 503, array() );
		$this->kit->invoices->run( $order->get_id() );

		$report = $this->report( $order );
		$this->assertSame( array( 'received', 'stackin_unreachable' ), array( $report['status'], $report['reason_code'] ) );
		$this->assertNotNull( $report['next_attempt_at'] );

		$this->state( $order )->with( array( 'tries' => 5 ) )->save( $order );
		$this->kit->stackin->will_not_answer();
		$this->kit->invoices->run( $order->get_id() );

		$this->assertSame( InvoiceState::FAILED, $this->state( $order )->status );
		$this->assertSame( array(), $this->waiting() );
	}

	/**
	 * While another process works on the order the job waits.
	 */
	public function test_waits_for_another_process(): void {
		$order = $this->paid();
		$this->finish_jobs();
		$other = new wpdb( ...array_map( 'constant', array( 'DB_USER', 'DB_PASSWORD', 'DB_NAME', 'DB_HOST' ) ) );
		$other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', ( new DatabaseLock( 0, "order_{$order->get_id()}" ) )->name() ) );

		$this->kit->invoices->run( $order->get_id() );
		$other->close();

		$this->assertSame( array(), $this->kit->stackin->requests() );
		$this->assertSame( array( array( $order->get_id() ) ), $this->waiting() );
	}

	/**
	 * What was issued with another company or environment is not touched, nor reported to this one.
	 */
	public function test_keeps_the_state_of_another_company(): void {
		$order = $this->paid();
		$order->read_meta_data( true );
		( new InvoiceState( ConnectionKit::COMPANY_ID, Connection::PRODUCTION, $this->reference( $order ), InvoiceState::AUTHORIZED, invoice_id: self::INVOICE ) )->save( $order );

		$this->kit->invoices->run( $order->get_id() );

		$this->assertSame( array(), $this->kit->stackin->requests() );
		$this->assertSame( InvoiceState::AUTHORIZED, $this->state( $order )->status );
	}

	/**
	 * A copy of an order that has an NF-e issues its own.
	 */
	public function test_ignores_the_state_copied_from_another_order(): void {
		$original = $this->issued();
		$original->read_meta_data( true );
		$copy = $this->paid();
		$copy->update_meta_data( InvoiceState::META, $original->get_meta( InvoiceState::META ) );
		$copy->save();
		$this->prepare()->stackin->will_answer_with( 'invoice_issued' );

		$this->kit->invoices->run( $copy->get_id() );

		$this->assertSame( $this->reference( $copy ) . ':1', $this->keys()[1] );
	}

	/**
	 * A job that was queued before the merchant turned the issuing off does nothing.
	 */
	public function test_does_not_issue_after_it_is_turned_off(): void {
		$order = $this->paid();
		update_option( IssueSettings::TRIGGER_OPTION, IssueSettings::MANUAL );

		$this->kit->invoices->run( $order->get_id() );

		$this->assertSame( array(), $this->kit->stackin->requests() );
	}

	/**
	 * A click in a store that changed of company does not issue again what has, or may have, an NF-e with fiscal value.
	 *
	 * @dataProvider kept
	 *
	 * @param string $environment Environment of the NF-e.
	 * @param string $status      Status of the NF-e.
	 * @param bool   $expected    Whether the merchant can ask for another one.
	 */
	public function test_respects_an_invoice_of_another_company( string $environment, string $status, bool $expected ): void {
		$order = $this->paid();
		$order->read_meta_data( true );
		( new InvoiceState( 'outra-empresa', $environment, $this->reference( $order ), $status ) )->save( $order );

		$this->assertSame( $expected, $this->kit->invoices->accepts( $order ) );

		if ( ! $expected ) {
			$this->kit->invoices->run( $order->get_id(), true );
			$this->assertSame( array(), $this->kit->stackin->requests() );
			$this->assertSame( $status, $this->state( $order )->status );
		}
	}

	/**
	 * NF-e of another company.
	 *
	 * @return array<string, array{0: string, 1: string, 2: bool}>
	 */
	public static function kept(): array {
		return array(
			'authorized' => array( Connection::PRODUCTION, InvoiceState::AUTHORIZED, false ),
			'issuing'    => array( Connection::PRODUCTION, InvoiceState::ISSUING, false ),
			'rejected'   => array( Connection::PRODUCTION, InvoiceState::REJECTED, true ),
			'a test'     => array( Connection::HOMOLOGATION, InvoiceState::AUTHORIZED, true ),
		);
	}

	/**
	 * A click on an unpaid order lasts until its NF-e is known, and ends when the order changes.
	 */
	public function test_goes_on_with_what_was_asked_for(): void {
		$order = $this->order();
		$this->kit->stackin->will_not_answer();
		$this->kit->invoices->run( $order->get_id(), true );
		$this->assertSame( InvoiceState::RECEIVED, $this->state( $order )->status );
		$this->assertCount( 1, $this->waiting() );

		$this->prepare()->stackin->will_answer( 429, array( 'detail' => 'x' ) );
		$this->kit->invoices->run( $order->get_id() );
		$this->assertCount( 1, $this->sent() );

		$this->due( $order );
		$this->kit->stackin->will_answer( 200, array( 'data' => array() ) )->will_answer_with( 'invoice_issued' );
		$this->kit->invoices->run( $order->get_id() );
		$this->assertCount( 2, $this->sent() );
	}

	/**
	 * A refund after the click takes the click back.
	 */
	public function test_forgets_a_click_after_a_refund(): void {
		$order = $this->paid();
		update_option( IssueSettings::TRIGGER_OPTION, IssueSettings::MANUAL );
		$this->kit->stackin->will_not_answer();
		$this->kit->invoices->run( $order->get_id(), true );
		wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => '10',
			)
		);

		$this->kit->invoices->run( $order->get_id() );

		$this->assertCount( 1, $this->kit->stackin->requests() );
		$this->assertSame( array(), $this->sent() );
	}

	/**
	 * A refunded order that the merchant asked for repeats an unanswered request.
	 */
	public function test_repeats_a_refunded_order_that_was_asked_for(): void {
		$order = $this->paid();
		( new WC_Order( $order->get_id() ) )->update_status( 'refunded' );
		$this->prepare()->stackin->will_answer( 503, array() );
		$this->kit->invoices->run( $order->get_id(), true );
		$this->due( $order );
		$this->kit->stackin->will_answer( 200, array( 'data' => array() ) )->will_answer_with( 'invoice_issued' );

		$this->kit->invoices->run( $order->get_id() );

		$this->assertCount( 2, $this->sent() );
	}

	/**
	 * An explanation about another NF-e, which names its buyer, stays out.
	 */
	public function test_leaves_out_the_explanation_of_another_invoice(): void {
		$order = $this->issued();
		$this->kit->stackin->will_answer( 200, $this->rows( $order, 'rejected' ) )->will_answer(
			200,
			array(
				'code'        => '539',
				'message'     => 'Duplicidade.',
				'explanation' => 'A nota é de João Outro.',
				'steps'       => array( 'Avance o número.' ),
				'related'     => array( 'client_name' => 'João Outro' ),
			)
		);

		$this->kit->invoices->check( $order->get_id() );

		$this->assertSame( '539 Duplicidade. Avance o número.', $this->state( $order )->message );
	}

	/**
	 * An NF-e in progress whose job was lost is queued again.
	 */
	public function test_recovers_a_lost_job(): void {
		$order = $this->issued();
		InvoiceJob::unschedule();
		$this->assertSame( array(), $this->waiting() );

		$this->kit->invoices->recover();
		$this->kit->invoices->recover();

		$this->assertSame( array( array( $order->get_id() ) ), $this->waiting() );
	}

	/**
	 * A paid order whose first job was lost is queued again.
	 */
	public function test_recovers_a_lost_first_job(): void {
		$order = $this->paid();
		InvoiceJob::unschedule();

		$this->kit->invoices->recover();

		$this->assertSame( array( array( $order->get_id() ) ), $this->waiting() );
	}

	/**
	 * A request that is repeated after the store got another id at Stackin keeps its reference and its key.
	 */
	public function test_keeps_the_reference_when_the_store_id_changes(): void {
		$order     = $this->paid();
		$reference = $this->reference( $order );
		$this->prepare()->stackin->will_not_answer();
		$this->kit->invoices->run( $order->get_id() );
		$this->kit->accounts->update( array( 'id' => 'outra-loja' ) );
		$this->due( $order );
		$this->kit->stackin->will_answer( 200, array( 'data' => array() ) )->will_answer_with( 'invoice_issued' );

		$this->kit->invoices->run( $order->get_id() );

		$this->assertSame( array( "{$reference}:1", "{$reference}:1" ), $this->keys() );
		$this->assertStringContainsString( rawurlencode( $reference ), $this->kit->stackin->requests()[4]->getUri()->getQuery() );
	}

	/**
	 * A plan limit followed by a silence is an unknown outcome, not a refusal.
	 *
	 * @dataProvider last_answers
	 *
	 * @param int|null $last     Status of the last answer, null without one.
	 * @param string   $expected Status of the order.
	 */
	public function test_ends_by_the_last_answer( ?int $last, string $expected ): void {
		$order = $this->paid();
		$this->prepare()->stackin->will_answer( 402, array( 'detail' => 'limit' ) );
		$this->kit->invoices->run( $order->get_id() );
		$this->assertSame( 'plan_limit', $this->state( $order )->reason );

		$this->state( $order )->with(
			array(
				'tries'           => 5,
				'next_attempt_at' => 0,
			)
		)->save( $order );
		$this->kit->stackin->will_answer( 200, array( 'data' => array() ) );
		null === $last ? $this->kit->stackin->will_not_answer() : $this->kit->stackin->will_answer( $last, array( 'detail' => 'limit' ) );
		$this->kit->invoices->run( $order->get_id() );

		$this->assertSame( $expected, $this->state( $order )->status );
	}

	/**
	 * Last answers after a plan limit.
	 *
	 * @return array<string, array{0: int|null, 1: string}>
	 */
	public static function last_answers(): array {
		return array(
			'silence' => array( null, 'needs_support' ),
			'limit'   => array( 402, 'failed' ),
		);
	}

	/**
	 * The panel hears that the NF-e of a cancelled order is still valid.
	 */
	public function test_reports_a_valid_invoice_of_a_cancelled_order(): void {
		$order = $this->issued();
		$this->kit->stackin->will_answer( 200, $this->rows( $order, 'issued' ) );
		$this->kit->invoices->check( $order->get_id() );
		$order = new WC_Order( $order->get_id() );
		$order->update_status( 'cancelled' );

		$report = $this->report( $order );
		$this->assertSame( array( 'authorized', 'invoice_still_valid' ), array( $report['status'], $report['reason_code'] ) );
		$this->assertSame( array( self::INVOICE ), $report['invoice_ids'] );
	}

	/**
	 * Answers what a request needs before it leaves: no invoice, a ready company and a classified item.
	 *
	 * @param bool $looks_up Whether the invoices of the order are asked for, and there are none.
	 */
	private function prepare( bool $looks_up = true ): ConnectionKit {
		if ( $looks_up ) {
			$this->kit->stackin->will_answer( 200, array( 'data' => array() ) );
		}

		$this->kit->stackin->will_answer( 200, ConnectionKit::readiness() )->will_answer( 200, $this->item() );

		return $this->kit;
	}

	/**
	 * Item of the API.
	 *
	 * @param array<string, mixed> $fields Fields that replace the defaults.
	 * @return array<string, mixed>
	 */
	private function item( array $fields = array() ): array {
		return $fields + array(
			'id'        => 'item-1',
			'kind'      => 'product',
			'ncm'       => '61091000',
			'cfop'      => '5102',
			'is_active' => true,
		);
	}

	/**
	 * An unpaid order whose buyer has a CPF.
	 *
	 * @param WC_Product|null $product Product, the classified one when null.
	 */
	private function order( ?WC_Product $product = null ): WC_Order {
		$order = OrderFactory::order( array( array( $product ?? $this->product, 1 ) ) );
		$own   = OwnFields::service();
		$own->persist_field_for_order( OwnFields::TAX_ID, '529.982.247-25', $order, 'other', false );
		$own->persist_field_for_order( OwnFields::NUMBER, '100', $order, 'billing', false );
		$own->persist_field_for_order( OwnFields::NEIGHBORHOOD, 'Centro', $order, 'billing', false );
		$order->save();

		return $order;
	}

	/**
	 * A paid order whose buyer has a CPF.
	 *
	 * @param WC_Product|null $product Product, the classified one when null.
	 */
	private function paid( ?WC_Product $product = null ): WC_Order {
		$order = $this->order( $product );
		$order->payment_complete( 'test-transaction' );

		return $order;
	}

	/**
	 * An order whose request was taken.
	 */
	private function issued(): WC_Order {
		$order = $this->paid();
		$this->prepare()->stackin->will_answer_with( 'invoice_issued' );
		$this->kit->invoices->run( $order->get_id() );

		return $order;
	}

	/**
	 * An order whose document may exist at the SEFAZ, ready for the next try.
	 */
	private function unknown(): WC_Order {
		$order = $this->paid();
		$this->prepare()->stackin->will_answer_with( 'outcome_unknown' );
		$this->kit->invoices->run( $order->get_id() );
		$this->assertSame( self::KEY, $this->state( $order )->document_id );
		$this->due( $order );

		return $order;
	}

	/**
	 * Brings the next try to now.
	 *
	 * @param WC_Order $order Order.
	 */
	private function due( WC_Order $order ): void {
		$this->state( $order )->with( array( 'next_attempt_at' => 0 ) )->save( $order );
	}

	/**
	 * State kept in the order.
	 *
	 * @param WC_Order $order Order.
	 */
	private function state( WC_Order $order ): InvoiceState {
		$order->read_meta_data( true );
		$state = InvoiceState::of( $order );
		$this->assertNotNull( $state );

		return $state;
	}

	/**
	 * What the panel gets about an order.
	 *
	 * @param WC_Order $order Order.
	 * @return array<string, mixed>
	 */
	private function report( WC_Order $order ): array {
		return OrderState::of( $order, new DateTimeImmutable(), $this->state( $order ) );
	}

	/**
	 * Answer of GET /invoices with the NF-e of an order.
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $status Status at Stackin.
	 * @return array<string, mixed>
	 */
	private function rows( WC_Order $order, string $status ): array {
		return array(
			'data' => array(
				array(
					'id'                 => self::INVOICE,
					'access_key'         => self::KEY,
					'status'             => $status,
					'external_reference' => $this->reference( $order ),
				),
			),
		);
	}

	/**
	 * Reference of an order at Stackin.
	 *
	 * @param WC_Order $order Order.
	 */
	private function reference( WC_Order $order ): string {
		return "woocommerce:{$this->kit->accounts->get()['id']}:order:{$order->get_id()}";
	}

	/**
	 * Requests that issue, oldest first.
	 *
	 * @return list<\Stackin\WooCommerce\Vendor\Psr\Http\Message\RequestInterface>
	 */
	private function sent(): array {
		return array_values( array_filter( $this->kit->stackin->requests(), static fn ( $request ): bool => 'POST /api/v1/invoices' === $request->getMethod() . ' ' . $request->getUri()->getPath() ) );
	}

	/**
	 * Keys of the requests that issue, oldest first.
	 *
	 * @return list<string>
	 */
	private function keys(): array {
		return array_map( static fn ( $request ): string => $request->getHeaderLine( 'Idempotency-Key' ), $this->sent() );
	}

	/**
	 * Notes of an order, in one text.
	 *
	 * @param WC_Order $order Order.
	 */
	private function notes( WC_Order $order ): string {
		return implode( "\n", array_column( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' ) );
	}

	/**
	 * Arguments of the jobs that wait to issue.
	 *
	 * @return list<array<array-key, mixed>>
	 */
	private function waiting(): array {
		$jobs = as_get_scheduled_actions(
			array(
				'hook'     => InvoiceJob::HOOK,
				'status'   => ActionScheduler_Store::STATUS_PENDING,
				'per_page' => -1,
			)
		);

		return array_values( array_map( static fn ( $job ): array => $job->get_args(), $jobs ) );
	}

	/**
	 * Marks every waiting job as done.
	 *
	 * @param string $hook Hook of the jobs.
	 */
	private function finish_jobs( string $hook = InvoiceJob::HOOK ): void {
		$jobs = as_get_scheduled_actions(
			array(
				'hook'     => $hook,
				'status'   => ActionScheduler_Store::STATUS_PENDING,
				'per_page' => -1,
			),
			'ids'
		);

		foreach ( $jobs as $id ) {
			ActionScheduler::store()->mark_complete( $id );
		}
	}
}
