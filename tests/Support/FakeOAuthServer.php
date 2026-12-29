<?php
/**
 * Stackin OAuth server without a network.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests\Support;

/**
 * Answers the WordPress HTTP API for the OAuth routes and records the requests.
 */
final class FakeOAuthServer {

	/**
	 * Requests received, oldest first.
	 *
	 * @var list<array{path: string, body: array<string, mixed>}>
	 */
	public array $requests = array();

	/**
	 * Answers by path.
	 *
	 * @var array<string, array{0: int, 1: array<string, mixed>}>
	 */
	private array $answers = array(
		'/oauth/register' => array( 201, array( 'client_id' => 'stackin-client' ) ),
		'/oauth/token'    => array(
			200,
			array(
				'access_token'  => 'access-1',
				'refresh_token' => 'refresh-1',
				'expires_in'    => 3600,
			),
		),
		'/oauth/revoke'   => array( 200, array( 'revoked' => true ) ),
	);

	/**
	 * Takes over the WordPress HTTP API until the test ends.
	 */
	public static function install(): self {
		$server = new self();
		add_filter( 'pre_http_request', array( $server, 'answer' ), 20, 3 );

		return $server;
	}

	/**
	 * Replaces the answer of one route.
	 *
	 * @param string               $path   Path of the route.
	 * @param int                  $status HTTP status.
	 * @param array<string, mixed> $body   JSON body.
	 */
	public function will_answer( string $path, int $status, array $body ): void {
		$this->answers[ $path ] = array( $status, $body );
	}

	/**
	 * Filter pre_http_request.
	 *
	 * @param mixed                $response  Response of an earlier filter.
	 * @param array<string, mixed> $arguments Request arguments.
	 * @param string               $url       Request address.
	 */
	public function answer( mixed $response, array $arguments, string $url ): mixed {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );

		if ( 'api.stackin.io' !== wp_parse_url( $url, PHP_URL_HOST ) || ! isset( $this->answers[ $path ] ) ) {
			return $response;
		}

		$body             = $arguments['body'];
		$this->requests[] = array(
			'path' => $path,
			'body' => is_array( $body ) ? $body : json_decode( (string) $body, true ),
		);

		[ $status, $answer ] = $this->answers[ $path ];

		return array(
			'headers'  => array(),
			'body'     => (string) wp_json_encode( $answer ),
			'response' => array(
				'code'    => $status,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Bodies sent to one route.
	 *
	 * @param string $path Path of the route.
	 * @return list<array<string, mixed>>
	 */
	public function sent( string $path ): array {
		return array_column( array_filter( $this->requests, static fn ( array $request ): bool => $path === $request['path'] ), 'body' );
	}
}
