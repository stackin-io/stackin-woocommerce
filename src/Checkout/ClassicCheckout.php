<?php
/**
 * Fiscal fields of the classic checkout.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Checkout;

use Stackin\WooCommerce\Buyer\BuyerData;
use Stackin\WooCommerce\Buyer\OwnFields;
use WC_Customer;
use WC_Order;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the same fields to the shortcode checkout and stores them where the block checkout does.
 */
final class ClassicCheckout {

	private const CONTACT = array(
		'stackin_tax_id'             => OwnFields::TAX_ID,
		'stackin_icms_taxpayer'      => OwnFields::TAXPAYER,
		'stackin_state_registration' => OwnFields::STATE_REGISTRATION,
	);

	private const ADDRESS = array(
		'number'       => OwnFields::NUMBER,
		'neighborhood' => OwnFields::NEIGHBORHOOD,
	);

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
		add_filter( 'woocommerce_checkout_fields', array( $this, 'add_fields' ) );
		add_filter( 'woocommerce_get_script_data', array( $this, 'follow_the_country' ), 10, 2 );
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'validate' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'store_in_order' ), 10, 2 );
		add_action( 'woocommerce_checkout_update_customer', array( $this, 'store_in_customer' ), 10, 2 );
	}

	/**
	 * Adds the fields to the form.
	 *
	 * @param array<string, array<string, array<string, mixed>>> $fieldsets Fields by fieldset.
	 * @return array<string, array<string, array<string, mixed>>>
	 */
	public function add_fields( array $fieldsets ): array {
		if ( ! $this->rules->apply_to_classic() ) {
			return $fieldsets;
		}

		$is_brazil = self::is_in_brazil( 'billing' );

		$fieldsets['billing']['stackin_tax_id'] = array(
			'label'     => __( 'CPF or CNPJ', 'stackin-nfe-for-woocommerce' ),
			'required'  => $is_brazil && FieldRules::requires_tax_id(),
			'class'     => array( 'form-row-wide' ),
			'maxlength' => 20,
			'priority'  => 31,
			'default'   => self::saved( OwnFields::TAX_ID, 'other' ),
		);

		$fieldsets['billing']['stackin_icms_taxpayer'] = array(
			'type'     => 'checkbox',
			'label'    => __( 'I am an ICMS taxpayer', 'stackin-nfe-for-woocommerce' ),
			'required' => false,
			'class'    => array( 'form-row-wide' ),
			'priority' => 32,
			'default'  => self::saved( OwnFields::TAXPAYER, 'other' ),
		);

		$fieldsets['billing']['stackin_state_registration'] = array(
			'label'       => __( 'State registration (IE)', 'stackin-nfe-for-woocommerce' ),
			'description' => __( 'Only for an ICMS taxpayer: digits, or ISENTO.', 'stackin-nfe-for-woocommerce' ),
			'required'    => false,
			'class'       => array( 'form-row-wide' ),
			'maxlength'   => 20,
			'priority'    => 33,
			'default'     => self::saved( OwnFields::STATE_REGISTRATION, 'other' ),
		);

		foreach ( array( 'billing', 'shipping' ) as $group ) {
			$is_required = self::is_in_brazil( $group );

			$fieldsets[ $group ][ "stackin_{$group}_number" ] = array(
				'label'     => __( 'Number', 'stackin-nfe-for-woocommerce' ),
				'required'  => $is_required,
				'class'     => array( 'form-row-first', 'address-field' ),
				'maxlength' => 60,
				'priority'  => 55,
				'default'   => self::saved( OwnFields::NUMBER, $group ),
			);

			$fieldsets[ $group ][ "stackin_{$group}_neighborhood" ] = array(
				'label'     => __( 'Neighborhood', 'stackin-nfe-for-woocommerce' ),
				'required'  => $is_required,
				'class'     => array( 'form-row-last', 'address-field' ),
				'maxlength' => 60,
				'priority'  => 56,
				'default'   => self::saved( OwnFields::NEIGHBORHOOD, $group ),
			);
		}

		return $fieldsets;
	}

	/**
	 * Tells the address script of WooCommerce which fields become required or optional when the buyer changes the country.
	 *
	 * @param mixed  $params Data of the script.
	 * @param string $handle Name of the script.
	 */
	public function follow_the_country( mixed $params, string $handle ): mixed {
		if ( 'wc-address-i18n' !== $handle || ! is_array( $params ) || ! $this->rules->apply_to_classic() ) {
			return $params;
		}

		$locale    = json_decode( (string) ( $params['locale'] ?? '' ), true );
		$selectors = json_decode( (string) ( $params['locale_fields'] ?? '' ), true );

		if ( ! is_array( $locale ) || ! is_array( $selectors ) ) {
			return $params;
		}

		$locale[ FieldRules::BRAZIL ]['stackin_tax_id']['required']       = FieldRules::requires_tax_id();
		$locale[ FieldRules::BRAZIL ]['stackin_number']['required']       = true;
		$locale[ FieldRules::BRAZIL ]['stackin_neighborhood']['required'] = true;

		$selectors['stackin_tax_id']       = '#stackin_tax_id_field';
		$selectors['stackin_number']       = '#stackin_billing_number_field, #stackin_shipping_number_field';
		$selectors['stackin_neighborhood'] = '#stackin_billing_neighborhood_field, #stackin_shipping_neighborhood_field';

		$params['locale']        = wp_json_encode( $locale, JSON_HEX_TAG );
		$params['locale_fields'] = wp_json_encode( $selectors, JSON_HEX_TAG );

		return $params;
	}

	/**
	 * Checks what the buyer typed. WooCommerce already refuses an empty field that is required.
	 *
	 * @param array<string, mixed> $data   Posted fields.
	 * @param WP_Error             $errors Receives what is wrong.
	 */
	public function validate( array $data, WP_Error $errors ): void {
		if ( ! isset( $data['stackin_tax_id'] ) ) {
			return;
		}

		$typed = array();

		foreach ( self::CONTACT as $key => $id ) {
			$typed[ $id ] = self::text( $data, $key );
		}

		$buyer = OwnFields::from_typed( $typed, '' );

		foreach ( FieldRules::errors( $buyer, self::text( $data, 'billing_country' ) ) as $field => $message ) {
			if ( BuyerData::TAX_ID !== $field || '' !== $typed[ OwnFields::TAX_ID ] ) {
				$errors->add( "stackin_{$field}_validation", $message, array( 'id' => "stackin_{$field}" ) );
			}
		}

		foreach ( array( 'billing', 'shipping' ) as $group ) {
			if ( FieldRules::refuses_neighborhood( self::text( $data, "stackin_{$group}_neighborhood" ), self::text( $data, "{$group}_country" ) ) ) {
				$errors->add( "stackin_{$group}_neighborhood_validation", FieldRules::invalid_neighborhood(), array( 'id' => "stackin_{$group}_neighborhood" ) );
			}
		}
	}

	/**
	 * Stores the fields in the order, which WooCommerce saves next.
	 *
	 * @param WC_Order             $order Order being created.
	 * @param array<string, mixed> $data  Posted fields.
	 */
	public function store_in_order( WC_Order $order, array $data ): void {
		$this->store( $data, static fn ( string $id, string $value, string $group ) => OwnFields::service()->persist_field_for_order( $id, $value, $order, $group, false ) );
	}

	/**
	 * Stores the fields in the account of the buyer, which WooCommerce saves next.
	 *
	 * @param WC_Customer          $customer Buyer with an account.
	 * @param array<string, mixed> $data     Posted fields.
	 */
	public function store_in_customer( WC_Customer $customer, array $data ): void {
		$this->store( $data, static fn ( string $id, string $value, string $group ) => OwnFields::service()->persist_field_for_customer( $id, $value, $customer, $group ) );
	}

	/**
	 * Hands each posted field to a storage. An order sent to the billing address repeats its fields.
	 *
	 * @param array<string, mixed>                   $data    Posted fields.
	 * @param callable(string, string, string): void $persist Stores a value by field and group.
	 */
	private function store( array $data, callable $persist ): void {
		if ( ! isset( $data['stackin_tax_id'] ) ) {
			return;
		}

		foreach ( self::CONTACT as $key => $id ) {
			$value = self::text( $data, $key );

			$persist( $id, OwnFields::TAX_ID === $id ? BlockCheckout::clean_tax_id( $value ) : $value, 'other' );
		}

		$has_shipping = '' !== self::text( $data, 'shipping_address_1' );
		$source       = empty( $data['ship_to_different_address'] ) ? 'billing' : 'shipping';

		foreach ( self::ADDRESS as $name => $id ) {
			$persist( $id, self::text( $data, "stackin_billing_{$name}" ), 'billing' );

			if ( $has_shipping ) {
				$persist( $id, self::text( $data, "stackin_{$source}_{$name}" ), 'shipping' );
			}
		}
	}

	/**
	 * Whether an address of the form is in Brazil: the posted country, or the one the form starts with. An admin screen has no buyer.
	 *
	 * @param string $group Address: billing or shipping.
	 */
	private static function is_in_brazil( string $group ): bool {
		return WC()->customer instanceof WC_Customer && FieldRules::BRAZIL === WC()->checkout()->get_value( "{$group}_country" );
	}

	/**
	 * What a buyer with an account typed in an earlier order.
	 *
	 * @param string $id    Id of the field.
	 * @param string $group Group of the field: billing, shipping or other.
	 */
	private static function saved( string $id, string $group ): string {
		$value = WC()->customer instanceof WC_Customer ? OwnFields::service()->get_field_from_object( $id, WC()->customer, $group ) : '';

		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Text of a posted field.
	 *
	 * @param array<string, mixed> $data Posted fields.
	 * @param string               $key  Key of the field.
	 */
	private static function text( array $data, string $key ): string {
		return is_scalar( $data[ $key ] ?? null ) ? trim( sanitize_text_field( (string) $data[ $key ] ) ) : '';
	}
}
