<?php
/**
 * Connecting and disconnecting the store.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Connection;

use RuntimeException;
use Stackin\WooCommerce\Vendor\Stackin\Errors\ApiError;
use Stackin\WooCommerce\Vendor\Stackin\Errors\ConnectionFailedError;

defined( 'ABSPATH' ) || exit;

/**
 * The authorization flow, from the button to the stored connection.
 */
final class Authorization {

	public const CLIENT_OPTION   = 'stackin_oauth_client';
	public const CALLBACK_ACTION = 'stackin_callback';

	public const SCOPES = array( 'invoice:issue', 'invoice:read', 'integration:read', 'webhook:manage' );

	private const REQUIRED = array( 'invoice:issue', 'invoice:read', 'webhook:manage' );
	private const PENDING  = 'stackin_oauth_pending_';

	/**
	 * Takes its collaborators.
	 *
	 * @param ConnectionStore $store  Storage of the connection.
	 * @param DatabaseLock    $lock   Lock between processes.
	 * @param OAuthServer     $server OAuth server of Stackin.
	 * @param Api             $api    Calls to the API.
	 */
	public function __construct(
		private readonly ConnectionStore $store,
		private readonly DatabaseLock $lock,
		private readonly OAuthServer $server,
		private readonly Api $api
	) {}

	/**
	 * Starts the flow and returns the address of the consent page.
	 *
	 * @param int $user_id User who clicked.
	 * @throws ConnectionError When the store cannot start it.
	 */
	public function begin( int $user_id ): string {
		$client_id = $this->client_id();
		$state     = OAuthServer::random();
		$verifier  = OAuthServer::random();

		set_transient(
			self::PENDING . $user_id,
			array(
				'state'     => $state,
				'verifier'  => $verifier,
				'client_id' => $client_id,
			),
			30 * MINUTE_IN_SECONDS
		);

		return $this->server->authorize_url( $client_id, self::redirect_uri(), implode( ' ', self::SCOPES ), $state, $verifier );
	}

	/**
	 * Ends the flow with what the consent page sent back.
	 *
	 * @param int                   $user_id User who came back.
	 * @param array<string, string> $query   Fields state, iss, code and error of the callback.
	 * @throws ConnectionError When the callback is not the answer to this user's request, or was refused.
	 */
	public function complete( int $user_id, #[\SensitiveParameter] array $query ): Connection {
		$pending = get_transient( self::PENDING . $user_id );

		if (
			! is_array( $pending )
			|| ! hash_equals( (string) $pending['state'], $query['state'] ?? '' )
			|| OAuthServer::URL !== ( $query['iss'] ?? '' )
		) {
			throw new ConnectionError( 'invalid_state' );
		}

		delete_transient( self::PENDING . $user_id );

		if ( '' !== ( $query['error'] ?? '' ) ) {
			if ( 'access_denied' === $query['error'] ) {
				throw new ConnectionError( 'denied' );
			}

			throw new ConnectionError( 'refused' );
		}

		$client_id = (string) $pending['client_id'];
		$tokens    = $this->server->exchange( $client_id, self::redirect_uri(), $query['code'] ?? '', (string) $pending['verifier'] );

		try {
			$connection = $this->company_of( $tokens['access_token'] );
		} catch ( ConnectionError $error ) {
			$this->server->revoke( $tokens['refresh_token'] );

			throw $error;
		}

		$connection = new Connection(
			$connection->company_id,
			$connection->company_name,
			$connection->tax_id,
			$connection->environment,
			$client_id,
			$tokens['access_token'],
			$tokens['refresh_token'],
			$tokens['expires_at'],
			site: Connection::current_site()
		);

		try {
			$this->replace( $connection );
		} catch ( ConnectionError $error ) {
			$this->server->revoke( $tokens['refresh_token'] );

			throw $error;
		}

		return $connection;
	}

	/**
	 * Connects with the API key of wp-config.php.
	 *
	 * @throws ConnectionError When there is no key or the API refuses it.
	 */
	public function connect_with_key(): Connection {
		if ( '' === $this->store->api_key() ) {
			throw new ConnectionError( 'not_connected' );
		}

		$connection = $this->company_of( $this->store->api_key() );
		$connection = new Connection(
			$connection->company_id,
			$connection->company_name,
			$connection->tax_id,
			$connection->environment,
			key_fingerprint: $this->store->key_fingerprint(),
			site: Connection::current_site()
		);

		$this->replace( $connection );

		return $connection;
	}

	/**
	 * Forgets the connection and revokes its grant.
	 *
	 * @return bool Whether Stackin confirmed the revocation, true when there was none to ask for.
	 */
	public function disconnect(): bool {
		return $this->replace( null );
	}

	/**
	 * Keeps the connection of a store whose address changed.
	 *
	 * @throws ConnectionError When there is no such connection.
	 */
	public function confirm_site(): Connection {
		$connection = $this->store->stored()?->for_current_site();

		if ( null === $connection ) {
			throw new ConnectionError( 'not_connected' );
		}

		$this->replace( $connection );

		return $connection;
	}

	/**
	 * Address Stackin sends the merchant back to.
	 */
	public static function redirect_uri(): string {
		return admin_url( 'admin-post.php?action=' . self::CALLBACK_ACTION );
	}

	/**
	 * Client of this store, registered once for each address of the callback.
	 *
	 * @throws ConnectionError When the site has no HTTPS, or Stackin refuses the registration.
	 */
	private function client_id(): string {
		$redirect_uri = self::redirect_uri();
		$client       = get_option( self::CLIENT_OPTION );

		if ( is_array( $client ) && ( $client['redirect_uri'] ?? '' ) === $redirect_uri ) {
			return (string) $client['client_id'];
		}

		$is_loopback = in_array( wp_parse_url( $redirect_uri, PHP_URL_HOST ), array( 'localhost', '127.0.0.1' ), true );

		if ( 'https' !== wp_parse_url( $redirect_uri, PHP_URL_SCHEME ) && ! $is_loopback ) {
			throw new ConnectionError( 'insecure_site' );
		}

		$name      = mb_substr( 'WooCommerce: ' . wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), 0, 255 );
		$client_id = $this->server->register( $name, $redirect_uri, implode( ' ', self::SCOPES ) );

		update_option(
			self::CLIENT_OPTION,
			array(
				'client_id'    => $client_id,
				'redirect_uri' => $redirect_uri,
			),
			false
		);

		return $client_id;
	}

	/**
	 * The one company a credential reaches, as a connection without a credential.
	 *
	 * @param string $credential Access token or API key.
	 * @throws ConnectionError When there is not exactly one, or a permission is missing.
	 */
	private function company_of( #[\SensitiveParameter] string $credential ): Connection {
		try {
			$answer = $this->api->companies( $credential );
		} catch ( ApiError $error ) {
			$refusal = new ConnectionError( $error->statusCode >= 500 ? ConnectionError::UNREACHABLE : ConnectionError::REFUSED, $error->detail );

			throw $refusal;
		} catch ( ConnectionFailedError ) {
			throw new ConnectionError( 'unreachable' );
		}

		$company = $answer['companies'][0] ?? null;

		if ( null === $company ) {
			throw new ConnectionError( 'no_company' );
		}

		if ( count( $answer['companies'] ) > 1 ) {
			throw new ConnectionError( 'many_companies' );
		}

		if ( array() !== array_diff( self::REQUIRED, (array) ( $company['permissions'] ?? array() ) ) ) {
			throw new ConnectionError( 'permissions' );
		}

		return new Connection(
			(string) ( $company['company_id'] ?? '' ),
			(string) ( $company['name'] ?? '' ),
			(string) ( $company['tax_id'] ?? '' ),
			$answer['environment']
		);
	}

	/**
	 * Swaps the stored connection and revokes the grant of the one that leaves. The grant of another site stays: a copy never ends the connection of the original store.
	 *
	 * @param Connection|null $connection New connection, null to only remove.
	 * @return bool Whether the grant that left was revoked, true when there was none.
	 * @throws ConnectionError When the database does not take the change.
	 */
	private function replace( ?Connection $connection ): bool {
		try {
			$previous = $this->lock->hold( fn (): ?Connection => $this->swap( $connection ) );
		} catch ( RuntimeException ) {
			throw new ConnectionError( 'not_saved' );
		}

		if ( null === $previous || '' === $previous->refresh_token || ! $previous->belongs_here() ) {
			return true;
		}

		return $previous->refresh_token === $connection?->refresh_token || $this->server->revoke( $previous->refresh_token );
	}

	/**
	 * Swaps the stored connection and returns the one that leaves.
	 *
	 * @param Connection|null $connection New connection, null to only remove.
	 */
	private function swap( ?Connection $connection ): ?Connection {
		$this->store->forget();
		$previous = $this->store->stored();

		if ( null === $connection ) {
			$this->store->clear();
		} else {
			$this->store->save( $connection );
		}

		return $previous;
	}
}
