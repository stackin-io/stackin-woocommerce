<?php
/**
 * Settings of the issuing.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Invoice;

defined( 'ABSPATH' ) || exit;

/**
 * What the merchant chose about the NF-e of the orders.
 */
final class IssueSettings {

	public const TRIGGER_OPTION = 'stackin_issue_trigger';
	public const ADDRESS_OPTION = 'stackin_address_source';
	public const SERIES_OPTION  = 'stackin_nfe_series';

	public const ON_PAYMENT = 'paid';
	public const MANUAL     = 'manual';

	/**
	 * Whether a paid order issues its NF-e by itself.
	 */
	public static function is_automatic(): bool {
		return self::MANUAL !== get_option( self::TRIGGER_OPTION, self::ON_PAYMENT );
	}

	/**
	 * Address of the NF-e, as a constant of RecipientAddress.
	 */
	public static function address_source(): string {
		return RecipientAddress::SHIPPING === get_option( self::ADDRESS_OPTION ) ? RecipientAddress::SHIPPING : RecipientAddress::BILLING;
	}

	/**
	 * Series of the NF-e, empty for the default one of the company.
	 */
	public static function series(): string {
		return self::clean_series( get_option( self::SERIES_OPTION, '' ) );
	}

	/**
	 * Series of one to three digits, or empty.
	 *
	 * @param mixed $typed What the merchant typed.
	 */
	public static function clean_series( mixed $typed ): string {
		$series = is_scalar( $typed ) ? trim( (string) $typed ) : '';

		return 1 === preg_match( '/^\d{1,3}$/D', $series ) ? (string) (int) $series : '';
	}

	/**
	 * Deletes the settings.
	 */
	public static function delete(): void {
		foreach ( array( self::TRIGGER_OPTION, self::ADDRESS_OPTION, self::SERIES_OPTION ) as $option ) {
			delete_option( $option );
		}
	}
}
