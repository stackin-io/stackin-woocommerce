<?php
/**
 * What the last syncs of the images of a product left.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Images;

use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Which attachment is which image of Stackin, kept in the product. It is what keeps a repeated sync from adding an image again.
 *
 * @phpstan-type Pair array{image: string, checksum: string}
 */
final class ImageState {

	public const META          = '_stackin_images';
	public const PROBLEMS_META = '_stackin_image_problems';

	/**
	 * Takes the parts.
	 *
	 * @param string                                     $item_id Id of the item at Stackin.
	 * @param array<int, Pair>                           $pairs   Image of Stackin and checksum of the file, by attachment.
	 * @param array{attachment: int, image: string}|null $primary Main image on each side after the last sync.
	 * @param list<int>                                  $seen    Attachments of the product after the last sync.
	 * @param list<string>                               $left    Images of Stackin that the product had and lost in the store, which do not come back.
	 * @param array<string, string>                      $refused Reason of each image that failed in this sync.
	 */
	public function __construct(
		public readonly string $item_id,
		public array $pairs = array(),
		public ?array $primary = null,
		public array $seen = array(),
		public array $left = array(),
		public array $refused = array()
	) {}

	/**
	 * State of a product for an item. Another item, as after a change of company or environment, starts from nothing.
	 *
	 * @param WC_Product $product Product.
	 * @param string     $item_id Id of the item at Stackin.
	 */
	public static function of( WC_Product $product, string $item_id ): self {
		$kept = $product->get_meta( self::META );

		if ( ! is_array( $kept ) || ( $kept['item'] ?? '' ) !== $item_id ) {
			return new self( $item_id );
		}

		return new self( $item_id, $kept['pairs'] ?? array(), $kept['primary'] ?? null, $kept['seen'] ?? array(), $kept['left'] ?? array(), $kept['refused'] ?? array() );
	}

	/**
	 * Keeps the state in the product.
	 *
	 * @param WC_Product $product Product.
	 */
	public function save( WC_Product $product ): void {
		$product->update_meta_data(
			self::META,
			array(
				'item'    => $this->item_id,
				'pairs'   => $this->pairs,
				'primary' => $this->primary,
				'seen'    => $this->seen,
				'left'    => $this->left,
				'refused' => $this->refused,
			)
		);

		if ( array() === $this->refused ) {
			$product->delete_meta_data( self::PROBLEMS_META );
		} else {
			$product->update_meta_data( self::PROBLEMS_META, array_values( array_unique( $this->refused ) ) );
		}

		$product->save_meta_data();
	}

	/**
	 * Keeps why no image of a product could be synced. The product waits for another change of its images, or for the merchant.
	 *
	 * @param WC_Product $product Product.
	 * @param string     $reason  Constant of ImageError.
	 */
	public function stop( WC_Product $product, string $reason ): void {
		$this->refused = array( 'product' => $reason );
		$this->seen    = Media::of( $product );
		$this->save( $product );
	}

	/**
	 * Why the images of a product were not synced.
	 *
	 * @param WC_Product $product Product.
	 * @return list<string>
	 */
	public static function problems( WC_Product $product ): array {
		$problems = $product->get_meta( self::PROBLEMS_META );

		return is_array( $problems ) ? array_values( array_filter( $problems, 'is_string' ) ) : array();
	}

	/**
	 * Attachment that is an image of Stackin, among the ones given, or null.
	 *
	 * @param string    $image_id    Id of the image.
	 * @param list<int> $attachments Attachments of the product.
	 */
	public function attachment_of( string $image_id, array $attachments ): ?int {
		foreach ( $attachments as $attachment ) {
			if ( ( $this->pairs[ $attachment ]['image'] ?? '' ) === $image_id ) {
				return $attachment;
			}
		}

		return null;
	}

	/**
	 * Whether the product has an image of Stackin, or had it and lost it in the store.
	 *
	 * @param string $image_id Id of the image.
	 */
	public function knows( string $image_id ): bool {
		return in_array( $image_id, array( ...array_column( $this->pairs, 'image' ), ...$this->left ), true );
	}

	/**
	 * Makes an attachment and an image of Stackin the same one.
	 *
	 * @param int    $attachment Id of the attachment.
	 * @param string $image_id   Id of the image.
	 */
	public function pair( int $attachment, string $image_id ): void {
		$this->pairs[ $attachment ] = array(
			'image'    => $image_id,
			'checksum' => Media::checksum( $attachment ),
		);
		$this->left                 = array_values( array_diff( $this->left, array( $image_id ) ) );
	}
}
