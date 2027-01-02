<?php
/**
 * Images of the products in the media library.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Images;

use Stackin\WooCommerce\Panel\Panel;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the images of a product, saves the ones of Stackin and changes the gallery. It never deletes a file.
 */
final class Media {

	public const ORIGIN_META = '_stackin_image_id';

	private const MAX_PIXELS = array(
		'image/jpeg' => 4096 * 4096,
		'image/png'  => 4096 * 4096,
		'image/webp' => 2048 * 2048,
	);
	private const SIZES      = array( '2048x2048', '1536x1536', 'large' );

	/**
	 * Whether the plugin itself is saving a product.
	 *
	 * @var bool
	 */
	private static bool $is_saving = false;

	/**
	 * Takes the download.
	 *
	 * @param ImageDownload $download Fetches the images of Stackin.
	 */
	public function __construct( private readonly ImageDownload $download ) {}

	/**
	 * Whether the plugin itself is saving a product, which asks for no sync.
	 */
	public static function is_saving(): bool {
		return self::$is_saving;
	}

	/**
	 * Attachments of a product, the main image first.
	 *
	 * @param WC_Product $product Product.
	 * @return list<int>
	 */
	public static function of( WC_Product $product ): array {
		$ids = array_unique( array_map( 'intval', array( $product->get_image_id( 'edit' ), ...$product->get_gallery_image_ids( 'edit' ) ) ) );

		return array_values( array_filter( $ids, static fn ( int $id ): bool => $id > 0 && 'attachment' === get_post_type( $id ) ) );
	}

	/**
	 * SHA-256 of the file of an attachment, empty when the file is not on this server.
	 *
	 * @param int $attachment Id of the attachment.
	 */
	public static function checksum( int $attachment ): string {
		$file = get_attached_file( $attachment );

		return is_string( $file ) && is_file( $file ) && is_readable( $file ) ? (string) hash_file( 'sha256', $file ) : '';
	}

	/**
	 * Id of the image of Stackin that an attachment came from, empty for an image of the store.
	 *
	 * @param int $attachment Id of the attachment.
	 */
	public static function origin( int $attachment ): string {
		$origin = get_post_meta( $attachment, self::ORIGIN_META, true );

		return is_string( $origin ) ? $origin : '';
	}

	/**
	 * Public address of an attachment, in the largest size that Stackin takes.
	 *
	 * @param int $attachment Id of the attachment.
	 * @throws ImageError When Stackin cannot take the image.
	 */
	public static function address( int $attachment ): string {
		$limit = self::MAX_PIXELS[ (string) get_post_mime_type( $attachment ) ] ?? null;

		if ( null === $limit ) {
			throw new ImageError( 'type' );
		}

		$url = self::fitting( $attachment, $limit );
		$url = (string) preg_replace_callback( '/[^\x21-\x7E]/', static fn ( array $found ): string => rawurlencode( $found[0] ), $url );

		if ( ! Panel::is_public( $url ) ) {
			throw new ImageError( 'not_public' );
		}

		return $url;
	}

	/**
	 * Saves an image of Stackin in the media library, once.
	 *
	 * @param array<array-key, mixed> $image   Image of the API.
	 * @param WC_Product              $product Product that gets it.
	 * @return int Id of the attachment.
	 * @throws ImageError When the image cannot be downloaded or saved.
	 */
	public function import( array $image, WC_Product $product ): int {
		$image_id = (string) $image['id'];
		$known    = self::imported( $image_id );

		if ( null !== $known ) {
			self::finish( $known );

			return $known;
		}

		$found  = $this->download->fetch( (string) ( $image['url'] ?? '' ), (string) ( $image['checksum'] ?? '' ) );
		$name   = sanitize_title( $product->get_name(), 'stackin' ) . '-' . substr( hash( 'sha256', $image_id ), 0, 8 ) . '.' . ImageDownload::EXTENSIONS[ $found['type'] ];
		$upload = wp_upload_bits( $name, null, $found['body'] );

		if ( false !== $upload['error'] ) {
			throw new ImageError( 'not_saved' );
		}

		$attachment = wp_insert_attachment(
			array(
				'post_mime_type' => $found['type'],
				'post_title'     => wp_slash( $product->get_name() ),
				'post_status'    => 'inherit',
				'meta_input'     => array(
					self::ORIGIN_META          => $image_id,
					'_wp_attachment_image_alt' => wp_slash( wp_strip_all_tags( $product->get_name() ) ),
				),
			),
			$upload['file'],
			$product->get_id()
		);

		if ( 0 === $attachment ) {
			wp_delete_file( $upload['file'] );

			throw new ImageError( 'not_saved' );
		}

		self::finish( $attachment );

		return $attachment;
	}

	/**
	 * Puts an attachment at the end of the gallery of a product, or as its main image when it has none at all.
	 *
	 * @param int $product_id Id of the product.
	 * @param int $attachment Id of the attachment.
	 */
	public static function add( int $product_id, int $attachment ): void {
		self::change( $product_id, static fn ( int $main, array $gallery ): array => 0 === $main && array() === $gallery ? array( $attachment, array() ) : array( $main, $attachment === $main ? $gallery : array( ...$gallery, $attachment ) ) );
	}

	/**
	 * Takes an attachment out of a product. It stays in the media library, and the first image of the gallery takes the place of the main one.
	 *
	 * @param int $product_id Id of the product.
	 * @param int $attachment Id of the attachment.
	 */
	public static function remove( int $product_id, int $attachment ): void {
		self::change(
			$product_id,
			static function ( int $main, array $gallery ) use ( $attachment ): array {
				$left = array_values( array_diff( $gallery, array( $attachment ) ) );

				return $attachment === $main ? array( $left[0] ?? 0, array_slice( $left, 1 ) ) : array( $main, $left );
			}
		);
	}

	/**
	 * Makes an attachment the main image of a product. The one that leaves goes to the start of the gallery.
	 *
	 * @param int $product_id Id of the product.
	 * @param int $attachment Id of the attachment.
	 */
	public static function feature( int $product_id, int $attachment ): void {
		self::change( $product_id, static fn ( int $main, array $gallery ): array => array( $attachment, array_diff( array( $main, ...$gallery ), array( 0, $attachment ) ) ) );
	}

	/**
	 * The product as the database has it now.
	 *
	 * @param int $product_id Id of the product.
	 */
	public static function fresh( int $product_id ): ?WC_Product {
		clean_post_cache( $product_id );

		$product = wc_get_product( $product_id );

		return $product instanceof WC_Product ? $product : null;
	}

	/**
	 * Changes the images of a product as the database has them now, so that an edit made meanwhile stays.
	 *
	 * @param int                                                         $product_id Id of the product.
	 * @param callable(int, list<int>): array{0: int, 1: array<int, int>} $edit       New main image and gallery.
	 */
	private static function change( int $product_id, callable $edit ): void {
		$product = self::fresh( $product_id );

		if ( null === $product ) {
			return;
		}

		[ $main, $gallery ] = $edit( (int) $product->get_image_id( 'edit' ), array_values( array_map( 'intval', $product->get_gallery_image_ids( 'edit' ) ) ) );

		$product->set_image_id( 0 === $main ? '' : $main );
		$product->set_gallery_image_ids( array_values( array_unique( $gallery ) ) );

		self::$is_saving = true;

		try {
			$product->save();
		} finally {
			self::$is_saving = false;
		}
	}

	/**
	 * Creates the sizes of an imported image, unless it has them.
	 *
	 * @param int $attachment Id of the attachment.
	 */
	private static function finish( int $attachment ): void {
		$file = get_attached_file( $attachment );

		if ( false !== wp_get_attachment_metadata( $attachment ) || ! is_string( $file ) || ! is_file( $file ) ) {
			return;
		}

		require_once ABSPATH . 'wp-admin/includes/image.php';

		wp_update_attachment_metadata( $attachment, wp_generate_attachment_metadata( $attachment, $file ) );
	}

	/**
	 * Address of the full image, or of its largest copy within the limits.
	 *
	 * @param int $attachment Id of the attachment.
	 * @param int $limit      Most pixels that Stackin takes.
	 * @throws ImageError When no copy fits.
	 */
	private static function fitting( int $attachment, int $limit ): string {
		$full = wp_get_attachment_image_src( $attachment, 'full' );
		$file = get_attached_file( $attachment );
		$size = is_string( $file ) && is_file( $file ) ? wp_filesize( $file ) : 0;

		if ( false === $full ) {
			throw new ImageError( 'unreadable' );
		}

		if ( $full[1] * $full[2] <= $limit && $size <= ImageDownload::MAX_BYTES ) {
			return $full[0];
		}

		foreach ( self::SIZES as $name ) {
			$copy = wp_get_attachment_image_src( $attachment, $name );

			if ( false !== $copy && $copy[3] && $copy[1] * $copy[2] <= $limit ) {
				return $copy[0];
			}
		}

		throw new ImageError( 'too_large' );
	}

	/**
	 * Attachment that an image of Stackin already has, or null.
	 *
	 * @param string $image_id Id of the image.
	 */
	private static function imported( string $image_id ): ?int {
		$found = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => self::ORIGIN_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => $image_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);

		return $found[0] ?? null;
	}
}
