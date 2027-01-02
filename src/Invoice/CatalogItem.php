<?php
/**
 * An item of the Stackin catalog.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Invoice;

defined( 'ABSPATH' ) || exit;

/**
 * The item of a product at Stackin, where its fiscal classification is.
 */
final class CatalogItem {

	private const SERVICE = 'service';

	/**
	 * Takes what the mapper checks.
	 *
	 * @param string $id        Id of the item.
	 * @param string $kind      Either product or service.
	 * @param string $ncm       NCM, empty when the item has none.
	 * @param string $cfop      CFOP, empty when the item has none.
	 * @param bool   $is_active Whether the item can be used.
	 * @param string $code      Code of the item, empty when it has none.
	 * @param string $name      Description of the item.
	 * @param string $price     Unit price of the item, empty when it has none.
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $kind,
		public readonly string $ncm = '',
		public readonly string $cfop = '',
		public readonly bool $is_active = true,
		public readonly string $code = '',
		public readonly string $name = '',
		public readonly string $price = ''
	) {}

	/**
	 * Reads an item as the API sends it.
	 *
	 * @param array<array-key, mixed> $item Item of the API.
	 */
	public static function from_array( array $item ): self {
		$text = static fn ( string $key ): string => is_scalar( $item[ $key ] ?? null ) ? trim( (string) $item[ $key ] ) : '';

		return new self( $text( 'id' ), $text( 'kind' ), $text( 'ncm' ), $text( 'cfop' ), false !== ( $item['is_active'] ?? true ), $text( 'code' ), $text( 'description' ), $text( 'unit_price' ) );
	}

	/**
	 * Whether the item goes on an NFS-e.
	 */
	public function is_service(): bool {
		return self::SERVICE === $this->kind;
	}

	/**
	 * Fiscal codes an NF-e needs and the item does not have.
	 *
	 * @return list<string>
	 */
	public function missing(): array {
		return array_keys(
			array_filter(
				array(
					'NCM'  => $this->ncm,
					'CFOP' => $this->cfop,
				),
				static fn ( string $code ): bool => '' === $code
			)
		);
	}
}
