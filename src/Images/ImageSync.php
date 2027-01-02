<?php
/**
 * Sync of the images of one product.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Images;

use Closure;
use Stackin\WooCommerce\Connection\Api;
use Stackin\WooCommerce\Vendor\Stackin\Errors\ApiError;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Makes the images of a product and of its item at Stackin the same. Each side only loses the images that came from the other one.
 *
 * @phpstan-type Images array<string, array<array-key, mixed>>
 */
final class ImageSync {

	private const TIMEOUT = 30;

	/**
	 * Takes its collaborators.
	 *
	 * @param Api   $api     Calls to the API.
	 * @param Media $media   Images of the store.
	 * @param int   $seconds How long one run starts new transfers.
	 */
	public function __construct(
		private readonly Api $api,
		private readonly Media $media,
		private readonly int $seconds = 20
	) {}

	/**
	 * Syncs a product both ways.
	 *
	 * @param WC_Product $product    Product.
	 * @param string     $item_id    Id of its item at Stackin.
	 * @param string     $account_id Id of the store at Stackin.
	 * @param bool       $continues  Whether it goes on with a run that ended by time, and skips what that run could not sync.
	 * @return bool Whether images are left for another run.
	 * @throws ApiError When Stackin does not take requests now.
	 */
	public function run( WC_Product $product, string $item_id, string $account_id, bool $continues = false ): bool {
		$state   = ImageState::of( $product, $item_id );
		$problem = $this->problem_of( $item_id, "woocommerce:{$account_id}:product:{$product->get_id()}" );

		if ( '' !== $problem ) {
			$state->stop( $product, $problem );

			return false;
		}

		$gallery = $this->call( static fn ( ImageClient $client ): array => $client->gallery( $item_id ) );

		if ( true !== ( $gallery['enabled'] ?? null ) ) {
			$state->stop( $product, ImageError::UNAVAILABLE );

			return false;
		}

		$deadline = time() + $this->seconds;
		$images   = self::images( $gallery );
		$before   = array_keys( $images );

		if ( ! $continues ) {
			$state->refused = array();
		}

		$this->forget( $product, $state, $images, $account_id );
		$this->match( $product, $state, $images, $account_id );
		$this->withdraw( $product, $state, $images, $account_id );
		$state->save( $product );

		$is_over = $this->send( $product, $state, $images, $account_id, (int) ( $gallery['max_images'] ?? 0 ), $deadline )
			&& $this->receive( $product, $state, $images, $account_id, $deadline );

		if ( ! $is_over ) {
			return true;
		}

		$this->withdraw( $product, $state, $images, $account_id );

		if ( array_keys( $images ) !== $before ) {
			$images = self::images( $this->call( static fn ( ImageClient $client ): array => $client->gallery( $item_id ) ) );
		}

		$this->align_primary( $product, $state, $images, $account_id );

		$current     = Media::fresh( $product->get_id() );
		$state->seen = null === $current ? array() : Media::of( $current );
		$state->save( $product );

		return false;
	}

	/**
	 * Why an item cannot be synced, empty when it can. Only the store that added the item touches its images.
	 *
	 * @param string $item_id   Id of the item.
	 * @param string $reference Reference the product gives to its item.
	 * @throws ApiError When Stackin does not take requests now.
	 */
	private function problem_of( string $item_id, string $reference ): string {
		try {
			$item = $this->call( static fn ( ImageClient $client ): array => $client->item( $item_id ) );
		} catch ( ApiError $error ) {
			if ( 404 === $error->statusCode ) {
				return ImageError::ITEM_GONE;
			}

			throw $error;
		}

		return ( $item['external_reference'] ?? null ) === $reference ? '' : ImageError::OTHER_ITEM;
	}

	/**
	 * Drops the pairs that one side ended. An image of Stackin removed there leaves the product. An image that left the product or got another file goes away at Stackin in the next step when this store sent it, and otherwise stays there without coming back.
	 *
	 * @param WC_Product                             $product    Product.
	 * @param ImageState                             $state      State of the product.
	 * @param array<string, array<array-key, mixed>> $images     Images of the item.
	 * @param string                                 $account_id Id of the store at Stackin.
	 */
	private function forget( WC_Product $product, ImageState $state, array $images, string $account_id ): void {
		$attachments = Media::of( $product );
		$state->left = array_values( array_intersect( $state->left, array_keys( $images ) ) );

		foreach ( $state->pairs as $attachment => $pair ) {
			$is_here     = in_array( $attachment, $attachments, true );
			$is_imported = Media::origin( $attachment ) === $pair['image'];
			$image       = $images[ $pair['image'] ] ?? null;

			if ( $is_here && $is_imported && null === $image ) {
				Media::remove( $product->get_id(), $attachment );
				unset( $state->pairs[ $attachment ] );

				if ( ( $state->primary['attachment'] ?? 0 ) === $attachment ) {
					self::follow_main( $product->get_id(), $state );
				}

				continue;
			}

			if ( $is_here && ( $is_imported || ! self::is_replaced( $attachment, $pair['checksum'] ) ) ) {
				continue;
			}

			unset( $state->pairs[ $attachment ] );

			if ( null !== $image && ! self::is_ours( $image, $account_id ) ) {
				$state->left[] = $pair['image'];
			}
		}
	}

	/**
	 * Pairs the attachments whose image is already at Stackin, as after a lost answer or a new connection.
	 *
	 * @param WC_Product                             $product    Product.
	 * @param ImageState                             $state      State of the product.
	 * @param array<string, array<array-key, mixed>> $images     Images of the item.
	 * @param string                                 $account_id Id of the store at Stackin.
	 */
	private function match( WC_Product $product, ImageState $state, array $images, string $account_id ): void {
		foreach ( self::unpaired( $product->get_id(), $state ) as $attachment ) {
			$origin    = Media::origin( $attachment );
			$checksum  = Media::checksum( $attachment );
			$reference = self::reference( $account_id, $attachment );

			foreach ( $images as $image_id => $image ) {
				$is_same = $origin === $image_id
					|| ( self::is_ours( $image, $account_id ) && $image['external_reference'] === $reference )
					|| ( '' !== $checksum && ( $image['checksum'] ?? '' ) === $checksum );

				if ( $is_same ) {
					$state->pair( $attachment, $image_id );

					break;
				}
			}
		}
	}

	/**
	 * Removes at Stackin the images this store sent and the product does not have any more. The old file of an attachment stays until the new one is there.
	 *
	 * @param WC_Product                             $product    Product.
	 * @param ImageState                             $state      State of the product.
	 * @param array<string, array<array-key, mixed>> $images     Images of the item.
	 * @param string                                 $account_id Id of the store at Stackin.
	 */
	private function withdraw( WC_Product $product, ImageState $state, array &$images, string $account_id ): void {
		$waiting = self::unpaired( $product->get_id(), $state );

		foreach ( $images as $image_id => $image ) {
			if ( self::is_ours( $image, $account_id ) && ! $state->knows( $image_id ) && ! in_array( self::attachment_in( $image ), $waiting, true ) ) {
				$this->remove( $state, $images, $image_id );
			}
		}
	}

	/**
	 * Removes one image at Stackin.
	 *
	 * @param ImageState                             $state    State of the product.
	 * @param array<string, array<array-key, mixed>> $images   Images of the item.
	 * @param string                                 $image_id Id of the image.
	 */
	private function remove( ImageState $state, array &$images, string $image_id ): void {
		$key = "image:{$image_id}";

		$this->attempt( $state, $key, fn () => $this->call( static fn ( ImageClient $client ) => $client->delete( $state->item_id, $image_id ) ) );

		if ( ! isset( $state->refused[ $key ] ) ) {
			unset( $images[ $image_id ] );
		}
	}

	/**
	 * Makes room in a full item for the new file of an attachment, by removing its old one.
	 *
	 * @param ImageState                             $state      State of the product.
	 * @param array<string, array<array-key, mixed>> $images     Images of the item.
	 * @param string                                 $account_id Id of the store at Stackin.
	 * @param int                                    $attachment Id of the attachment.
	 */
	private function make_room( ImageState $state, array &$images, string $account_id, int $attachment ): void {
		foreach ( $images as $image_id => $image ) {
			if ( self::is_ours( $image, $account_id ) && self::attachment_in( $image ) === $attachment && ! $state->knows( $image_id ) ) {
				$this->remove( $state, $images, $image_id );
			}
		}
	}

	/**
	 * Sends the images that only the store has.
	 *
	 * @param WC_Product                             $product    Product.
	 * @param ImageState                             $state      State of the product.
	 * @param array<string, array<array-key, mixed>> $images     Images of the item.
	 * @param string                                 $account_id Id of the store at Stackin.
	 * @param int                                    $limit      Most images the item takes.
	 * @param int                                    $deadline   When the run stops.
	 * @return bool Whether it got to the end.
	 */
	private function send( WC_Product $product, ImageState $state, array &$images, string $account_id, int $limit, int $deadline ): bool {
		foreach ( self::unpaired( $product->get_id(), $state ) as $attachment ) {
			$key = "attachment:{$attachment}";

			if ( isset( $state->refused[ $key ] ) ) {
				continue;
			}

			if ( time() >= $deadline ) {
				$state->save( $product );

				return false;
			}

			$this->attempt(
				$state,
				$key,
				function () use ( $state, &$images, $account_id, $attachment, $limit ): void {
					$url = Media::address( $attachment );

					if ( count( $images ) >= $limit ) {
						$this->make_room( $state, $images, $account_id, $attachment );
					}

					if ( count( $images ) >= $limit && ! self::has_unknown( $state, $images, $account_id ) ) {
						throw new ImageError( 'limit' );
					}

					$reference = self::reference( $account_id, $attachment );
					$image     = $this->call( static fn ( ImageClient $client ): array => $client->add( $state->item_id, $url, $reference ) );
					$image_id  = (string) ( $image['id'] ?? '' );

					if ( '' === $image_id ) {
						throw new ImageError( 'refused' );
					}

					$images[ $image_id ] = $image;
					$state->pair( $attachment, $image_id );
				}
			);
			$state->save( $product );
		}

		return true;
	}

	/**
	 * Brings the images that only Stackin has.
	 *
	 * @param WC_Product                             $product    Product.
	 * @param ImageState                             $state      State of the product.
	 * @param array<string, array<array-key, mixed>> $images     Images of the item.
	 * @param string                                 $account_id Id of the store at Stackin.
	 * @param int                                    $deadline   When the run stops.
	 * @return bool Whether it got to the end.
	 */
	private function receive( WC_Product $product, ImageState $state, array $images, string $account_id, int $deadline ): bool {
		foreach ( $images as $image_id => $image ) {
			$key = "image:{$image_id}";

			if ( isset( $state->refused[ $key ] ) || $state->knows( $image_id ) || self::is_ours( $image, $account_id ) ) {
				continue;
			}

			if ( time() >= $deadline ) {
				$state->save( $product );

				return false;
			}

			$this->attempt(
				$state,
				$key,
				function () use ( $product, $state, $image, $image_id ): void {
					$attachment = $this->media->import( $image, $product );
					Media::add( $product->get_id(), $attachment );
					$state->pair( $attachment, $image_id );

					if ( null === $state->primary || ! isset( $state->pairs[ $state->primary['attachment'] ] ) ) {
						self::follow_main( $product->get_id(), $state, $attachment );
					}
				}
			);
			$state->save( $product );
		}

		return true;
	}

	/**
	 * Takes the main image to the side where it did not change. When both changed, the one of the store stays. What waits for an image that failed is decided when that image arrives.
	 *
	 * @param WC_Product                             $product    Product.
	 * @param ImageState                             $state      State of the product.
	 * @param array<string, array<array-key, mixed>> $images     Images of the item.
	 * @param string                                 $account_id Id of the store at Stackin.
	 */
	private function align_primary( WC_Product $product, ImageState $state, array $images, string $account_id ): void {
		$current = Media::fresh( $product->get_id() );
		$primary = self::primary_of( $images );

		if ( null === $current || '' === $primary ) {
			return;
		}

		$featured = (int) $current->get_image_id( 'edit' );
		$here     = $state->attachment_of( $primary, Media::of( $current ) );
		$there    = $state->pairs[ $featured ]['image'] ?? '';
		$last     = $state->primary;

		$was_kept      = null !== $last && $last['attachment'] === $featured;
		$is_last_there = null !== $last && isset( $images[ $last['image'] ] );
		$chosen_there  = $was_kept && $is_last_there && $last['image'] !== $primary;
		$chosen_here   = null === $last ? self::are_ours( $images, $account_id ) : ! $chosen_there && ( ! $was_kept || ! $is_last_there );
		$is_misaligned = isset( $images[ $there ] ) && $there !== $primary;

		if ( null !== $here && ( 0 === $featured || ( $is_misaligned && $chosen_there ) ) ) {
			Media::feature( $product->get_id(), $here );
			$featured = $here;
		} elseif ( $is_misaligned && $chosen_here ) {
			$this->call( static fn ( ImageClient $client ) => $client->set_primary( $state->item_id, $there ) );
			$primary = $there;
		} elseif ( '' === $there || ( $is_misaligned && $chosen_there ) ) {
			return;
		}

		$state->primary = array(
			'attachment' => $featured,
			'image'      => $primary,
		);
	}

	/**
	 * Records that the plugin itself chose the main image of a product, so that the choice made at Stackin still counts.
	 *
	 * @param int        $product_id Id of the product.
	 * @param ImageState $state      State of the product.
	 * @param int|null   $expected   Attachment that has to be the main image, null for any.
	 */
	private static function follow_main( int $product_id, ImageState $state, ?int $expected = null ): void {
		$product  = Media::fresh( $product_id );
		$featured = null === $product ? 0 : (int) $product->get_image_id( 'edit' );
		$image_id = $state->pairs[ $featured ]['image'] ?? '';

		if ( null !== $expected && $expected !== $featured ) {
			return;
		}

		$state->primary = '' === $image_id ? null : array(
			'attachment' => $featured,
			'image'      => $image_id,
		);
	}

	/**
	 * Runs a step of one image and keeps why it failed. What may work later ends the run.
	 *
	 * @param ImageState       $state State of the product.
	 * @param string           $key   Attachment or image of the step.
	 * @param Closure(): mixed $step  What to do.
	 * @throws ApiError When Stackin does not take requests now.
	 */
	private function attempt( ImageState $state, string $key, Closure $step ): void {
		try {
			$step();
		} catch ( ImageError $error ) {
			$state->refused[ $key ] = $error->reason;
		} catch ( ApiError $error ) {
			if ( in_array( $error->statusCode, array( 401, 429 ), true ) || $error->statusCode >= 500 ) {
				throw $error;
			}

			if ( 'ITEM_IMAGE_NOT_FOUND' !== $error->errorCode ) {
				$state->refused[ $key ] = ImageError::of_api( $error );
			}
		}
	}

	/**
	 * Makes one call to the image routes.
	 *
	 * @template R
	 * @param Closure(ImageClient): R $operation Makes the request.
	 * @return R
	 */
	private function call( Closure $operation ): mixed {
		return $this->api->call( ImageClient::class, $operation, self::TIMEOUT );
	}

	/**
	 * Attachments of a product that have no image at Stackin yet.
	 *
	 * @param int        $product_id Id of the product.
	 * @param ImageState $state      State of the product.
	 * @return list<int>
	 */
	private static function unpaired( int $product_id, ImageState $state ): array {
		$product = Media::fresh( $product_id );

		return null === $product ? array() : array_values( array_diff( Media::of( $product ), array_keys( $state->pairs ) ) );
	}

	/**
	 * Whether the item has an image that came from somewhere else and has no attachment yet. One of them may be the same file that the store sends.
	 *
	 * @param ImageState                             $state      State of the product.
	 * @param array<string, array<array-key, mixed>> $images     Images of the item.
	 * @param string                                 $account_id Id of the store at Stackin.
	 */
	private static function has_unknown( ImageState $state, array $images, string $account_id ): bool {
		foreach ( $images as $image_id => $image ) {
			if ( ! $state->knows( $image_id ) && ! self::is_ours( $image, $account_id ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether this store sent every image of an item.
	 *
	 * @param array<string, array<array-key, mixed>> $images     Images of the item.
	 * @param string                                 $account_id Id of the store at Stackin.
	 */
	private static function are_ours( array $images, string $account_id ): bool {
		return array() === array_filter( $images, static fn ( array $image ): bool => ! self::is_ours( $image, $account_id ) );
	}

	/**
	 * Attachment that the reference of an image names.
	 *
	 * @param array<array-key, mixed> $image Image that this store sent.
	 */
	private static function attachment_in( array $image ): int {
		return (int) ( explode( ':', (string) $image['external_reference'] )[1] ?? 0 );
	}

	/**
	 * Id of the primary image of an item, empty when it has none.
	 *
	 * @param array<string, array<array-key, mixed>> $images Images of the item.
	 */
	private static function primary_of( array $images ): string {
		foreach ( $images as $image_id => $image ) {
			if ( true === ( $image['is_primary'] ?? null ) ) {
				return $image_id;
			}
		}

		return '';
	}

	/**
	 * Images of an answer, by id and in the order of the gallery.
	 *
	 * @param array<array-key, mixed> $gallery Answer of the API.
	 * @return array<string, array<array-key, mixed>>
	 */
	private static function images( array $gallery ): array {
		$images = array_filter( is_array( $gallery['data'] ?? null ) ? $gallery['data'] : array(), static fn ( mixed $image ): bool => is_array( $image ) && is_string( $image['id'] ?? null ) );

		return array_column( $images, null, 'id' );
	}

	/**
	 * Whether the file of an attachment is another one since the last sync. A file that is not on this server counts as the same.
	 *
	 * @param int    $attachment Id of the attachment.
	 * @param string $last       Checksum after the last sync.
	 */
	private static function is_replaced( int $attachment, string $last ): bool {
		$checksum = Media::checksum( $attachment );

		return '' !== $checksum && '' !== $last && $checksum !== $last;
	}

	/**
	 * Whether this store sent an image.
	 *
	 * @param array<array-key, mixed> $image      Image of the API.
	 * @param string                  $account_id Id of the store at Stackin.
	 */
	private static function is_ours( array $image, string $account_id ): bool {
		return ImageClient::SOURCE === ( $image['source'] ?? '' ) && str_starts_with( (string) ( $image['external_reference'] ?? '' ), "{$account_id}:" );
	}

	/**
	 * Reference of an attachment at Stackin, which changes with its file.
	 *
	 * @param string $account_id Id of the store at Stackin.
	 * @param int    $attachment Id of the attachment.
	 */
	private static function reference( string $account_id, int $attachment ): string {
		$checksum = Media::checksum( $attachment );
		$version  = '' === $checksum ? hash( 'sha256', (string) wp_get_attachment_url( $attachment ) ) : $checksum;

		return "{$account_id}:{$attachment}:" . substr( $version, 0, 16 );
	}
}
