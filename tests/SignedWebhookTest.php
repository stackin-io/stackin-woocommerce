<?php
/**
 * Webhook fixture builder.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests;

use Stackin\WooCommerce\Tests\Support\SignedWebhook;
use WP_UnitTestCase;

/**
 * Covers SignedWebhook.
 */
final class SignedWebhookTest extends WP_UnitTestCase {

	/**
	 * The signature equals the one app/core/webhook_signature.py builds for the same input.
	 */
	public function test_signs_like_the_api(): void {
		$this->assertSame(
			't=1767000000,v1=b9acdbbe8fa08b1f126e3636454ae670b8f1090ea04ff99e0b87d2e6f7cc8f43',
			SignedWebhook::sign( 'test-secret', '{"event":"invoice.authorized","name":"José"}', 1767000000 )
		);
	}

	/**
	 * A delivery reaches a REST route with the raw body and both headers.
	 */
	public function test_builds_the_rest_request(): void {
		$webhook = SignedWebhook::make( 'test-secret', 'invoice.authorized', array( 'invoice_id' => 'inv-1' ), array(), 1767000000 );
		$request = $webhook->request( '/stackin/v1/webhook' );

		$this->assertSame( $webhook->body, $request->get_body() );
		$this->assertSame( SignedWebhook::sign( 'test-secret', $request->get_body(), 1767000000 ), $request->get_header( 'Stackin-Signature' ) );
		$this->assertSame( $webhook->delivery_id, $request->get_header( 'Stackin-Delivery-Id' ) );
		$this->assertSame( array( 'invoice_id' => 'inv-1' ), $request->get_param( 'data' ) );
	}

	/**
	 * A changed body keeps the old signature, which no longer matches.
	 */
	public function test_builds_a_tampered_delivery(): void {
		$webhook  = SignedWebhook::make( 'test-secret', 'invoice.authorized', array( 'invoice_id' => 'inv-1' ), array(), 1767000000 );
		$tampered = $webhook->with_body( str_replace( 'inv-1', 'inv-2', $webhook->body ) );

		$this->assertSame( $webhook->signature, $tampered->signature );
		$this->assertNotSame( SignedWebhook::sign( 'test-secret', $tampered->body, 1767000000 ), $tampered->signature );
	}
}
