<?php
/**
 * Stackin API without a network.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests\Support;

use ArrayObject;
use ReflectionProperty;
use RuntimeException;
use Stackin\WooCommerce\Vendor\GuzzleHttp\Client as HttpClient;
use Stackin\WooCommerce\Vendor\GuzzleHttp\Exception\ConnectException;
use Stackin\WooCommerce\Vendor\GuzzleHttp\Handler\MockHandler;
use Stackin\WooCommerce\Vendor\GuzzleHttp\HandlerStack;
use Stackin\WooCommerce\Vendor\GuzzleHttp\Middleware;
use Stackin\WooCommerce\Vendor\GuzzleHttp\Psr7\Request;
use Stackin\WooCommerce\Vendor\GuzzleHttp\Psr7\Response;
use Stackin\WooCommerce\Vendor\Psr\Http\Message\RequestInterface;
use Stackin\WooCommerce\Vendor\Stackin\Client;

/**
 * Answers the SDK from a queue and records what the SDK sent.
 */
final class FakeStackin {

	/**
	 * Queue of answers.
	 *
	 * @var MockHandler
	 */
	private MockHandler $queue;

	/**
	 * Transactions recorded by Guzzle, oldest first.
	 *
	 * @var ArrayObject<int, array<array-key, mixed>>
	 */
	private ArrayObject $history;

	/**
	 * HTTP client the SDK gets.
	 *
	 * @var HttpClient
	 */
	private HttpClient $http;

	/**
	 * Starts with an empty queue: a request nobody expected fails the test.
	 */
	public function __construct() {
		$this->queue   = new MockHandler();
		$this->history = new ArrayObject();
		$history       = $this->history;

		$stack = HandlerStack::create( $this->queue );
		$stack->push( Middleware::history( $history ) );

		$this->http = new HttpClient(
			array(
				'handler'     => $stack,
				'http_errors' => false,
			)
		);
	}

	/**
	 * Replaces the transport of an SDK client and returns the same client.
	 *
	 * @template T of Client
	 * @param T $client Any client of the prefixed SDK.
	 * @return T
	 */
	public function attach( Client $client ): Client {
		$property = new ReflectionProperty( Client::class, 'http' );
		$property->setValue( $client, $this->http );

		return $client;
	}

	/**
	 * Queues an answer.
	 *
	 * @param int                     $status  HTTP status.
	 * @param array<array-key, mixed> $body  JSON body.
	 * @param array<string, string>   $headers Response headers.
	 */
	public function will_answer( int $status, array $body, array $headers = array() ): self {
		$this->queue->append(
			new Response( $status, $headers + array( 'Content-Type' => 'application/json' ), (string) wp_json_encode( $body ) )
		);

		return $this;
	}

	/**
	 * Queues an answer that is not JSON.
	 *
	 * @param int                   $status  HTTP status.
	 * @param string                $body    Raw body.
	 * @param array<string, string> $headers Response headers.
	 */
	public function will_answer_raw( int $status, string $body, array $headers = array() ): self {
		$this->queue->append( new Response( $status, $headers, $body ) );

		return $this;
	}

	/**
	 * Queues a connection that fails.
	 */
	public function will_not_answer(): self {
		$this->queue->append( new ConnectException( 'timed out', new Request( 'GET', '/' ) ) );

		return $this;
	}

	/**
	 * Queues an answer kept in tests/fixtures/api.
	 *
	 * @param string $name File name without the extension.
	 */
	public function will_answer_with( string $name ): self {
		$fixture = self::fixture( $name );

		return $this->will_answer( $fixture['status'], $fixture['body'], $fixture['headers'] );
	}

	/**
	 * Reads an answer kept in tests/fixtures/api.
	 *
	 * @param string $name File name without the extension.
	 * @return array{status: int, headers: array<string, string>, body: array<string, mixed>}
	 * @throws RuntimeException When there is no such file.
	 */
	public static function fixture( string $name ): array {
		$path = dirname( __DIR__ ) . "/fixtures/api/{$name}.json";

		if ( ! is_file( $path ) ) {
			throw new RuntimeException( "No API fixture named {$name}." );
		}

		return json_decode( (string) file_get_contents( $path ), true, 512, JSON_THROW_ON_ERROR );
	}

	/**
	 * Requests the SDK sent, oldest first.
	 *
	 * @return list<RequestInterface>
	 */
	public function requests(): array {
		return array_column( $this->history->getArrayCopy(), 'request' );
	}

	/**
	 * Answers still in the queue.
	 */
	public function pending(): int {
		return count( $this->queue );
	}
}
