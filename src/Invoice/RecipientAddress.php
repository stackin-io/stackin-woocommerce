<?php
/**
 * Address of the recipient.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Invoice;

defined( 'ABSPATH' ) || exit;

/**
 * Chooses the address of the NF-e. Nothing in it is invented: a missing field comes from the other address only when both have the same CEP.
 */
final class RecipientAddress {

	public const BILLING  = 'billing';
	public const SHIPPING = 'shipping';

	private const NO_NUMBER = 'S/N';
	private const BRAZIL    = 'BR';
	private const REQUIRED  = array(
		'street'       => 2,
		'neighborhood' => 2,
		'city'         => 2,
		'state'        => 2,
		'zip_code'     => 8,
	);
	private const LONGEST   = 60;
	private const STATES    = array( 'AC', 'AL', 'AM', 'AP', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MG', 'MS', 'MT', 'PA', 'PB', 'PE', 'PI', 'PR', 'RJ', 'RN', 'RO', 'RR', 'RS', 'SC', 'SE', 'SP', 'TO' );

	/**
	 * Address as the API takes it.
	 *
	 * @param Sale   $sale   Order.
	 * @param string $source Which address the store prefers, as a class constant.
	 * @return array<string, string>
	 * @throws HeldOrder When a required field is missing, a field is too long, or the buyer is abroad.
	 */
	public static function of( Sale $sale, string $source ): array {
		$is_shipping = self::SHIPPING === $source;
		$preferred   = $is_shipping ? $sale->shipping : $sale->billing;
		$other       = $is_shipping ? $sale->billing : $sale->shipping;
		$chosen      = '' === $preferred->street && '' === self::zip_code( $preferred->zip_code ) ? $other : $preferred;

		if ( ! in_array( $chosen->country, array( '', self::BRAZIL ), true ) ) {
			$held = new HeldOrder( HeldOrder::AWAITING_MANUAL, HeldOrder::FOREIGN_BUYER );

			throw $held;
		}

		$address = self::fields( $chosen );
		$spare   = self::fields( $other );

		if ( '' !== $address['zip_code'] && $address['zip_code'] === $spare['zip_code'] ) {
			foreach ( $address as $field => $value ) {
				$address[ $field ] = '' === $value ? $spare[ $field ] : $value;
			}
		}

		$missing = array();

		foreach ( self::REQUIRED as $field => $length ) {
			if ( mb_strlen( $address[ $field ] ) < $length ) {
				$missing[] = $field;
			}
		}

		if ( array() !== $missing ) {
			$held = new HeldOrder( HeldOrder::PENDING_ADDRESS, HeldOrder::ADDRESS_INCOMPLETE, $missing );

			throw $held;
		}

		$too_long = array_keys( array_filter( $address, static fn ( string $value ): bool => mb_strlen( $value ) > self::LONGEST ) );

		if ( array() !== $too_long ) {
			$held = new HeldOrder( HeldOrder::PENDING_ADDRESS, HeldOrder::ADDRESS_TOO_LONG, $too_long );

			throw $held;
		}

		$address['number'] = '' === $address['number'] ? self::NO_NUMBER : $address['number'];
		$complement        = trim( $chosen->complement );

		if ( '' !== $complement && mb_strlen( $complement ) <= self::LONGEST && Text::is_supported( $complement ) ) {
			$address['complement'] = $complement;
		}

		return $address;
	}

	/**
	 * Clean fields of one address.
	 *
	 * @param Party $party Side of the order.
	 * @return array{street: string, number: string, neighborhood: string, city: string, state: string, zip_code: string}
	 */
	private static function fields( Party $party ): array {
		$state = strtoupper( trim( $party->state ) );

		return array(
			'street'       => trim( $party->street ),
			'number'       => trim( $party->number ),
			'neighborhood' => trim( $party->neighborhood ),
			'city'         => trim( $party->city ),
			'state'        => in_array( $state, self::STATES, true ) ? $state : '',
			'zip_code'     => self::zip_code( $party->zip_code ),
		);
	}

	/**
	 * Eight digits of the CEP, or empty.
	 *
	 * @param string $typed What the order has.
	 */
	private static function zip_code( string $typed ): string {
		$digits = (string) preg_replace( '/\D+/', '', $typed );

		return 8 === strlen( $digits ) && '00000000' !== $digits ? $digits : '';
	}
}
