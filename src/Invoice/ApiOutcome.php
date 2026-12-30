<?php
/**
 * Meaning of a refused request to issue.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Invoice;

use Stackin\WooCommerce\Vendor\Stackin\Errors\ApiError;

defined( 'ABSPATH' ) || exit;

/**
 * Tells a refusal, which ends the attempt, from an answer that leaves the outcome unknown.
 */
final class ApiOutcome {

	public const ITEM_REFUSED   = 'item_refused';
	public const CFOP_REFUSED   = 'cfop_other_destination';
	public const SEFAZ_REJECTED = 'sefaz_rejected';
	public const KEY_REUSED     = 'key_reused';
	public const REFUSED        = 'request_refused';
	public const PLAN_LIMIT     = 'plan_limit';
	public const NO_ANSWER      = 'no_answer';

	private const CFOP_CODE  = 'CFOP_INCONSISTENT_WITH_DESTINATION';
	private const KEY_TEXT   = 'already used for a different request body';
	private const ITEM_CODES = array( 'ITEM_NOT_FOUND', 'ITEM_INACTIVE', 'ITEM_KIND_MISMATCH', 'ITEM_TAX_REQUIRED', 'ITEM_TAX_REGIME_MISMATCH' );

	/**
	 * Takes the parts.
	 *
	 * @param bool   $is_unknown  Whether the NF-e may exist.
	 * @param string $status      Status of the order, for a refusal.
	 * @param string $reason      One of the class constants.
	 * @param string $message     Text of Stackin.
	 * @param string $invoice_id  Invoice the answer names.
	 * @param string $document_id Access key the answer names.
	 */
	private function __construct(
		public readonly bool $is_unknown,
		public readonly string $status,
		public readonly string $reason,
		public readonly string $message = '',
		public readonly string $invoice_id = '',
		public readonly string $document_id = ''
	) {}

	/**
	 * Reads an error of the request that issues.
	 *
	 * @param ApiError $error Error of the SDK.
	 */
	public static function of( ApiError $error ): self {
		$block       = is_array( $error->body['error'] ?? null ) ? $error->body['error'] : array();
		$text        = static fn ( string $key ): string => is_string( $block[ $key ] ?? null ) ? $block[ $key ] : '';
		$invoice_id  = $text( 'invoice_id' );
		$document_id = '' === $text( 'access_key' ) ? $text( 'document_id' ) : $text( 'access_key' );
		$message     = '' === $text( 'message' ) ? self::readable( $error ) : trim( $text( 'message' ) . ' ' . $text( 'guidance' ) );

		if ( 402 === $error->statusCode ) {
			return new self( true, InvoiceState::ISSUING, self::PLAN_LIMIT, $message );
		}

		if ( $error->statusCode >= 500 || in_array( $error->statusCode, array( 408, 409, 425, 429 ), true ) ) {
			return new self( true, InvoiceState::ISSUING, self::NO_ANSWER, '', $invoice_id, $document_id );
		}

		if ( str_contains( $error->detail, self::KEY_TEXT ) ) {
			return new self( false, InvoiceState::FAILED, self::KEY_REUSED );
		}

		if ( in_array( $error->errorCode, self::ITEM_CODES, true ) ) {
			return new self( false, InvoiceState::PENDING_FISCAL_MAP, self::ITEM_REFUSED, $message );
		}

		if ( self::CFOP_CODE === $error->errorCode ) {
			return new self( false, InvoiceState::PENDING_FISCAL_MAP, self::CFOP_REFUSED );
		}

		if ( array() !== $block ) {
			return new self( false, InvoiceState::REJECTED, self::SEFAZ_REJECTED, $message, $invoice_id );
		}

		return new self( false, InvoiceState::FAILED, self::REFUSED, $message );
	}

	/**
	 * Text of an error without a block of the SEFAZ. A list of fields keeps the fields and the texts, never the values.
	 *
	 * @param ApiError $error Error of the SDK.
	 */
	public static function readable( ApiError $error ): string {
		$detail = $error->body['detail'] ?? null;

		if ( ! is_array( $detail ) || ! array_is_list( $detail ) ) {
			return $error->detail;
		}

		$texts = array();

		foreach ( $detail as $entry ) {
			if ( is_array( $entry ) && is_string( $entry['msg'] ?? null ) ) {
				$place   = is_array( $entry['loc'] ?? null ) ? implode( '.', array_filter( $entry['loc'], 'is_scalar' ) ) : '';
				$texts[] = trim( "{$place}: {$entry['msg']}", ': ' );
			}
		}

		return implode( '; ', $texts );
	}
}
