<?php
/**
 * Fiscal fields of the block checkout.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Checkout;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Stackin\WooCommerce\Buyer\BuyerData;
use Stackin\WooCommerce\Buyer\OwnFields;
use Stackin\WooCommerce\Buyer\TaxId;
use WC_Order;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the additional fields of WooCommerce, which the block checkout, the account pages and the order screen show.
 */
final class BlockCheckout {

	/**
	 * Takes the rules of the fields.
	 *
	 * @param FieldRules $rules Rules of the fields.
	 */
	public function __construct( private readonly FieldRules $rules ) {}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'woocommerce_init', array( $this, 'add_fields' ) );
	}

	/**
	 * Registers the fields and their rules.
	 */
	public function add_fields(): void {
		if ( ! $this->rules->apply_to_blocks() ) {
			return;
		}

		foreach ( self::fields() as $field ) {
			woocommerce_register_additional_checkout_field( $field );
		}

		add_filter( 'woocommerce_get_country_locale', array( $this, 'require_in_brazil' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'check' ), 10, 2 );
	}

	/**
	 * Makes the number and the neighborhood required in an address in Brazil.
	 *
	 * @param array<string, array<string, array<string, mixed>>> $locales Address rules by country.
	 * @return array<string, array<string, array<string, mixed>>>
	 */
	public function require_in_brazil( array $locales ): array {
		foreach ( array( OwnFields::NUMBER, OwnFields::NEIGHBORHOOD ) as $id ) {
			$locales[ FieldRules::BRAZIL ][ $id ]['required'] = true;
		}

		return $locales;
	}

	/**
	 * Stops an order whose buyer still has something to fill in.
	 *
	 * @param WC_Order        $order   Order being placed.
	 * @param WP_REST_Request $request Request of the checkout.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @throws RouteException When a field is missing or not valid.
	 */
	public function check( WC_Order $order, WP_REST_Request $request ): void {
		if ( 'POST' !== $request->get_method() ) {
			return;
		}

		$errors = FieldRules::errors( ( new OwnFields() )->read( $order ) ?? new BuyerData(), $order->get_billing_country() );

		foreach ( array(
			'billing'  => $order->get_billing_country(),
			'shipping' => $order->get_shipping_country(),
		) as $group => $country ) {
			if ( FieldRules::refuses_neighborhood( self::text( OwnFields::service()->get_field_from_object( OwnFields::NEIGHBORHOOD, $order, $group ) ), $country ) ) {
				$errors['neighborhood'] = FieldRules::invalid_neighborhood();
			}
		}

		if ( array() !== $errors ) {
			throw new RouteException( 'stackin_invalid_buyer', esc_html( implode( ' ', $errors ) ), 400 );
		}
	}

	/**
	 * CPF or CNPJ without punctuation; what is not valid stays as it was typed.
	 *
	 * @param mixed $value What the buyer typed.
	 */
	public static function clean_tax_id( mixed $value ): string {
		$typed = self::text( $value );
		$cnpj  = TaxId::cnpj( $typed );
		$cpf   = TaxId::cpf( $typed );

		return '' === $cnpj . $cpf ? $typed : $cnpj . $cpf;
	}

	/**
	 * Fields as WooCommerce takes them. They carry no check of their own, which would not know the country of the buyer: check() has it.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function fields(): array {
		$tax_id = array(
			'id'                         => OwnFields::TAX_ID,
			'label'                      => __( 'CPF or CNPJ', 'stackin-nfe-for-woocommerce' ),
			'location'                   => 'contact',
			'show_in_order_confirmation' => false,
			'attributes'                 => array( 'maxLength' => 20 ),
			'sanitize_callback'          => array( self::class, 'clean_tax_id' ),
		);

		if ( FieldRules::requires_tax_id() ) {
			$tax_id['optionalLabel'] = $tax_id['label'];
		}

		return array(
			$tax_id,
			array(
				'id'                         => OwnFields::TAXPAYER,
				'label'                      => __( 'I am an ICMS taxpayer', 'stackin-nfe-for-woocommerce' ),
				'location'                   => 'contact',
				'type'                       => 'checkbox',
				'show_in_order_confirmation' => false,
			),
			array(
				'id'                         => OwnFields::STATE_REGISTRATION,
				'label'                      => __( 'State registration (IE)', 'stackin-nfe-for-woocommerce' ),
				'optionalLabel'              => __( 'State registration (IE), only for an ICMS taxpayer', 'stackin-nfe-for-woocommerce' ),
				'location'                   => 'contact',
				'show_in_order_confirmation' => false,
				'attributes'                 => array( 'maxLength' => 20 ),
			),
			array(
				'id'         => OwnFields::NUMBER,
				'label'      => __( 'Number', 'stackin-nfe-for-woocommerce' ),
				'location'   => 'address',
				'attributes' => array( 'maxLength' => 60 ),
			),
			array(
				'id'         => OwnFields::NEIGHBORHOOD,
				'label'      => __( 'Neighborhood', 'stackin-nfe-for-woocommerce' ),
				'location'   => 'address',
				'attributes' => array( 'maxLength' => 60 ),
			),
		);
	}

	/**
	 * Text of a value sent by the checkout.
	 *
	 * @param mixed $value Value of the request.
	 */
	private static function text( mixed $value ): string {
		return is_scalar( $value ) ? trim( sanitize_text_field( (string) $value ) ) : '';
	}
}
