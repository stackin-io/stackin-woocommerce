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
use Stackin\WooCommerce\Vendor\Stackin\Client;
use Stackin\WooCommerce\Vendor\Stackin\Errors\ApiError;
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
	 * @return R
	 * @throws ConnectionError When the store is not connected, or is not any more.
	 * @throws ApiError When the API refuses the request.
	 */
	public function call( string $client, Closure $operation ): mixed {
		try {
			return $this->attempt( $client, $operation );
		} catch ( TokensReplaced ) {
			return $this->attempt( $client, $operation );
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
	 * @return R
	 * @throws TokensReplaced When another process renewed the tokens first.
	 * @throws ApiError When the API refuses the request.
	 * @throws ConnectionError When the store is not connected, or is not any more.
	 */
	private function attempt( string $client, Closure $operation ): mixed {
		$connection = $this->store->get();

		if ( null === $connection ) {
			throw new ConnectionError( 'not_connected' );
		}

		$renewal    = $connection->uses_key() ? null : new RenewalLock( $this->lock, $this->store, $connection );
		$credential = null === $renewal ? $this->store->api_key() : $this->oauth( $connection, $renewal );

		try {
			return $operation( $this->prepare( new $client( $credential, timeout: self::TIMEOUT, company: $connection->company_id ) ) );
		} catch ( ApiError $error ) {
			if ( null === $renewal || ! $renewal->failed() || ! in_array( $error->statusCode, array( 400, 401 ), true ) ) {
				throw $error;
			}

			$this->lose( $connection );

			throw new ConnectionError( 'lost' );
		}
	}

	/**
	 * Records that Stackin refused the tokens, unless the store connected again meanwhile.
	 *
	 * @param Connection $connection Connection whose tokens were refused.
	 */
	private function lose( Connection $connection ): void {
		$this->lock->hold(
			function () use ( $connection ): void {
				$this->store->forget();

				if ( $this->store->get()?->refresh_token === $connection->refresh_token ) {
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
