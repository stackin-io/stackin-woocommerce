<?php
/**
 * Fake Stackin transport.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests;

use OutOfBoundsException;
use Stackin\WooCommerce\Tests\Support\FakeStackin;
use Stackin\WooCommerce\Vendor\Stackin\Address;
use Stackin\WooCommerce\Vendor\Stackin\Br\Product;
use Stackin\WooCommerce\Vendor\Stackin\DocumentType;
use Stackin\WooCommerce\Vendor\Stackin\Errors\ApiError;
use Stackin\WooCommerce\Vendor\Stackin\Errors\ItemInactiveError;
use Stackin\WooCommerce\Vendor\Stackin\Errors\ItemTaxRequiredError;
use Stackin\WooCommerce\Vendor\Stackin\Errors\RateLimitedError;
use Stackin\WooCommerce\Vendor\Stackin\Invoice;
use WP_UnitTestCase;

/**
 * Covers FakeStackin and the kept API answers.
 */
final class FakeStackinTest extends WP_UnitTestCase {

	/**
	 * The SDK reads the queued answer and its request is recorded.
	 */
	public function test_answers_the_sdk_and_records_the_request(): void {
		$stackin = ( new FakeStackin() )->will_answer(
			200,
			array(
				'environment' => 'homologation',
				'companies'   => array(),
			)
		);
		$client  = $stackin->attach( new Invoice( 'test-token' ) );

		$this->assertSame( 'homologation', $client->companies()['environment'] );
		$this->assertCount( 1, $stackin->requests() );
		$this->assertSame( '/api/v1/me/companies', $stackin->requests()[0]->getUri()->getPath() );
		$this->assertSame( 'Bearer test-token', $stackin->requests()[0]->getHeaderLine( 'Authorization' ) );
		$this->assertSame( 0, $stackin->pending() );
	}

	/**
	 * An issuance that names catalog items goes out with its key and reads the authorized invoice.
	 */
	public function test_replays_an_issued_invoice(): void {
		$stackin = ( new FakeStackin() )->will_answer_with( 'invoice_issued' );
		$client  = $stackin->attach( new Invoice( 'test-token' ) );
		$address = new Address( state: 'SC', street: 'Rua das Flores', number: '1200', neighborhood: 'Centro', city: 'Joinville', zipCode: '89201100' );
		$item    = new Product( description: 'Camiseta', amount: 50.0, itemId: '00000000-0000-4000-8000-0000000000a1' );

		$invoice = $client->issue( DocumentType::NFE, 'Maria Teste', '52998224725', array( $item ), $address, idempotencyKey: 'order-42-1' );

		$this->assertSame( 'authorized', $invoice['status'] );
		$this->assertSame( 44, strlen( $invoice['access_key'] ) );
		$this->assertSame( 'order-42-1', $stackin->requests()[0]->getHeaderLine( 'Idempotency-Key' ) );
	}

	/**
	 * A request without a queued answer fails instead of reaching the network.
	 */
	public function test_refuses_an_unexpected_request(): void {
		$client = ( new FakeStackin() )->attach( new Invoice( 'test-token' ) );

		$this->expectException( OutOfBoundsException::class );
		$client->companies();
	}

	/**
	 * Every kept refusal reaches the plugin as the SDK error it stands for.
	 *
	 * @dataProvider refusals
	 *
	 * @param string                 $fixture  Fixture name.
	 * @param int                    $status   Expected HTTP status.
	 * @param class-string<ApiError> $expected Expected SDK error.
	 */
	public function test_maps_a_refusal_to_the_sdk_error( string $fixture, int $status, string $expected ): void {
		$client = ( new FakeStackin() )->will_answer_with( $fixture )->attach( new Invoice( 'test-token' ) );

		try {
			$client->companies();
		} catch ( ApiError $error ) {
			$this->assertSame( $expected, $error::class );
			$this->assertSame( $status, $error->statusCode );

			return;
		}

		$this->fail( "{$fixture} raised nothing." );
	}

	/**
	 * Kept refusals.
	 *
	 * @return array<string, array{0: string, 1: int, 2: class-string<ApiError>}>
	 */
	public static function refusals(): array {
		return array(
			'key in flight'     => array( 'idempotency_in_flight', 409, ApiError::class ),
			'item without tax'  => array( 'item_tax_required', 422, ItemTaxRequiredError::class ),
			'item inactive'     => array( 'item_inactive', 422, ItemInactiveError::class ),
			'outcome unknown'   => array( 'outcome_unknown', 502, ApiError::class ),
			'too many requests' => array( 'rate_limited', 429, RateLimitedError::class ),
		);
	}

	/**
	 * An unknown outcome names the document to consult.
	 */
	public function test_unknown_outcome_names_the_document(): void {
		$client = ( new FakeStackin() )->will_answer_with( 'outcome_unknown' )->attach( new Invoice( 'test-token' ) );

		try {
			$client->companies();
		} catch ( ApiError $error ) {
			$this->assertSame( 'OUTCOME_UNKNOWN', $error->errorCode );
			$this->assertFalse( $error->retryable );
			$this->assertSame( 44, strlen( (string) $error->documentId ) );

			return;
		}

		$this->fail( 'The refusal raised nothing.' );
	}
}
