<?php
/**
 * Webhook deliveries signed the way the Stackin API signs them.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests\Support;

use WP_REST_Request;

/**
 * One delivery: a raw body and its signature. Every with_* method returns a changed copy.
 */
final class SignedWebhook {

	/**
	 * Takes the parts of a delivery; use make() to start from an event.
	 *
	 * @param string $body        Raw body that is sent.
	 * @param string $signature   Value of the Stackin-Signature header.
	 * @param string $delivery_id Value of the Stackin-Delivery-Id header.
	 */
	private function __construct(
		public readonly string $body,
		public readonly string $signature,
		public readonly string $delivery_id
	) {}

	/**
	 * Signs an event with the envelope the API sends.
	 *
	 * @param string               $secret    Secret of the endpoint.
	 * @param string               $event     Event name, such as invoice.authorized.
	 * @param array<string, mixed> $data      Event data.
	 * @param array<string, mixed> $envelope  Envelope fields that replace the defaults.
	 * @param int|null             $timestamp Moment of the signature, now when null.
	 */
	public static function make( string $secret, string $event, array $data, array $envelope = array(), ?int $timestamp = null ): self {
		$body = (string) wp_json_encode(
			array_merge(
				array(
					'event'       => $event,
					'company_id'  => '00000000-0000-4000-8000-000000000001',
					'tax_id'      => '11222333000181',
					'environment' => 'homologation',
					'data'        => $data,
				),
				$envelope
			),
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);

		return new self( $body, self::sign( $secret, $body, $timestamp ?? time() ), wp_generate_uuid4() );
	}

	/**
	 * Header value for a body: the timestamp and the HMAC over both.
	 *
	 * @param string $secret    Secret of the endpoint.
	 * @param string $body      Raw body.
	 * @param int    $timestamp Moment of the signature.
	 */
	public static function sign( string $secret, string $body, int $timestamp ): string {
		$digest = hash_hmac( 'sha256', "{$timestamp}.{$body}", $secret );

		return "t={$timestamp},v1={$digest}";
	}

	/**
	 * The same signature over another body.
	 *
	 * @param string $body Body that was not signed.
	 */
	public function with_body( string $body ): self {
		return new self( $body, $this->signature, $this->delivery_id );
	}

	/**
	 * The same delivery under another id.
	 *
	 * @param string $delivery_id Value of the Stackin-Delivery-Id header.
	 */
	public function with_delivery_id( string $delivery_id ): self {
		return new self( $this->body, $this->signature, $delivery_id );
	}

	/**
	 * The delivery as WordPress hands it to a REST route.
	 *
	 * @param string $route REST route, such as /stackin/v1/webhook.
	 */
	public function request( string $route ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', $route );

		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_header( 'Stackin-Signature', $this->signature );
		$request->set_header( 'Stackin-Delivery-Id', $this->delivery_id );
		$request->set_body( $this->body );

		return $request;
	}
}
