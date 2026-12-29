<?php
/**
 * CPF and CNPJ.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Buyer;

defined( 'ABSPATH' ) || exit;

/**
 * Cleans a typed CPF or CNPJ and checks its digits. The first twelve characters of a CNPJ may be letters.
 */
final class TaxId {

	/**
	 * CPF without punctuation, or empty when it is not valid.
	 *
	 * @param string $typed What the buyer typed.
	 */
	public static function cpf( string $typed ): string {
		$cpf = self::without_punctuation( $typed );

		return 1 === preg_match( '/^\d{11}$/D', $cpf ) && self::has_check_digits( $cpf, 11 ) ? $cpf : '';
	}

	/**
	 * CNPJ without punctuation, or empty when it is not valid.
	 *
	 * @param string $typed What the buyer typed.
	 */
	public static function cnpj( string $typed ): string {
		$cnpj = self::without_punctuation( $typed );

		return 1 === preg_match( '/^[0-9A-Z]{12}\d{2}$/D', $cnpj ) && self::has_check_digits( $cnpj, 9 ) ? $cnpj : '';
	}

	/**
	 * Drops the punctuation and the spaces; any other character stays and fails the check.
	 *
	 * @param string $typed What the buyer typed.
	 */
	private static function without_punctuation( string $typed ): string {
		return strtoupper( (string) preg_replace( '#[\s./-]+#', '', $typed ) );
	}

	/**
	 * Whether the last two characters are the module 11 digits of the others. One repeated character is never a document.
	 *
	 * @param string $document   CPF or CNPJ without punctuation.
	 * @param int    $max_weight Weight after which the count goes back to 2.
	 */
	private static function has_check_digits( string $document, int $max_weight ): bool {
		if ( 1 === preg_match( '/^(.)\1+$/D', $document ) ) {
			return false;
		}

		$length = strlen( $document );

		foreach ( array( $length - 2, $length - 1 ) as $position ) {
			$sum = 0;

			for ( $index = $position - 1, $weight = 2; $index >= 0; $index-- ) {
				$sum   += ( ord( $document[ $index ] ) - 48 ) * $weight;
				$weight = $weight === $max_weight ? 2 : $weight + 1;
			}

			$digit = $sum % 11 < 2 ? 0 : 11 - $sum % 11;

			if ( (string) $digit !== $document[ $position ] ) {
				return false;
			}
		}

		return true;
	}
}
