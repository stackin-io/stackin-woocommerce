<?php
/**
 * Options that decide what the sync of the products does.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Products;

defined( 'ABSPATH' ) || exit;

/**
 * The switches of the merchant, all off at first.
 */
final class Options {

	public const SEND_EDITS     = 'stackin_send_product_edits';
	public const SEND_NEW       = 'stackin_send_new_products';
	public const DRAFT_INACTIVE = 'stackin_draft_inactive_items';

	/**
	 * Whether a change of the name, the SKU or the price of a product goes to its item.
	 */
	public static function sends_edits(): bool {
		return 'yes' === get_option( self::SEND_EDITS, 'no' );
	}

	/**
	 * Whether a product published in the store that has no item yet gets one.
	 */
	public static function sends_new_products(): bool {
		return 'yes' === get_option( self::SEND_NEW, 'no' );
	}

	/**
	 * Whether a product whose item is inactive at Stackin goes back to draft.
	 */
	public static function drafts_inactive(): bool {
		return 'yes' === get_option( self::DRAFT_INACTIVE, 'no' );
	}

	/**
	 * Every option of this sync, to delete with the plugin.
	 *
	 * @return list<string>
	 */
	public static function all(): array {
		return array( self::SEND_EDITS, self::SEND_NEW, self::DRAFT_INACTIVE );
	}
}
