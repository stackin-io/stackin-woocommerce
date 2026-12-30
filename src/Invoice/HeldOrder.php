<?php
/**
 * An order that cannot become an NF-e yet.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Invoice;

use Exception;

defined( 'ABSPATH' ) || exit;

/**
 * Says which status the order waits in, why, and what is missing.
 */
final class HeldOrder extends Exception {

	public const AWAITING_MANUAL    = 'awaiting_manual';
	public const PENDING_FISCAL_MAP = 'pending_fiscal_map';
	public const PENDING_TAX_ID     = 'pending_tax_id';
	public const PENDING_ADDRESS    = 'pending_address';
	public const FAILED             = 'failed';

	public const COMPANY_NOT_READY          = 'company_not_ready';
	public const TAX_REGIME_UNSUPPORTED     = 'tax_regime_unsupported';
	public const TAX_ID_MISSING             = 'tax_id_missing';
	public const TAX_ID_INVALID             = 'tax_id_invalid';
	public const STATE_REGISTRATION_INVALID = 'state_registration_invalid';
	public const ADDRESS_INCOMPLETE         = 'address_incomplete';
	public const ADDRESS_TOO_LONG           = 'address_too_long';
	public const PRODUCT_DELETED            = 'product_deleted';
	public const PRODUCT_NOT_LISTED         = 'product_not_listed';
	public const PRODUCT_INACTIVE           = 'product_inactive';
	public const PRODUCT_NOT_CLASSIFIED     = 'product_not_classified';
	public const SERVICE_ITEM               = 'service_item';
	public const NAME_MISSING               = 'buyer_name_missing';
	public const NO_PRODUCTS                = 'no_products';
	public const FOREIGN_CURRENCY           = 'foreign_currency';
	public const FOREIGN_BUYER              = 'foreign_buyer';
	public const HAS_FEES                   = 'has_fees';
	public const HAS_TAXES                  = 'has_taxes';
	public const HAS_REFUNDS                = 'has_refunds';
	public const LINE_WITHOUT_PRICE         = 'line_without_price';
	public const NOTHING_TO_PAY             = 'nothing_to_pay';
	public const TOTAL_MISMATCH             = 'total_mismatch';
	public const PAYMENT_METHOD_MISSING     = 'payment_method_missing';
	public const UNSUPPORTED_CHARACTERS     = 'unsupported_characters';

	/**
	 * Takes the status, the reason and its details.
	 *
	 * @param string                     $status  Status the order waits in.
	 * @param string                     $reason  Why, as one of the class constants.
	 * @param list<string>               $details What is missing or refused: products, codes or names of fields, never what the buyer typed.
	 * @param string                     $fix_url Page of Stackin that solves it, when Stackin names one.
	 * @param list<array<string, mixed>> $pending_items Products the order waits for, as the panel takes them.
	 */
	public function __construct(
		public readonly string $status,
		public readonly string $reason,
		public readonly array $details = array(),
		public readonly string $fix_url = '',
		public readonly array $pending_items = array()
	) {
		parent::__construct( $reason );
	}
}
