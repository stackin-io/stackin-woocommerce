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

	public const SEND_EDITS = 'stackin_send_product_edits';

	/**
	 * Whether a change of the name, the SKU or the price of a product goes to its item.
	 */
	public static function sends_edits(): bool {
		return 'yes' === get_option( self::SEND_EDITS, 'no' );
	}

	/**
	 * Every option of this sync, to delete with the plugin.
	 *
	 * @return list<string>
	 */
	public static function all(): array {
		return array( self::SEND_EDITS );
	}
}
