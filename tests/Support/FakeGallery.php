<?php
/**
 * Images of one item at Stackin, without a network.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests\Support;

use ReflectionProperty;
use Stackin\WooCommerce\Vendor\GuzzleHttp\Client as HttpClient;
use Stackin\WooCommerce\Vendor\GuzzleHttp\Promise\Create;
use Stackin\WooCommerce\Vendor\GuzzleHttp\Promise\PromiseInterface;
use Stackin\WooCommerce\Vendor\GuzzleHttp\Psr7\Response;
use Stackin\WooCommerce\Vendor\Psr\Http\Message\RequestInterface;
use Stackin\WooCommerce\Vendor\Stackin\Client;

/**
 * Keeps the gallery between requests, as the API does, and serves its files to the HTTP API of WordPress.
 */
final class FakeGallery {

	public const ITEM = 'item-1';
	public const HOST = 'https://images.example.com/';

	/**
	 * Images in the order of the gallery.
	 *
	 * @var list<array<string, mixed>>
	 */
	public array $images = array();

	/**
	 * Files by address.
	 *
	 * @var array<string, string>
	 */
	public array $files = array();

	/**
	 * Requests, as method and path.
	 *
	 * @var list<string>
	 */
	public array $requests = array();

	/**
	 * Bodies of the images sent by address.
	 *
	 * @var list<array<string, mixed>>
	 */
	public array $sent = array();

	/**
	 * Addresses that WordPress downloaded.
	 *
	 * @var list<string>
	 */
	public array $downloads = array();

	/**
	 * Answers that replace the ones of POST, oldest first.
	 *
	 * @var list<array{0: int, 1: string}>
	 */
	public array $refusals = array();

	/**
	 * Reference of the item.
	 *
	 * @var string
	 */
	public string $reference = '';

	/**
	 * Whether the API takes images.
	 *
	 * @var bool
	 */
	public bool $is_enabled = true;

	/**
	 * Number of the last image.
	 *
	 * @var int
	 */
	private int $last = 0;

	/**
	 * Serves the files to the HTTP API of WordPress.
	 */
	public function install(): void {
		add_filter( 'pre_http_request', array( $this, 'serve' ), 20, 3 );
	}

	/**
	 * Answers a download.
	 *
	 * @param mixed                $response  Answer of an earlier filter.
	 * @param array<string, mixed> $arguments Arguments of the request.
	 * @param string               $url       Address.
	 */
	public function serve( mixed $response, array $arguments, string $url ): mixed {
		if ( ! isset( $this->files[ $url ] ) ) {
			return $response;
		}

		$this->downloads[] = $url;

		return array(
			'headers'  => array(),
			'body'     => $this->files[ $url ],
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Replaces the transport of an SDK client.
	 *
	 * @template T of Client
	 * @param T $client Any client of the prefixed SDK.
	 * @return T
	 */
	public function attach( Client $client ): Client {
		$http     = new HttpClient(
			array(
				'handler'     => fn ( RequestInterface $request ): PromiseInterface => Create::promiseFor( $this->answer( $request ) ),
				'http_errors' => false,
			)
		);
		$property = new ReflectionProperty( Client::class, 'http' );
		$property->setValue( $client, $http );

		return $client;
	}

	/**
	 * Adds an image at Stackin, which writes each file again and so stores other bytes than the ones it received.
	 *
	 * @param string               $body   File.
	 * @param array<string, mixed> $fields Fields that replace the defaults.
	 * @return string Id of the image.
	 */
	public function add( string $body, array $fields = array() ): string {
		++$this->last;

		$image_id            = "image-{$this->last}";
		$url                 = self::HOST . "{$image_id}?signature=secret";
		$this->files[ $url ] = $body . "\0";
		$this->images[]      = array_merge(
			array(
				'id'                 => $image_id,
				'url'                => $url,
				'checksum'           => hash( 'sha256', $this->files[ $url ] ),
				'received'           => hash( 'sha256', $body ),
				'is_primary'         => array() === $this->images,
				'source'             => 'manual',
				'external_reference' => null,
			),
			$fields
		);

		return $image_id;
	}

	/**
	 * Removes an image at Stackin. The next one takes the place of a primary.
	 *
	 * @param string $image_id Id of the image.
	 */
	public function remove( string $image_id ): void {
		$this->images = array_values( array_filter( $this->images, static fn ( array $image ): bool => $image['id'] !== $image_id ) );

		if ( array() !== $this->images && '' === $this->primary() ) {
			$this->images[0]['is_primary'] = true;
		}
	}

	/**
	 * Makes an image the primary one.
	 *
	 * @param string $image_id Id of the image.
	 */
	public function choose( string $image_id ): void {
		foreach ( $this->images as $position => $image ) {
			$this->images[ $position ]['is_primary'] = $image['id'] === $image_id;
		}
	}

	/**
	 * Id of the primary image.
	 */
	public function primary(): string {
		foreach ( $this->images as $image ) {
			if ( $image['is_primary'] ) {
				return $image['id'];
			}
		}

		return '';
	}

	/**
	 * An image by its id.
	 *
	 * @param string $image_id Id of the image.
	 * @return array<string, mixed>
	 */
	public function image( string $image_id ): array {
		return array_column( $this->images, null, 'id' )[ $image_id ];
	}

	/**
	 * Requests that changed something.
	 *
	 * @return list<string>
	 */
	public function changes(): array {
		return array_values( array_filter( $this->requests, static fn ( string $request ): bool => ! str_starts_with( $request, 'GET' ) ) );
	}

	/**
	 * Answers a request as the API does.
	 *
	 * @param RequestInterface $request Request.
	 */
	private function answer( RequestInterface $request ): Response {
		$path             = substr( $request->getUri()->getPath(), strlen( '/api/v1' ) );
		$this->requests[] = "{$request->getMethod()} {$path}";
		$images           = '/items/' . self::ITEM . '/images';

		if ( '/items/' . self::ITEM === $path ) {
			return self::json(
				200,
				array(
					'id'                 => self::ITEM,
					'external_reference' => $this->reference,
				)
			);
		}

		if ( $images === $path ) {
			return self::json(
				200,
				array(
					'enabled'    => $this->is_enabled,
					'max_images' => 10,
					'data'       => $this->images,
				)
			);
		}

		if ( "{$images}/url" === $path ) {
			return $this->receive( (array) json_decode( (string) $request->getBody(), true ) );
		}

		$image_id = explode( '/', substr( $path, strlen( $images ) + 1 ) )[0];

		if ( 'DELETE' === $request->getMethod() ) {
			$this->remove( $image_id );

			return new Response( 204 );
		}

		if ( str_ends_with( $path, '/primary' ) ) {
			$this->choose( $image_id );

			return self::json( 200, array( 'data' => $this->images ) );
		}

		return self::json( 404, array( 'detail' => array( 'code' => 'ITEM_NOT_FOUND' ) ) );
	}

	/**
	 * Adds the image of an address, or answers the one with its reference.
	 *
	 * @param array<array-key, mixed> $body Body of the request.
	 */
	private function receive( array $body ): Response {
		$refusal      = array_shift( $this->refusals );
		$this->sent[] = $body;

		if ( null !== $refusal ) {
			return self::json(
				$refusal[0],
				array(
					'detail' => array(
						'code'    => $refusal[1],
						'message' => 'refused',
					),
				)
			);
		}

		$file = (string) file_get_contents( wp_upload_dir()['basedir'] . substr( $body['url'], (int) strpos( $body['url'], '/uploads/' ) + strlen( '/uploads' ) ) );

		foreach ( $this->images as $image ) {
			if ( $image['external_reference'] === $body['external_reference'] || hash( 'sha256', $file ) === $image['received'] ) {
				return self::json( 200, $image );
			}
		}

		if ( count( $this->images ) >= 10 ) {
			return self::json(
				409,
				array(
					'detail' => array(
						'code'    => 'ITEM_IMAGE_LIMIT_REACHED',
						'message' => 'full',
					),
				)
			);
		}

		$this->add(
			$file,
			array(
				'source'             => $body['source'],
				'external_reference' => $body['external_reference'],
			)
		);

		return self::json( 201, $this->images[ count( $this->images ) - 1 ] );
	}

	/**
	 * An answer in JSON.
	 *
	 * @param int                     $status HTTP status.
	 * @param array<array-key, mixed> $body   Body.
	 */
	private static function json( int $status, array $body ): Response {
		return new Response( $status, array( 'Content-Type' => 'application/json' ), (string) wp_json_encode( $body ) );
	}
}
