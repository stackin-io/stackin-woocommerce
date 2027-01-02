<?php
/**
 * Images of a product and of its item.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests\Images;

use Stackin\WooCommerce\Connection\Api;
use Stackin\WooCommerce\Images\ImageDownload;
use Stackin\WooCommerce\Images\ImageError;
use Stackin\WooCommerce\Images\ImageState;
use Stackin\WooCommerce\Images\ImageSync;
use Stackin\WooCommerce\Images\Media;
use Stackin\WooCommerce\Tests\Support\ConnectionKit;
use Stackin\WooCommerce\Tests\Support\FakeGallery;
use Stackin\WooCommerce\Tests\Support\OrderFactory;
use Stackin\WooCommerce\Vendor\Stackin\Errors\ApiError;
use WC_Product;
use WP_UnitTestCase;

/**
 * Covers ImageSync, Media and ImageState.
 */
final class ImageSyncTest extends WP_UnitTestCase {

	private const ACCOUNT = 'loja';

	/**
	 * Images at Stackin.
	 *
	 * @var FakeGallery
	 */
	private FakeGallery $gallery;

	/**
	 * Calls to the fake gallery.
	 *
	 * @var Api
	 */
	private Api $api;

	/**
	 * Puts the store on a public address, in front of an empty gallery.
	 */
	public function set_up(): void {
		parent::set_up();

		$kit = new ConnectionKit();
		$kit->connect();
		$this->gallery = new FakeGallery();
		$this->gallery->install();
		$this->api = new Api( $kit->store, $kit->lock, $this->gallery->attach( ... ) );

		add_filter( 'wp_get_attachment_url', static fn ( string $url ): string => (string) preg_replace( '#^https?://[^/]+#', 'https://loja.example.com', $url ) );
	}

	/**
	 * Removes the files of the test.
	 */
	public function tear_down(): void {
		$this->remove_added_uploads();
		parent::tear_down();
	}

	/**
	 * The main image goes first, each one with its address and reference, and a second run sends nothing.
	 */
	public function test_sends_the_images_of_the_store_once(): void {
		[ $main, $other ] = array( $this->attachment( 1 ), $this->attachment( 2 ) );
		$product          = $this->product( $main, array( $other ) );

		$this->sync( $product );
		$this->sync( $product );

		$this->assertCount( 2, $this->gallery->sent );
		$this->assertSame( 'woocommerce', $this->gallery->sent[0]['source'] );
		$this->assertStringStartsWith( 'https://loja.example.com/', $this->gallery->sent[0]['url'] );
		$this->assertStringStartsWith( "loja:{$main}:", $this->gallery->sent[0]['external_reference'] );
		$this->assertStringStartsWith( "loja:{$other}:", $this->gallery->sent[1]['external_reference'] );
		$this->assertSame( array( $main, $other ), $this->images_of( $product ) );
		$this->assertSame( array(), $this->gallery->downloads );
	}

	/**
	 * The images of Stackin enter the media library and the product, the primary one as the main image, and a second run brings nothing.
	 */
	public function test_brings_the_images_of_stackin_once(): void {
		$product = $this->product();
		$first   = $this->gallery->add( self::png( 1 ) );
		$second  = $this->gallery->add( self::png( 2 ) );
		$this->gallery->choose( $second );

		$this->sync( $product );
		$this->sync( $product );

		$images = $this->images_of( $product );
		$this->assertSame( array( $second, $first ), array_map( array( Media::class, 'origin' ), $images ) );
		$this->assertSame( 'image/png', get_post_mime_type( $images[0] ) );
		$this->assertSame( 'Camiseta', get_post_meta( $images[0], '_wp_attachment_image_alt', true ) );
		$this->assertCount( 2, $this->gallery->downloads );
		$this->assertSame( array(), $this->gallery->changes() );
	}

	/**
	 * Both sides end with the images of both, and each keeps its main image.
	 */
	public function test_joins_the_images_of_both_sides(): void {
		$main    = $this->attachment( 1 );
		$product = $this->product( $main );
		$there   = $this->gallery->add( self::png( 2 ) );

		$this->sync( $product );
		$this->sync( $product );

		$this->assertCount( 2, $this->images_of( $product ) );
		$this->assertCount( 2, $this->gallery->images );
		$this->assertSame( $main, $this->images_of( $product )[0] );
		$this->assertSame( $there, $this->gallery->primary() );
	}

	/**
	 * The same file on both sides is one image.
	 */
	public function test_recognizes_the_same_file(): void {
		$product = $this->product( $this->attachment( 1 ) );
		$this->gallery->add( self::png( 1 ) );

		$this->sync( $product );

		$this->assertCount( 1, $this->gallery->images );
		$this->assertCount( 1, $this->images_of( $product ) );
		$this->assertSame( array(), $this->gallery->downloads );
	}

	/**
	 * The same file is recognized in a full item too, and the others stay in the store.
	 */
	public function test_recognizes_the_same_file_in_a_full_item(): void {
		$product = $this->product( $this->attachment( 10 ), array( $this->attachment( 11 ) ) );
		array_map( fn ( int $seed ): string => $this->gallery->add( self::png( $seed ) ), range( 1, 10 ) );

		$this->sync( $product );

		$this->assertCount( 10, $this->gallery->images );
		$this->assertCount( 11, $this->images_of( $product ) );
		$this->assertSame( array( ImageError::LIMIT ), $this->problems( $product ) );
	}

	/**
	 * A product that lost its state finds its images again by their references.
	 */
	public function test_recognizes_its_images_without_the_state(): void {
		$product = $this->product( $this->attachment( 1 ) );
		$this->gallery->add( self::png( 2 ) );
		$this->sync( $product );
		$product = Media::fresh( $product->get_id() ) ?? $product;
		$product->delete_meta_data( ImageState::META );
		$product->save_meta_data();

		$this->sync( $product );

		$this->assertCount( 1, $this->gallery->sent );
		$this->assertCount( 1, $this->gallery->downloads );
		$this->assertCount( 2, $this->images_of( $product ) );
	}

	/**
	 * An image of the store that leaves the product leaves its item.
	 */
	public function test_removes_at_stackin_what_the_store_sent(): void {
		[ $main, $other ] = array( $this->attachment( 1 ), $this->attachment( 2 ) );
		$product          = $this->product( $main, array( $other ) );
		$this->sync( $product );

		$this->change( $product, $main, array() );
		$this->sync( $product );

		$this->assertCount( 1, $this->gallery->images );
		$this->assertStringStartsWith( "loja:{$main}:", $this->gallery->images[0]['external_reference'] );
	}

	/**
	 * An image of Stackin that leaves the product stays at Stackin, and does not come back.
	 */
	public function test_never_removes_at_stackin_what_the_store_did_not_send(): void {
		$product = $this->product();
		$this->gallery->add( self::png( 1 ) );
		$this->sync( $product );

		$this->change( $product, 0, array() );
		$this->sync( $product );
		$this->sync( $product );

		$this->assertSame( array(), $this->images_of( $product ) );
		$this->assertCount( 1, $this->gallery->images );
		$this->assertCount( 1, $this->gallery->downloads );
	}

	/**
	 * The same file that was already at Stackin stays there when it leaves the product, and does not come back.
	 */
	public function test_keeps_at_stackin_a_file_that_was_there_before(): void {
		$product = $this->product( $this->attachment( 1 ) );
		$this->gallery->add( self::png( 1 ) );
		$this->sync( $product );

		$this->change( $product, 0, array() );
		$this->sync( $product );

		$this->assertCount( 1, $this->gallery->images );
		$this->assertSame( array(), $this->gallery->downloads );
		$this->assertSame( array(), $this->images_of( $product ) );
	}

	/**
	 * An image removed at Stackin leaves the product when it came from there, and its file stays in the library.
	 */
	public function test_takes_out_of_the_product_what_stackin_removed(): void {
		$own     = $this->attachment( 2 );
		$product = $this->product( $own );
		$there   = $this->gallery->add( self::png( 1 ) );
		$this->sync( $product );
		$brought = $this->images_of( $product )[1];

		$this->gallery->remove( $there );
		$this->sync( $product );

		$this->assertSame( array( $own ), $this->images_of( $product ) );
		$this->assertFileExists( (string) get_attached_file( $brought ) );
	}

	/**
	 * An image of the store removed at Stackin stays in the store and is not sent again.
	 */
	public function test_keeps_in_the_store_what_the_store_added(): void {
		$main    = $this->attachment( 1 );
		$product = $this->product( $main );
		$this->sync( $product );

		$this->gallery->remove( $this->gallery->images[0]['id'] );
		$this->sync( $product );

		$this->assertSame( array( $main ), $this->images_of( $product ) );
		$this->assertCount( 1, $this->gallery->sent );
	}

	/**
	 * A new file in the same attachment replaces the image at Stackin, which stays the primary one.
	 */
	public function test_replaces_an_image_whose_file_changed(): void {
		[ $main, $other ] = array( $this->attachment( 1 ), $this->attachment( 2 ) );
		$product          = $this->product( $main, array( $other ) );
		$this->sync( $product );

		file_put_contents( (string) get_attached_file( $main ), self::png( 9 ) );
		$this->sync( $product );
		$this->sync( $product );

		$this->assertCount( 3, $this->gallery->sent );
		$this->assertCount( 2, $this->gallery->images );
		$this->assertSame( $main, $this->images_of( $product )[0] );
		$this->assertSame( hash( 'sha256', self::png( 9 ) ), $this->gallery->image( $this->gallery->primary() )['received'] );
	}

	/**
	 * Choosing another main image on one side changes the other one.
	 */
	public function test_follows_the_main_image(): void {
		[ $main, $other ] = array( $this->attachment( 1 ), $this->attachment( 2 ) );
		$product          = $this->product( $main, array( $other ) );
		$this->sync( $product );
		[ $first, $second ] = array_column( $this->gallery->images, 'id' );

		$this->change( $product, $other, array( $main ) );
		$this->sync( $product );
		$this->assertSame( $second, $this->gallery->primary() );

		$this->gallery->choose( $first );
		$this->sync( $product );
		$this->assertSame( array( $main, $other ), $this->images_of( $product ) );
		$this->assertSame( $first, $this->gallery->primary() );
	}

	/**
	 * The main image of the store becomes the primary one also when it was refused at first.
	 */
	public function test_sends_later_a_main_image_that_was_refused(): void {
		[ $main, $other ]        = array( $this->attachment( 1 ), $this->attachment( 2 ) );
		$product                 = $this->product( $main, array( $other ) );
		$this->gallery->refusals = array( array( 422, 'ITEM_IMAGE_URL_UNREACHABLE' ) );

		$this->sync( $product );
		$this->assertStringStartsWith( "loja:{$other}:", $this->gallery->image( $this->gallery->primary() )['external_reference'] );

		$this->sync( $product );
		$this->assertStringStartsWith( "loja:{$main}:", $this->gallery->image( $this->gallery->primary() )['external_reference'] );
		$this->assertSame( array( $main, $other ), $this->images_of( $product ) );
	}

	/**
	 * The primary image of Stackin becomes the main one also when its download failed at first.
	 */
	public function test_brings_later_a_primary_image_that_failed(): void {
		$product = $this->product();
		$first   = $this->gallery->add( self::png( 1 ) );
		$second  = $this->gallery->add( self::png( 2 ) );
		$this->gallery->choose( $second );
		$address = $this->gallery->image( $second )['url'];
		$file    = $this->gallery->files[ $address ];
		unset( $this->gallery->files[ $address ] );

		$this->sync( $product );
		$this->assertSame( array( $first ), array_map( array( Media::class, 'origin' ), $this->images_of( $product ) ) );
		$this->assertSame( $this->images_of( $product )[0], (int) $this->fresh( $product )->get_image_id() );

		$this->gallery->files[ $address ] = $file;
		$this->sync( $product );
		$this->assertSame( array( $second, $first ), array_map( array( Media::class, 'origin' ), $this->images_of( $product ) ) );
		$this->assertSame( $second, $this->gallery->primary() );
	}

	/**
	 * A product whose main image left at Stackin gets the next one of its gallery.
	 */
	public function test_never_leaves_a_gallery_without_a_main_image(): void {
		$product = $this->product();
		$there   = $this->gallery->add( self::png( 1 ) );
		$this->sync( $product );
		$own = $this->attachment( 2 );
		$this->change( $product, $this->images_of( $product )[0], array( $own ) );
		$this->sync( $product );

		$this->gallery->remove( $this->gallery->images[1]['id'] );
		$this->gallery->remove( $there );
		$this->sync( $product );

		$this->assertSame( $own, (int) $this->fresh( $product )->get_image_id() );
	}

	/**
	 * The old file stays at Stackin while the new one is refused.
	 */
	public function test_keeps_the_old_file_until_the_new_one_is_there(): void {
		$main    = $this->attachment( 1 );
		$product = $this->product( $main );
		$this->sync( $product );
		file_put_contents( (string) get_attached_file( $main ), self::png( 9 ) );
		$this->gallery->refusals = array( array( 422, 'ITEM_IMAGE_URL_UNREACHABLE' ) );

		$this->sync( $product );
		$this->assertCount( 1, $this->gallery->images );

		$this->sync( $product );
		$this->assertCount( 1, $this->gallery->images );
		$this->assertSame( hash( 'sha256', self::png( 9 ) ), $this->gallery->images[0]['received'] );
	}

	/**
	 * A filter that hides the gallery of a product does not empty it.
	 */
	public function test_keeps_a_gallery_that_a_filter_hides(): void {
		[ $main, $other ] = array( $this->attachment( 1 ), $this->attachment( 2 ) );
		$product          = $this->product( $main, array( $other ) );
		$this->gallery->add( self::png( 3 ) );
		add_filter( 'woocommerce_product_get_gallery_image_ids', '__return_empty_array' );

		$this->sync( $product );

		$this->assertCount( 2, $this->fresh( $product )->get_gallery_image_ids( 'edit' ) );
		$this->assertCount( 3, $this->gallery->images );
	}

	/**
	 * A large image goes in its largest copy that fits, and one without such a copy does not go.
	 */
	public function test_sends_a_copy_of_a_large_image(): void {
		$attachment = $this->attachment( 1 );
		$product    = $this->product( $attachment );
		$data       = array(
			'width'  => 5000,
			'height' => 5000,
			'file'   => _wp_relative_upload_path( (string) get_attached_file( $attachment ) ),
			'sizes'  => array(),
		);
		wp_update_attachment_metadata( $attachment, $data );
		$this->sync( $product );
		$this->assertSame( array( ImageError::TOO_LARGE ), $this->problems( $product ) );

		$data['sizes']['1536x1536'] = array(
			'file'      => 'foto-copia.png',
			'width'     => 1536,
			'height'    => 1536,
			'mime-type' => 'image/png',
		);
		file_put_contents( dirname( (string) get_attached_file( $attachment ) ) . '/foto-copia.png', self::png( 7 ) );
		wp_update_attachment_metadata( $attachment, $data );
		$this->sync( $product );
		$this->assertStringEndsWith( '/foto-copia.png', $this->gallery->sent[0]['url'] );
		$this->assertSame( array(), $this->problems( $product ) );
	}

	/**
	 * What does not fit the limit of the item stays in the store, and the merchant is told.
	 */
	public function test_stops_at_the_limit_of_the_item(): void {
		$attachments = array_map( array( $this, 'attachment' ), range( 1, 12 ) );
		$product     = $this->product( $attachments[0], array_slice( $attachments, 1 ) );

		$this->sync( $product );

		$this->assertCount( 10, $this->gallery->sent );
		$this->assertSame( array( ImageError::LIMIT ), $this->problems( $product ) );
		$this->assertCount( 12, $this->images_of( $product ) );
	}

	/**
	 * In a full item, a new file that cannot go does not take the old one away, and one that can takes its place.
	 */
	public function test_replaces_an_image_in_a_full_item(): void {
		$attachments = array_map( array( $this, 'attachment' ), range( 1, 10 ) );
		$product     = $this->product( $attachments[0], array_slice( $attachments, 1 ) );
		$file        = (string) get_attached_file( $attachments[3] );
		$this->sync( $product );

		$data = (array) wp_get_attachment_metadata( $attachments[3] );
		file_put_contents( $file, self::png( 30 ) );
		wp_update_attachment_metadata(
			$attachments[3],
			array(
				'width'  => 5000,
				'height' => 5000,
				'sizes'  => array(),
			) + $data
		);
		$this->sync( $product );
		$this->assertCount( 10, $this->gallery->images );
		$this->assertSame( array( ImageError::TOO_LARGE ), $this->problems( $product ) );

		file_put_contents( $file, self::png( 40 ) );
		wp_update_attachment_metadata( $attachments[3], $data );
		$this->sync( $product );
		$this->assertCount( 10, $this->gallery->images );
		$this->assertContains( hash( 'sha256', self::png( 40 ) ), array_column( $this->gallery->images, 'received' ) );
		$this->assertSame( array(), $this->problems( $product ) );
	}

	/**
	 * The choice made at Stackin stays when the old main image left the store in the meantime.
	 */
	public function test_follows_the_choice_of_stackin_after_the_main_image_left(): void {
		$product = $this->product( $this->attachment( 1 ) );
		$this->sync( $product );
		$this->gallery->add( self::png( 2 ) );
		$chosen = $this->gallery->add( self::png( 3 ) );
		$this->gallery->choose( $chosen );
		$this->change( $product, 0, array() );

		$this->sync( $product );

		$this->assertSame( $chosen, $this->gallery->primary() );
		$this->assertSame( $chosen, Media::origin( (int) $this->fresh( $product )->get_image_id() ) );
	}

	/**
	 * A refused image does not stop the next one, and its problem ends when it works.
	 */
	public function test_goes_on_after_a_refused_image(): void {
		$product                 = $this->product( $this->attachment( 1 ), array( $this->attachment( 2 ) ) );
		$this->gallery->refusals = array( array( 422, 'ITEM_IMAGE_URL_UNREACHABLE' ) );

		$this->sync( $product );
		$this->assertCount( 1, $this->gallery->images );
		$this->assertSame( array( ImageError::NOT_REACHED ), $this->problems( $product ) );

		$this->sync( $product );
		$this->assertCount( 2, $this->gallery->images );
		$this->assertSame( array(), $this->problems( $product ) );
	}

	/**
	 * A limit of requests ends the run, and the next one goes on from there.
	 */
	public function test_goes_on_later_after_too_many_requests(): void {
		$product                 = $this->product( $this->attachment( 1 ) );
		$this->gallery->refusals = array( array( 429, 'rate_limited' ) );

		try {
			$this->sync( $product );
			$this->fail( 'The refusal did not end the run.' );
		} catch ( ApiError $error ) {
			$this->assertSame( 429, $error->statusCode );
		}

		$this->sync( $product );
		$this->assertCount( 1, $this->gallery->images );
	}

	/**
	 * A run without time left says that there is more, and the next one ends it.
	 */
	public function test_leaves_the_rest_for_another_run(): void {
		$product = $this->product( $this->attachment( 1 ) );

		$this->assertTrue( $this->sync( $product, 0 ) );
		$this->assertSame( array(), $this->gallery->sent );
		$this->assertFalse( $this->sync( $product ) );
		$this->assertCount( 1, $this->gallery->sent );
	}

	/**
	 * A type that Stackin does not take, and a site without a public address, send nothing.
	 */
	public function test_sends_only_what_stackin_can_fetch(): void {
		$gif     = self::factory()->attachment->create_object(
			array(
				'file'           => 'a.gif',
				'post_mime_type' => 'image/gif',
			)
		);
		$product = $this->product( $gif );
		$this->sync( $product );
		$this->assertSame( array( ImageError::TYPE ), $this->problems( $product ) );

		$this->change( $product, $this->attachment( 1 ), array() );
		add_filter( 'wp_get_attachment_url', static fn ( string $url ): string => str_replace( 'loja.example.com', 'localhost', $url ), 20 );
		$this->sync( $product );
		$this->assertSame( array( ImageError::NOT_PUBLIC ), $this->problems( $product ) );
		$this->assertSame( array(), $this->gallery->sent );
	}

	/**
	 * A file that is not the one the API described stays out of the store.
	 */
	public function test_refuses_a_file_with_another_checksum(): void {
		$product = $this->product();
		$this->gallery->add( self::png( 1 ), array( 'checksum' => hash( 'sha256', 'other' ) ) );

		$this->sync( $product );

		$this->assertSame( array(), $this->images_of( $product ) );
		$this->assertSame( array( ImageError::NOT_DOWNLOADED ), $this->problems( $product ) );
	}

	/**
	 * The link of the product decides, not the reference the item carries.
	 */
	public function test_syncs_a_linked_item_whose_reference_names_another_store(): void {
		$product                  = $this->product();
		$this->gallery->reference = 'woocommerce:outra:product:1';
		$this->gallery->add( self::png( 1 ) );

		$this->sync( $product );

		$this->assertCount( 1, $this->images_of( $product ) );
		$this->assertSame( array(), $this->problems( $product ) );
	}

	/**
	 * While Stackin takes no images nothing changes on either side.
	 */
	public function test_changes_nothing_while_images_are_off(): void {
		$product = $this->product();
		$this->gallery->add( self::png( 1 ) );
		$this->sync( $product );
		$this->gallery->images     = array();
		$this->gallery->is_enabled = false;

		$this->sync( $product );

		$this->assertCount( 1, $this->images_of( $product ) );
		$this->assertSame( array( ImageError::UNAVAILABLE ), $this->problems( $product ) );
	}

	/**
	 * Syncs a product as the database has it.
	 *
	 * @param WC_Product $product Product.
	 * @param int        $seconds Time of the run.
	 */
	private function sync( WC_Product $product, int $seconds = 60 ): bool {
		$media = new Media( new ImageDownload( static fn (): array => array( '93.184.216.34' ) ) );
		$fresh = Media::fresh( $product->get_id() );

		$this->assertNotNull( $fresh );

		if ( '' === $this->gallery->reference ) {
			$this->gallery->reference = "woocommerce:loja:product:{$product->get_id()}";
		}

		return ( new ImageSync( $this->api, $media, $seconds ) )->run( $fresh, FakeGallery::ITEM, self::ACCOUNT );
	}

	/**
	 * Saves a product with images.
	 *
	 * @param int       $main    Main image, zero for none.
	 * @param list<int> $gallery Other images.
	 */
	private function product( int $main = 0, array $gallery = array() ): WC_Product {
		return OrderFactory::product(
			array(
				'image_id'          => 0 === $main ? '' : $main,
				'gallery_image_ids' => $gallery,
			)
		);
	}

	/**
	 * Changes the images of a product, as the merchant does.
	 *
	 * @param WC_Product $product Product.
	 * @param int        $main    Main image, zero for none.
	 * @param list<int>  $gallery Other images.
	 */
	private function change( WC_Product $product, int $main, array $gallery ): void {
		$fresh = Media::fresh( $product->get_id() );

		$this->assertNotNull( $fresh );
		$fresh->set_image_id( 0 === $main ? '' : $main );
		$fresh->set_gallery_image_ids( $gallery );
		$fresh->save();
	}

	/**
	 * Attachments of a product as the database has them.
	 *
	 * @param WC_Product $product Product.
	 * @return list<int>
	 */
	private function images_of( WC_Product $product ): array {
		$fresh = Media::fresh( $product->get_id() );

		return null === $fresh ? array() : Media::of( $fresh );
	}

	/**
	 * The product as the database has it.
	 *
	 * @param WC_Product $product Product.
	 */
	private function fresh( WC_Product $product ): WC_Product {
		return Media::fresh( $product->get_id() ) ?? $product;
	}

	/**
	 * Problems of a product as the database has them.
	 *
	 * @param WC_Product $product Product.
	 * @return list<string>
	 */
	private function problems( WC_Product $product ): array {
		$fresh = Media::fresh( $product->get_id() );

		return null === $fresh ? array() : ImageState::problems( $fresh );
	}

	/**
	 * Uploads an image to the store.
	 *
	 * @param int $seed Tells one image from another.
	 */
	private function attachment( int $seed ): int {
		$upload = wp_upload_bits( "foto-{$seed}.png", null, self::png( $seed ) );

		$this->assertFalse( $upload['error'] );

		$id = self::factory()->attachment->create_object(
			array(
				'file'           => $upload['file'],
				'post_mime_type' => 'image/png',
			)
		);

		wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $upload['file'] ) );

		return $id;
	}

	/**
	 * A small PNG.
	 *
	 * @param int $seed Tells one image from another.
	 */
	public static function png( int $seed ): string {
		$header = pack( 'NNCCCCC', $seed, 1, 8, 0, 0, 0, 0 );
		$pixels = (string) gzcompress( "\0" . str_repeat( chr( $seed ), $seed ) );
		$chunk  = static fn ( string $type, string $data ): string => pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) );

		return "\x89PNG\r\n\x1a\n" . $chunk( 'IHDR', $header ) . $chunk( 'IDAT', $pixels ) . $chunk( 'IEND', '' );
	}
}
