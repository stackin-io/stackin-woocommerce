<?php
/**
 * Order to NF-e.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Invoice;

use Stackin\WooCommerce\Buyer\BuyerData;

defined( 'ABSPATH' ) || exit;

/**
 * Writes the request that issues the NF-e of an order. The fiscal codes of each line stay in its catalog item, and an order with a doubt is held.
 */
final class OrderMapper {

	private const CURRENCY      = 'BRL';
	private const PENDING_ITEMS = 100;
	private const PENDING_TEXT  = 255;
	private const INTERNET      = '2';
	private const CIF           = '0';
	private const NO_FREIGHT    = '9';
	private const PICKUPS       = array( 'local_pickup', 'pickup_location' );
	private const PAYMENTS      = array(
		'cod'    => '01',
		'cheque' => '02',
		'bacs'   => '18',
	);
	private const OTHER         = '99';
	private const OTHER_NAME    = 'Outros';
	private const DESCRIPTION   = 120;
	private const TITLE         = 60;

	/**
	 * Takes the settings of the store.
	 *
	 * @param string $address_source Which address the store prefers, as a constant of RecipientAddress.
	 * @param string $series         Series of the NF-e, empty for the default one of the company.
	 */
	public function __construct(
		private readonly string $address_source = RecipientAddress::BILLING,
		private readonly string $series = ''
	) {}

	/**
	 * Body of the request.
	 *
	 * @param Sale                    $sale  Order.
	 * @param array<int, CatalogItem> $items Catalog item of each product, by product id.
	 * @param bool                    $takes_refunds Whether the merchant asked for the NF-e of the whole sale after a refund.
	 * @return array<string, mixed>
	 * @throws HeldOrder When the order cannot become an NF-e yet.
	 */
	public function body( Sale $sale, array $items, bool $takes_refunds = false ): array {
		self::check_sale( $sale );

		if ( $sale->refunded > 0 && ! $takes_refunds ) {
			$held = new HeldOrder( HeldOrder::AWAITING_MANUAL, HeldOrder::HAS_REFUNDS );

			throw $held;
		}

		self::check_buyer( $sale->buyer );

		$name    = Contact::name( $sale );
		$address = RecipientAddress::of( $sale, $this->address_source );

		if ( '' === $name ) {
			$held = new HeldOrder( HeldOrder::AWAITING_MANUAL, HeldOrder::NAME_MISSING );

			throw $held;
		}

		self::check_items( $sale->lines, $items );
		self::check_characters( array( 'name' => $name ) + $address, $sale->lines );

		if ( '' !== $sale->buyer->state_registration ) {
			$address['state_registration'] = $sale->buyer->state_registration;
		}

		$optional = array(
			'client_email' => Contact::email( $sale->email ),
			'client_phone' => Contact::phone( $sale->phone ),
			'series'       => $this->series,
		);

		return array(
			'document_type'      => 'nfe',
			'client_name'        => $name,
			'tax_id'             => $sale->buyer->tax_id,
			'items'              => self::lines( $sale, $items ),
			'recipient_address'  => $address,
			'external_reference' => $sale->reference,
			'presence'           => self::INTERNET,
			'transport'          => array( 'freight_mode' => self::freight_mode( $sale->shipping_methods ) ),
			'payments'           => array( self::payment( $sale ) ),
		) + array_filter( $optional, static fn ( string $value ): bool => '' !== $value );
	}

	/**
	 * Holds a sale whose amounts an NF-e cannot tell exactly.
	 *
	 * @param Sale $sale Order.
	 * @throws HeldOrder When the amounts are in doubt.
	 */
	private static function check_sale( Sale $sale ): void {
		$subtotal = array_sum( array_column( $sale->lines, 'subtotal' ) );
		$unpriced = array_filter( $sale->lines, static fn ( SaleLine $line ): bool => $line->subtotal <= 0 || $line->quantity <= 0 );
		$raised   = array_filter( $sale->lines, static fn ( SaleLine $line ): bool => $line->total < 0 || $line->total > $line->subtotal );
		$reason   = match ( true ) {
			self::CURRENCY !== $sale->currency => HeldOrder::FOREIGN_CURRENCY,
			array() === $sale->lines           => HeldOrder::NO_PRODUCTS,
			$sale->has_fees                    => HeldOrder::HAS_FEES,
			0 !== $sale->tax                   => HeldOrder::HAS_TAXES,
			array() !== $unpriced              => HeldOrder::LINE_WITHOUT_PRICE,
			$sale->total <= 0                  => HeldOrder::NOTHING_TO_PAY,
			array() !== $raised, $sale->freight < 0, $subtotal + $sale->freight - $sale->discount !== $sale->total => HeldOrder::TOTAL_MISMATCH,
			'' === $sale->payment_method       => HeldOrder::PAYMENT_METHOD_MISSING,
			default                            => null,
		};

		if ( null !== $reason ) {
			$details = HeldOrder::LINE_WITHOUT_PRICE === $reason ? array_values( array_column( $unpriced, 'name' ) ) : array();

			$held = new HeldOrder( HeldOrder::AWAITING_MANUAL, $reason, $details );

			throw $held;
		}
	}

	/**
	 * Holds an order whose buyer cannot be identified.
	 *
	 * @param BuyerData $buyer Fiscal data of the buyer.
	 * @throws HeldOrder When the CPF or CNPJ is missing, or something the buyer typed is not valid.
	 */
	private static function check_buyer( BuyerData $buyer ): void {
		$reason = match ( true ) {
			in_array( BuyerData::TAX_ID, $buyer->invalid, true ) => HeldOrder::TAX_ID_INVALID,
			'' === $buyer->tax_id => HeldOrder::TAX_ID_MISSING,
			in_array( BuyerData::STATE_REGISTRATION, $buyer->invalid, true ) => HeldOrder::STATE_REGISTRATION_INVALID,
			default => null,
		};

		if ( null !== $reason ) {
			$held = new HeldOrder( HeldOrder::PENDING_TAX_ID, $reason );

			throw $held;
		}
	}

	/**
	 * Holds an order with a product that is not ready at Stackin, naming every one of the same kind.
	 *
	 * @param list<SaleLine>          $lines Product lines.
	 * @param array<int, CatalogItem> $items Catalog item of each product.
	 * @throws HeldOrder When a product is not ready.
	 */
	private static function check_items( array $lines, array $items ): void {
		$found = array();

		foreach ( $lines as $line ) {
			$item   = $items[ $line->product_id ] ?? null;
			$reason = match ( true ) {
				0 === $line->product_id     => HeldOrder::PRODUCT_DELETED,
				null === $item              => HeldOrder::PRODUCT_NOT_LISTED,
				$item->is_service()         => HeldOrder::SERVICE_ITEM,
				! $item->is_active          => HeldOrder::PRODUCT_INACTIVE,
				array() !== $item->missing() => HeldOrder::PRODUCT_NOT_CLASSIFIED,
				default                     => null,
			};

			if ( null !== $reason ) {
				$codes              = HeldOrder::PRODUCT_NOT_CLASSIFIED === $reason ? ' (' . implode( ', ', $item?->missing() ?? array() ) . ')' : '';
				$found[ $reason ][] = $line->name . $codes;
			}
		}

		foreach ( array( HeldOrder::SERVICE_ITEM, HeldOrder::PRODUCT_DELETED, HeldOrder::PRODUCT_NOT_LISTED, HeldOrder::PRODUCT_INACTIVE, HeldOrder::PRODUCT_NOT_CLASSIFIED ) as $reason ) {
			if ( isset( $found[ $reason ] ) ) {
				$is_final = in_array( $reason, array( HeldOrder::SERVICE_ITEM, HeldOrder::PRODUCT_DELETED ), true );
				$waits    = in_array( $reason, array( HeldOrder::PRODUCT_NOT_LISTED, HeldOrder::PRODUCT_NOT_CLASSIFIED ), true );

				$held = new HeldOrder(
					$is_final ? HeldOrder::AWAITING_MANUAL : HeldOrder::PENDING_FISCAL_MAP,
					$reason,
					array_values( array_unique( $found[ $reason ] ) ),
					pending_items: $waits ? self::pending_items( $lines, $items ) : array()
				);

				throw $held;
			}
		}
	}

	/**
	 * Products without an item or without a fiscal code, each one once.
	 *
	 * @param list<SaleLine>          $lines Product lines.
	 * @param array<int, CatalogItem> $items Catalog item of each product.
	 * @return list<array<string, mixed>>
	 */
	private static function pending_items( array $lines, array $items ): array {
		$found = array();

		foreach ( $lines as $line ) {
			$item    = $items[ $line->product_id ] ?? null;
			$missing = $item?->missing() ?? array();
			$code    = $item->code ?? '';

			if ( null !== $item && array() === $missing ) {
				continue;
			}

			$product = array(
				'item_id'    => $item?->id,
				'sku'        => self::short( '' === $code ? $line->sku : $code ),
				'name'       => self::short( $item->name ?? '' ),
				'order_name' => (string) self::short( $line->name ),
				'missing'    => array_map( 'strtolower', $missing ),
			);

			if ( ! in_array( $product, $found, true ) ) {
				$found[] = $product;
			}
		}

		return array_slice( $found, 0, self::PENDING_ITEMS );
	}

	/**
	 * Text in the length the panel takes, or null when it is empty.
	 *
	 * @param string $text Text.
	 */
	private static function short( string $text ): ?string {
		$line = Text::line( $text, self::PENDING_TEXT );

		return '' === $line ? null : $line;
	}

	/**
	 * Holds an order with a character that an NF-e does not take.
	 *
	 * @param array<string, string> $fields Name and address of the buyer.
	 * @param list<SaleLine>        $lines  Product lines.
	 * @throws HeldOrder When a field or a product name has one.
	 */
	private static function check_characters( array $fields, array $lines ): void {
		$is_refused = static fn ( string $text ): bool => ! Text::is_supported( $text );
		$refused    = array_merge(
			array_keys( array_filter( $fields, $is_refused ) ),
			array_values( array_unique( array_filter( array_column( $lines, 'name' ), $is_refused ) ) )
		);

		if ( array() !== $refused ) {
			$held = new HeldOrder( HeldOrder::AWAITING_MANUAL, HeldOrder::UNSUPPORTED_CHARACTERS, $refused );

			throw $held;
		}
	}

	/**
	 * Lines of the NF-e, each with its share of the freight and of the discount.
	 *
	 * @param Sale                    $sale  Order.
	 * @param array<int, CatalogItem> $items Catalog item of each product.
	 * @return list<array<string, mixed>>
	 */
	private static function lines( Sale $sale, array $items ): array {
		$freights  = Money::prorate( $sale->freight, array_column( $sale->lines, 'subtotal' ) );
		$discounts = Money::prorate( $sale->discount, array_map( static fn ( SaleLine $line ): int => $line->subtotal - $line->total, $sale->lines ) );
		$lines     = array();

		foreach ( $sale->lines as $index => $line ) {
			$product = array( 'quantity' => $line->quantity );

			if ( $freights[ $index ] > 0 ) {
				$product['freight'] = $freights[ $index ] / 100;
			}

			if ( $discounts[ $index ] > 0 ) {
				$product['discount'] = $discounts[ $index ] / 100;
			}

			$weight = self::weight( $line->weight );

			if ( '' !== $weight ) {
				$product['net_weight']   = $weight;
				$product['gross_weight'] = $weight;
			}

			$lines[] = array(
				'item_id'     => $items[ $line->product_id ]->id,
				'description' => Text::line( $line->name, self::DESCRIPTION ),
				'unit_price'  => self::unit_price( $line ),
				'product'     => $product,
			);
		}

		return $lines;
	}

	/**
	 * Price of one unit before the discount, with the decimal places that give back the price of the line.
	 *
	 * @param SaleLine $line Product line.
	 */
	private static function unit_price( SaleLine $line ): string {
		return rtrim( rtrim( number_format( $line->subtotal / 100 / $line->quantity, 10, '.', '' ), '0' ), '.' );
	}

	/**
	 * Weight with three decimal places, or empty when there is none.
	 *
	 * @param string $kilograms Weight of one unit.
	 */
	private static function weight( string $kilograms ): string {
		$weight = is_numeric( $kilograms ) ? round( (float) $kilograms, 3 ) : 0.0;

		return $weight > 0 ? number_format( $weight, 3, '.', '' ) : '';
	}

	/**
	 * Who pays the freight: the store when something is delivered, nobody when the buyer picks it up.
	 *
	 * @param list<string> $methods Shipping methods.
	 */
	private static function freight_mode( array $methods ): string {
		return array() === array_diff( $methods, self::PICKUPS ) ? self::NO_FREIGHT : self::CIF;
	}

	/**
	 * One payment of the whole order. A method without a code of its own goes as other, with the name the buyer saw.
	 *
	 * @param Sale $sale Order.
	 * @return array<string, string>
	 */
	private static function payment( Sale $sale ): array {
		$method  = self::PAYMENTS[ $sale->payment_method ] ?? self::OTHER;
		$payment = array(
			'method' => $method,
			'amount' => Money::decimal( $sale->total ),
		);

		if ( self::OTHER === $method ) {
			$title                  = Text::line( $sale->payment_title, self::TITLE );
			$payment['description'] = mb_strlen( $title ) >= 2 && Text::is_supported( $title ) ? $title : self::OTHER_NAME;
		}

		return $payment;
	}
}
