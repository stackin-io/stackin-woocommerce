<?php
/**
 * Invoice routes of the Stackin API.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Invoice;

use Stackin\WooCommerce\Vendor\Stackin\Client;

defined( 'ABSPATH' ) || exit;

/**
 * Sends a request exactly as it was kept, which the SDK builds again on each call.
 */
final class InvoiceClient extends Client {

	/**
	 * Issues an NF-e.
	 *
	 * @param array<string, mixed> $body Whole request.
	 * @param string               $key  Key that keeps a repeated request from issuing twice.
	 * @return array<array-key, mixed>
	 */
	public function issue( #[\SensitiveParameter] array $body, string $key ): array {
		return $this->request( 'POST', '/invoices', $body, idempotencyKey: $key );
	}

	/**
	 * NF-e issued with a reference, newest first.
	 *
	 * @param string $reference Reference of the order.
	 * @return list<array<array-key, mixed>>
	 */
	public function by_reference( string $reference ): array {
		$page = $this->request(
			'GET',
			'/invoices',
			query: array(
				'document_type'      => 'nfe',
				'external_reference' => $reference,
				'fields'             => 'summary',
			)
		);
		$rows = is_array( $page['data'] ?? null ) ? $page['data'] : array();

		return array_values( array_filter( $rows, static fn ( mixed $row ): bool => is_array( $row ) && ( $row['external_reference'] ?? null ) === $reference ) );
	}

	/**
	 * What the SEFAZ has about an NF-e.
	 *
	 * @param string $access_key Access key.
	 * @return array<array-key, mixed>
	 */
	public function consult( string $access_key ): array {
		return $this->request( 'GET', '/invoices/' . rawurlencode( $access_key ), query: array( 'document_type' => 'nfe' ) );
	}
}
