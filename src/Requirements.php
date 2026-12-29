<?php
/**
 * Runtime requirements.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Tells whether the plugin can run on this site, and if not, why.
 */
final class Requirements {

	public const MIN_WOOCOMMERCE = '8.9';

	public const WOOCOMMERCE_INACTIVE = 'woocommerce_inactive';
	public const WOOCOMMERCE_OUTDATED = 'woocommerce_outdated';
	public const LIBRARIES_MISSING    = 'libraries_missing';

	/**
	 * Takes the facts of the site instead of reading them.
	 *
	 * @param string|null $woocommerce_version Active WooCommerce version, null when inactive.
	 * @param string      $libraries           Path of the bundled libraries' autoloader.
	 */
	public function __construct(
		private readonly ?string $woocommerce_version,
		private readonly string $libraries
	) {}

	/**
	 * Codes of the requirements this site does not meet.
	 *
	 * @return list<string>
	 */
	public function unmet(): array {
		$unmet = array();

		if ( null === $this->woocommerce_version ) {
			$unmet[] = self::WOOCOMMERCE_INACTIVE;
		} elseif ( version_compare( $this->woocommerce_version, self::MIN_WOOCOMMERCE, '<' ) ) {
			$unmet[] = self::WOOCOMMERCE_OUTDATED;
		}

		if ( ! is_readable( $this->libraries ) ) {
			$unmet[] = self::LIBRARIES_MISSING;
		}

		return $unmet;
	}

	/**
	 * The unmet requirements as text for the administrator.
	 *
	 * @return list<string>
	 */
	public function messages(): array {
		return array_map( array( $this, 'message' ), $this->unmet() );
	}

	/**
	 * Text of one unmet requirement.
	 *
	 * @param string $code One of the class constants.
	 */
	private function message( string $code ): string {
		return match ( $code ) {
			self::WOOCOMMERCE_INACTIVE => __( 'Stackin NF-e for WooCommerce needs WooCommerce to be active.', 'stackin-nfe-for-woocommerce' ),
			self::WOOCOMMERCE_OUTDATED => sprintf(
				/* translators: %s: minimum WooCommerce version. */
				__( 'Stackin NF-e for WooCommerce needs WooCommerce %s or later.', 'stackin-nfe-for-woocommerce' ),
				self::MIN_WOOCOMMERCE
			),
			default => __( 'Stackin NF-e for WooCommerce is incomplete: its bundled libraries are missing. Install it again from the release package.', 'stackin-nfe-for-woocommerce' ),
		};
	}
}
