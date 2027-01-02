<?php
/**
 * Image that cannot be synced.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Images;

use RuntimeException;
use Stackin\WooCommerce\Vendor\Stackin\Errors\ApiError;

defined( 'ABSPATH' ) || exit;

/**
 * Why an image, or every image of a product, was not synced.
 */
final class ImageError extends RuntimeException {

	public const LIMIT          = 'limit';
	public const TOO_LARGE      = 'too_large';
	public const TYPE           = 'type';
	public const UNREADABLE     = 'unreadable';
	public const NOT_PUBLIC     = 'not_public';
	public const NOT_REACHED    = 'not_reached';
	public const NOT_DOWNLOADED = 'not_downloaded';
	public const NOT_SAVED      = 'not_saved';
	public const REFUSED        = 'refused';
	public const DENIED         = 'denied';
	public const OTHER_ITEM     = 'other_item';
	public const ITEM_GONE      = 'item_gone';
	public const UNAVAILABLE    = 'unavailable';

	/**
	 * Takes the reason.
	 *
	 * @param string $reason One of the class constants.
	 */
	public function __construct( public readonly string $reason ) {
		parent::__construct( "The image was not synced: {$reason}." );
	}

	/**
	 * Reason of a refusal of the API.
	 *
	 * @param ApiError $error Refusal.
	 */
	public static function of_api( ApiError $error ): string {
		return match ( $error->errorCode ) {
			'ITEM_IMAGE_LIMIT_REACHED'                   => self::LIMIT,
			'ITEM_IMAGE_TOO_LARGE', 'REQUEST_TOO_LARGE'  => self::TOO_LARGE,
			'ITEM_IMAGE_UNSUPPORTED_TYPE'                => self::TYPE,
			'ITEM_IMAGE_UNREADABLE'                      => self::UNREADABLE,
			'ITEM_IMAGE_URL_REFUSED'                     => self::NOT_PUBLIC,
			'ITEM_IMAGE_URL_UNREACHABLE'                 => self::NOT_REACHED,
			'ITEM_NOT_FOUND'                             => self::ITEM_GONE,
			default                                      => self::REFUSED,
		};
	}

	/**
	 * Text of a reason for the merchant.
	 *
	 * @param string $reason One of the class constants.
	 */
	public static function describe( string $reason ): string {
		return match ( $reason ) {
			self::LIMIT          => __( 'The item at Stackin already has as many images as it takes, so the others stay only in the store.', 'stackin-nfe-for-woocommerce' ),
			self::TOO_LARGE      => __( 'An image is larger than Stackin takes.', 'stackin-nfe-for-woocommerce' ),
			self::TYPE           => __( 'An image is of a type that Stackin does not take. Use JPEG, PNG or WebP, without animation.', 'stackin-nfe-for-woocommerce' ),
			self::UNREADABLE     => __( 'Stackin could not read an image. Save the file again and replace it.', 'stackin-nfe-for-woocommerce' ),
			self::NOT_PUBLIC     => __( 'Stackin cannot fetch an image from this site: it needs a public address with HTTPS.', 'stackin-nfe-for-woocommerce' ),
			self::NOT_REACHED    => __( 'Stackin did not receive an image from the address of this site. Check that the image opens without a password.', 'stackin-nfe-for-woocommerce' ),
			self::NOT_DOWNLOADED => __( 'An image of Stackin could not be downloaded, or is not the one Stackin described.', 'stackin-nfe-for-woocommerce' ),
			self::NOT_SAVED      => __( 'The media library of the store did not save an image of Stackin.', 'stackin-nfe-for-woocommerce' ),
			self::OTHER_ITEM     => __( 'The item at Stackin belongs to another product or to another store, so its images were not touched.', 'stackin-nfe-for-woocommerce' ),
			self::ITEM_GONE      => __( 'The item was deleted at Stackin. The product enters the catalog again when it is sold.', 'stackin-nfe-for-woocommerce' ),
			self::DENIED         => __( 'Stackin refused the request about the images of this product.', 'stackin-nfe-for-woocommerce' ),
			self::UNAVAILABLE    => __( 'Stackin is not taking images now. Try again later.', 'stackin-nfe-for-woocommerce' ),
			default              => __( 'Stackin refused an image.', 'stackin-nfe-for-woocommerce' ),
		};
	}
}
