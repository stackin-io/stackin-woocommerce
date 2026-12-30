<?php
/**
 * Calls to the Stackin API with the credential of the store.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Connection;

use Closure;
use DateTimeImmutable;
use RuntimeException;
use Stackin\WooCommerce\Vendor\Stackin\Client;
use Stackin\WooCommerce\Vendor\Stackin\Errors\ApiError;
use Stackin\WooCommerce\Vendor\Stackin\Errors\ConnectionFailedError;
use Stackin\WooCommerce\Vendor\Stackin\Invoice;
use Stackin\WooCommerce\Vendor\Stackin\OAuth;

defined( 'ABSPATH' ) || exit;

/**
 * Gives an SDK client the credential in force and keeps the tokens it renews.
 */
final class Api {

	private const TIMEOUT = 10;

	/**
	 * Takes the storage; the tests also replace the transport.
	 *
	 * @param ConnectionStore                $store     Storage of the connection.
	 * @param DatabaseLock                   $lock      Lock between processes.
	 * @param (Closure(Client): Client)|null $transport Receives each client before it is used.
	 */
	public function __construct(
		private readonly ConnectionStore $store,
		private readonly DatabaseLock $lock,
		private readonly ?Closure $transport = null
	) {}

	/**
	 * Makes one call. The function may run twice, so it makes a single request.
	 *
	 * @template C of Client
	 * @template R
	 * @param class-string<C> $client    Class of the SDK client.
	 * @param Closure(C): R   $operation Makes the request and returns its result.
	 * @param int             $timeout   Seconds to wait for the answer.
	 * @return R
	 * @throws ConnectionError When the store is not connected, or is not any more.
	 * @throws ApiError When the API refuses the request.
	 * @throws ConnectionFailedError When the API does not answer.
	 * @throws RuntimeException When another process holds the lock of the renewal.
	 */
	public function call( string $client, Closure $operation, int $timeout = self::TIMEOUT ): mixed {
		try {
			return $this->attempt( $client, $operation, $timeout, true );
		} catch ( CallAgain ) {
			return $this->attempt( $client, $operation, $timeout, false );
		}
	}

	/**
	 * Companies a credential reaches, before it is stored.
	 *
	 * @param string $credential Access token or API key.
	 * @return array{environment: string, companies: list<array<string, mixed>>}
	 */
	public function companies( #[\SensitiveParameter] string $credential ): array {
		$answer    = $this->prepare( new Invoice( $credential, timeout: self::TIMEOUT ) )->companies();
		$companies = $answer['companies'] ?? array();

		return array(
			'environment' => (string) ( $answer['environment'] ?? '' ),
			'companies'   => is_array( $companies ) ? array_values( array_filter( $companies, 'is_array' ) ) : array(),
		);
	}

	/**
	 * Makes the call with the stored credential.
	 *
	 * @template C of Client
	 * @template R
	 * @param class-string<C> $client    Class of the SDK client.
	 * @param Closure(C): R   $operation Makes the request and returns its result.
	 * @param int             $timeout   Seconds to wait for the answer.
	 * @param bool            $may_repeat Whether an interrupted renewal asks for another attempt.
	 * @return R
	 * @throws ConnectionError When the store is not connected, or is not any more.
	 * @throws CallAgain When another process renewed the tokens first, or the renewal got no answer.
	 * @throws ApiError When the API refuses the request.
	 * @throws ConnectionFailedError When the API does not answer.
	 */
	private function attempt( string $client, Closure $operation, int $timeout, bool $may_repeat ): mixed {
		$connection = $this->store->get();

		if ( null === $connection ) {
			throw new ConnectionError( 'not_connected' );
		}

		$renewal    = $connection->uses_key() ? null : new RenewalLock( $this->lock, $this->store, $connection );
		$credential = null === $renewal ? $this->store->api_key() : $this->oauth( $connection, $renewal );

		try {
			return $operation( $this->prepare( new $client( $credential, timeout: $timeout, company: $connection->company_id ) ) );
		} catch ( ApiError | ConnectionFailedError $error ) {
			if ( null === $renewal || ! $renewal->failed() ) {
				throw $error;
			}

			$status = $error instanceof ApiError ? $error->statusCode : 0;

			if ( in_array( $status, array( 400, 401 ), true ) ) {
				$this->lose( $renewal->refresh_token() );

				throw new ConnectionError( 'lost' );
			}

			if ( $may_repeat && ( 0 === $status || $status >= 500 ) ) {
				throw new CallAgain( 'The renewal of the tokens got no answer.' );
			}

			throw $error;
		}
	}

	/**
	 * Records that Stackin refused the tokens, unless the store connected again meanwhile.
	 *
	 * @param string $refresh_token Refresh token that was refused.
	 */
	private function lose( #[\SensitiveParameter] string $refresh_token ): void {
		$this->lock->hold(
			function () use ( $refresh_token ): void {
				$this->store->forget();

				if ( $this->store->get()?->refresh_token === $refresh_token ) {
					$this->store->mark_revoked();
				}
			}
		);
	}

	/**
	 * Tokens of the connection as the SDK takes them.
	 *
	 * @param Connection  $connection Connection with tokens.
	 * @param RenewalLock $renewal    Lock that also saves each new pair.
	 */
	private function oauth( Connection $connection, RenewalLock $renewal ): OAuth {
		return new OAuth(
			$connection->client_id,
			$connection->refresh_token,
			$connection->access_token,
			new DateTimeImmutable( '@' . $connection->expires_at ),
			OAuthServer::URL,
			static fn ( string $access, string $refresh, DateTimeImmutable $expires_at ) => $renewal->keep( $access, $refresh, $expires_at->getTimestamp() ),
			$renewal
		);
	}

	/**
	 * Hands the client to the replaced transport, when there is one.
	 *
	 * @template C of Client
	 * @param C $client SDK client.
	 * @return C
	 */
	private function prepare( Client $client ): Client {
		if ( null !== $this->transport ) {
			( $this->transport )( $client );
		}

		return $client;
	}
}
