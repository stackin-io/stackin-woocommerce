<?php
/**
 * Contact and name of the buyer.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Invoice;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps only a contact that Stackin takes: a doubtful one is left out and never stops the NF-e.
 */
final class Contact {

	private const EMAIL        = '/^[A-Za-z0-9_%+-]+(?:\.[A-Za-z0-9_%+-]+)*@(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z]{2,63}$/D';
	private const NAME_LIMITS  = array( 2, 60 );
	private const SPECIAL_TLDS = array( 'arpa', 'invalid', 'local', 'localhost', 'onion', 'test' );

	/**
	 * E-mail, or empty when it is doubtful.
	 *
	 * @param string $typed What the order has.
	 */
	public static function email( string $typed ): string {
		$email  = trim( $typed );
		$at     = (int) strrpos( $email, '@' );
		$domain = substr( $email, $at + 1 );
		$tld    = strtolower( substr( $domain, (int) strrpos( $domain, '.' ) + 1 ) );

		$is_valid = strlen( $email ) <= 254
			&& $at <= 64
			&& 1 === preg_match( self::EMAIL, $email )
			&& ! str_contains( $domain, '--' )
			&& ! in_array( $tld, self::SPECIAL_TLDS, true );

		return $is_valid ? $email : '';
	}

	/**
	 * Digits of the phone, or empty when it is doubtful.
	 *
	 * @param string $typed What the order has.
	 */
	public static function phone( string $typed ): string {
		$digits = (string) preg_replace( '/\D+/', '', $typed );

		return strlen( $digits ) >= 8 && strlen( $digits ) <= 15 ? $digits : '';
	}

	/**
	 * Name of the buyer: the company of a CNPJ, else the billing name, its company, or the shipping name, cut where the NF-e ends it.
	 *
	 * @param Sale $sale Order.
	 */
	public static function name( Sale $sale ): string {
		$names = array(
			$sale->buyer->is_company() ? $sale->buyer->company_name : '',
			$sale->billing->full_name(),
			$sale->billing->company,
			$sale->shipping->full_name(),
			$sale->shipping->company,
		);

		foreach ( $names as $name ) {
			$name = Text::line( $name, self::NAME_LIMITS[1] );

			if ( mb_strlen( $name ) >= self::NAME_LIMITS[0] ) {
				return $name;
			}
		}

		return '';
	}
}
