<?php
/**
 * Characters of an NF-e.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Invoice;

defined( 'ABSPATH' ) || exit;

/**
 * An NF-e takes only Latin-1. Stackin converts a few typographic characters and refuses the others.
 */
final class Text {

	private const SUPPORTED = '/^[\x{00}-\x{FF}\x{2018}\x{2019}\x{201A}\x{201C}-\x{201E}\x{2013}\x{2014}\x{2212}\x{2026}\x{2022}\x{20AC}\x{2122}]*$/Du';

	/**
	 * Whether Stackin takes every character.
	 *
	 * @param string $text Text to check.
	 */
	public static function is_supported( string $text ): bool {
		return 1 === preg_match( self::SUPPORTED, $text );
	}

	/**
	 * Text in one line, cut at a length.
	 *
	 * @param string $text   Text to clean.
	 * @param int    $length Most characters to keep.
	 */
	public static function line( string $text, int $length ): string {
		return trim( mb_substr( trim( (string) preg_replace( '/\s+/u', ' ', $text ) ), 0, $length ) );
	}

	/**
	 * Text without the tags and the entities that a product or a payment method may have.
	 *
	 * @param string $text Text of WooCommerce.
	 */
	public static function plain( string $text ): string {
		return html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}
}
