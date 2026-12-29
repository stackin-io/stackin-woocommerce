<?php
/**
 * Presence of the store in the Stackin panel.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Panel;

use RuntimeException;
use Stackin\WooCommerce\Connection\Api;
use Stackin\WooCommerce\Connection\ConnectionError;
use Stackin\WooCommerce\Connection\ConnectionStore;
use Stackin\WooCommerce\Connection\DatabaseLock;
use Stackin\WooCommerce\Vendor\Stackin\Errors\ApiError;
use Stackin\WooCommerce\Vendor\Stackin\Errors\ConnectionFailedError;
use Stackin\WooCommerce\Vendor\Stackin\Webhooks;

defined( 'ABSPATH' ) || exit;

/**
 * Lists the store in the panel with its webhook endpoint, and takes both away.
 */
final class Panel {

	public const HOST  = 'app.stackin.io';
	public const ROUTE = 'stackin/v1/webhook';

	public const EVENTS = array( 'integration.disconnect' );

	public const OWNED_ELSEWHERE = 'owned_elsewhere';
	public const ANOTHER_APP     = 'another_app';
	public const NOT_PUBLIC      = 'not_public';
	public const REFUSED         = 'refused';
	public const UNREACHABLE     = 'unreachable';

	/**
	 * Takes its collaborators.
	 *
	 * @param ConnectionStore $store    Storage of the connection.
	 * @param Api             $api      Calls to the API.
	 * @param AccountStore    $accounts Identity of the store.
	 * @param DatabaseLock    $lock     Lock that keeps two runs from registering two endpoints.
	 */
	public function __construct(
		private readonly ConnectionStore $store,
		private readonly Api $api,
		private readonly AccountStore $accounts,
		private readonly DatabaseLock $lock
	) {}

	/**
	 * Makes the panel and the webhook endpoint match the store.
	 *
	 * @return list<string> What failed, as class constants.
	 */
	public function sync(): array {
		if ( null === $this->store->get() ) {
			return array();
		}

		try {
			return $this->lock->hold( fn (): array => $this->join() );
		} catch ( RuntimeException ) {
			return array();
		}
	}

	/**
	 * Removes the webhook endpoint and marks the store as uninstalled. What fails stays recorded, to be tried again.
	 */
	public function leave(): void {
		if ( null === $this->store->get() ) {
			return;
		}

		$account = $this->accounts->get();

		if ( '' !== $account['webhook_id'] && '' === $this->failure_of( fn () => $this->delete_webhook( $account['webhook_id'] ) ) ) {
			$this->accounts->update(
				array(
					'webhook_id'     => '',
					'webhook_secret' => '',
				)
			);
		}

		if ( ! $account['listed'] ) {
			return;
		}

		$failure = $this->failure_of(
			fn () => $this->api->call( PanelClient::class, static fn ( PanelClient $client ) => $client->delete_integration( $account['id'] ) )
		);

		if ( '' === $failure ) {
			$this->accounts->update( array( 'listed' => false ) );
		}
	}

	/**
	 * Address that opens the store in the panel, once and for five minutes.
	 *
	 * @throws ConnectionError When Stackin gives no code.
	 */
	public function handoff_url(): string {
		$code    = '';
		$account = $this->accounts->get();
		$failure = $this->failure_of(
			function () use ( &$code, $account ): void {
				$code = $this->api->call( PanelClient::class, static fn ( PanelClient $client ): string => $client->handoff( $account['id'] ) );
			}
		);

		if ( '' !== $failure || '' === $code ) {
			throw new ConnectionError( 'unreachable' );
		}

		return 'https://' . self::HOST . '/integrations/connect?code=' . rawurlencode( $code );
	}

	/**
	 * Address of the webhook route.
	 */
	public static function webhook_url(): string {
		return rest_url( self::ROUTE );
	}

	/**
	 * Whether Stackin can deliver to an address: HTTPS on a public host.
	 *
	 * @param string $url Address of the endpoint.
	 */
	public static function is_public( string $url ): bool {
		$host = trim( (string) wp_parse_url( $url, PHP_URL_HOST ), '[]' );

		if ( 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) ) {
			return false;
		}

		if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		}

		return str_contains( $host, '.' ) && 1 !== preg_match( '/\.(local|localhost|test|internal|invalid)$/i', $host );
	}

	/**
	 * Lists the store, then registers its endpoint.
	 *
	 * @return list<string>
	 */
	private function join(): array {
		$account = $this->accounts->get();
		$name    = $this->display_name();
		$panel   = $this->failure_of(
			fn () => $this->api->call( PanelClient::class, static fn ( PanelClient $client ) => $client->put_integration( $account['id'], $name ) )
		);
		$webhook = '' === $panel ? $this->failure_of( fn () => $this->register_webhook() ) : '';

		$this->accounts->update(
			array(
				'listed'        => '' === $panel || ( $account['listed'] && self::UNREACHABLE === $panel ),
				'panel_error'   => $panel,
				'webhook_error' => $webhook,
			)
		);

		return array_values( array_filter( array( $panel, $webhook ) ) );
	}

	/**
	 * Leaves exactly one endpoint of this store at Stackin, with the events the plugin handles.
	 *
	 * @throws ConnectionError When Stackin cannot reach this site.
	 */
	private function register_webhook(): void {
		$url = self::webhook_url();

		if ( ! self::is_public( $url ) ) {
			throw new ConnectionError( 'insecure_site' );
		}

		$stored    = $this->accounts->get()['webhook_id'];
		$kept      = null;
		$endpoints = $this->api->call( Webhooks::class, static fn ( Webhooks $client ): array => $client->list() );

		foreach ( $endpoints as $endpoint ) {
			$id          = (string) ( $endpoint['id'] ?? '' );
			$is_same_url = ( $endpoint['url'] ?? '' ) === $url;

			if ( ! ( $endpoint['is_active'] ?? true ) || ( $id !== $stored && ! $is_same_url ) ) {
				continue;
			}

			if ( $id === $stored && $is_same_url && '' !== $this->accounts->webhook_secret() ) {
				$kept = $endpoint;
			} else {
				$this->delete_webhook( $id );
			}
		}

		if ( null === $kept ) {
			$secret = bin2hex( random_bytes( 32 ) );
			$id     = $this->api->call( PanelClient::class, static fn ( PanelClient $client ): string => $client->create_webhook( $url, $secret, self::EVENTS ) );
			$this->accounts->keep_webhook( $id, $secret );

			return;
		}

		$events = (array) ( $kept['events'] ?? array() );

		if ( array() !== array_diff( self::EVENTS, $events ) || array() !== array_diff( $events, self::EVENTS ) ) {
			$this->api->call( PanelClient::class, static fn ( PanelClient $client ) => $client->update_webhook( $stored, self::EVENTS ) );
		}
	}

	/**
	 * Deletes one endpoint.
	 *
	 * @param string $id Id of the endpoint.
	 */
	private function delete_webhook( string $id ): void {
		$this->api->call( Webhooks::class, static fn ( Webhooks $client ) => $client->delete( $id ) );
	}

	/**
	 * Name of the store in the panel.
	 */
	private function display_name(): string {
		$name = trim( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );

		return mb_substr( '' === $name ? $this->accounts->get()['site'] : $name, 0, 255 );
	}

	/**
	 * Runs a step and names its failure, empty when it worked. Something that is already gone counts as removed.
	 *
	 * @param callable(): mixed $step Calls to the API.
	 */
	private function failure_of( callable $step ): string {
		try {
			$step();
		} catch ( ApiError $error ) {
			return match ( true ) {
				404 === $error->statusCode => '',
				'integration_owned_elsewhere' === $error->errorCode => self::OWNED_ELSEWHERE,
				'integration_owned_by_another_app' === $error->errorCode => self::ANOTHER_APP,
				429 === $error->statusCode, $error->statusCode >= 500 => self::UNREACHABLE,
				default => self::REFUSED,
			};
		} catch ( ConnectionError $error ) {
			return ConnectionError::INSECURE_SITE === $error->reason ? self::NOT_PUBLIC : self::REFUSED;
		} catch ( ConnectionFailedError | RuntimeException ) {
			return self::UNREACHABLE;
		}

		return '';
	}
}
