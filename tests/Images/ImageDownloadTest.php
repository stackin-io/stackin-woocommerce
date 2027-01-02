<?php
/**
 * Download of an image of Stackin.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests\Images;

use Stackin\WooCommerce\Images\ImageDownload;
use Stackin\WooCommerce\Images\ImageError;
use WP_UnitTestCase;

/**
 * Covers ImageDownload.
 */
final class ImageDownloadTest extends WP_UnitTestCase {

	/**
	 * Requests that WordPress made.
	 *
	 * @var list<array{0: string, 1: array<string, mixed>}>
	 */
	private array $requests = array();

	/**
	 * A public HTTPS address is fetched without following a redirect and with a limit of bytes.
	 */
	public function test_fetches_a_public_image(): void {
		$body = ImageSyncTest::png( 3 );
		$this->answer( $body );

		$found = $this->download( '93.184.216.34' )->fetch( 'https://images.example.com/a?signature=1', hash( 'sha256', $body ) );

		$this->assertSame(
			array(
				'body' => $body,
				'type' => 'image/png',
			),
			$found
		);
		$this->assertSame( 0, $this->requests[0][1]['redirection'] );
		$this->assertTrue( $this->requests[0][1]['reject_unsafe_urls'] );
		$this->assertSame( ImageDownload::MAX_BYTES + 1, $this->requests[0][1]['limit_response_size'] );
	}

	/**
	 * An address that is not public HTTPS is refused before any request.
	 *
	 * @dataProvider unsafe_addresses
	 * @param string $url     Address.
	 * @param string $address IP address of its host.
	 */
	public function test_refuses_an_unsafe_address( string $url, string $address ): void {
		$body = ImageSyncTest::png( 3 );
		$this->answer( $body );
		$this->assert_refused( $this->download( $address ), $url, $body );
		$this->assertSame( array(), $this->requests );
	}

	/**
	 * Addresses the plugin never asks for.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function unsafe_addresses(): array {
		return array(
			'plain HTTP'       => array( 'http://images.example.com/a', '93.184.216.34' ),
			'another port'     => array( 'https://images.example.com:8443/a', '93.184.216.34' ),
			'a user'           => array( 'https://user:pass@images.example.com/a', '93.184.216.34' ),
			'a loopback'       => array( 'https://127.0.0.1/a', '127.0.0.1' ),
			'a local name'     => array( 'https://localhost/a', '127.0.0.1' ),
			'a private answer' => array( 'https://images.example.com/a', '10.0.0.8' ),
			'the metadata'     => array( 'https://images.example.com/a', '169.254.169.254' ),
			'no address'       => array( 'https://images.example.com/a', '' ),
			'an empty one'     => array( '', '93.184.216.34' ),
		);
	}

	/**
	 * Something that is not an image is refused, even with the right checksum.
	 */
	public function test_refuses_what_is_not_an_image(): void {
		$this->answer( '<?php echo 1;' );
		$this->assert_refused( $this->download( '93.184.216.34' ), 'https://images.example.com/a', '<?php echo 1;' );
	}

	/**
	 * A file over the limit of bytes or of pixels is refused.
	 */
	public function test_refuses_a_file_over_the_limits(): void {
		$heavy = ImageSyncTest::png( 1 ) . str_repeat( 'a', ImageDownload::MAX_BYTES );
		$this->answer( $heavy );
		$this->assert_refused( $this->download( '93.184.216.34' ), 'https://images.example.com/a', $heavy );

		$wide = substr_replace( ImageSyncTest::png( 1 ), pack( 'NN', 5000, 5000 ), 16, 8 );
		$this->answer( $wide );
		$this->assert_refused( $this->download( '93.184.216.34' ), 'https://images.example.com/a', $wide );
	}

	/**
	 * Checks that a fetch fails as a download.
	 *
	 * @param ImageDownload $download Download under test.
	 * @param string        $url      Address.
	 * @param string        $body     File whose checksum is expected.
	 */
	private function assert_refused( ImageDownload $download, string $url, string $body ): void {
		try {
			$download->fetch( $url, hash( 'sha256', $body ) );
			$this->fail( 'The image was accepted.' );
		} catch ( ImageError $error ) {
			$this->assertSame( ImageError::NOT_DOWNLOADED, $error->reason );
		}
	}

	/**
	 * Download whose hosts have one address, or none.
	 *
	 * @param string $address IP address, empty for none.
	 */
	private function download( string $address ): ImageDownload {
		return new ImageDownload( static fn (): array => '' === $address ? array() : array( $address ) );
	}

	/**
	 * Answers every request of WordPress with a file.
	 *
	 * @param string $body File.
	 */
	private function answer( string $body ): void {
		add_filter(
			'pre_http_request',
			function ( mixed $response, array $arguments, string $url ) use ( $body ): array {
				$this->requests[] = array( $url, $arguments );

				return array(
					'headers'  => array(),
					'body'     => $body,
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			20,
			3
		);
	}
}
