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
use Stackin\WooCommerce\Vendor\Stackin\Errors\InvoiceError;
use Stackin\WooCommerce\Vendor\Stackin\Webhooks;

defined( 'ABSPATH' ) || exit;

/**
 * Lists the store in the panel with its webhook endpoint, and takes both away.
 */
final class Panel {

	public const HOST = 'app.stackin.io';

	public const ROUTE_NAMESPACE = 'stackin/v1';
	public const ROUTE_PATH      = '/webhook';

	public const DISCONNECT = 'integration.disconnect';
	public const ORDERS     = array( 'integration.order_retry', 'integration.order_issue' );
	public const INVOICES   = array( 'invoice.authorized', 'invoice.rejected', 'invoice.cancelled' );
	public const EVENTS     = array( self::DISCONNECT, ...self::ORDERS, ...self::INVOICES );

	public const OWNED_ELSEWHERE = 'owned_elsewhere';
	public const ANOTHER_APP     = 'another_app';
	public const NOT_PUBLIC      = 'not_public';
	public const REFUSED         = 'refused';
	public const UNREACHABLE     = 'unreachable';
	public const BUSY            = 'busy';

	private const WAIT = 20;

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

		return $this->exclusively( fn (): array => $this->join(), 0 );
	}

	/**
	 * Whether the endpoint was registered for other events than those the plugin handles now, as after an update. It says so once.
	 */
	public function claim_new_events(): bool {
		$account = $this->accounts->get();
		$events  = implode( ',', self::EVENTS );

		if ( '' === $account['webhook_id'] || $events === $account['webhook_events'] ) {
			return false;
		}

		$this->accounts->update( array( 'webhook_events' => $events ) );

		return true;
	}

	/**
	 * Marks the store as uninstalled and removes its webhook endpoint, after a sync in progress ends.
	 *
	 * @return list<string> What failed, as class constants.
	 */
	public function leave(): array {
		if ( null === $this->store->get() ) {
			return array();
		}

		return $this->exclusively( fn (): array => $this->withdraw(), self::WAIT );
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

		if ( '' !== $failure ) {
			$error = self::UNREACHABLE === $failure ? new ConnectionError( 'unreachable' ) : new ConnectionError( 'panel_refused' );

			throw $error;
		}

		if ( '' === $code ) {
			$this->accounts->update( array( 'listed' => false ) );

			throw new ConnectionError( 'not_listed' );
		}

		return 'https://' . self::HOST . '/integrations/connect?code=' . rawurlencode( $code );
	}

	/**
	 * Address of the webhook route.
	 */
	public static function webhook_url(): string {
		return rest_url( self::ROUTE_NAMESPACE . self::ROUTE_PATH );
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
	 * Runs a change of the panel while no other process makes one.
	 *
	 * @param callable(): list<string> $change  Makes the change and returns what failed.
	 * @param int                      $timeout Seconds to wait for the other process.
	 * @return list<string>
	 */
	private function exclusively( callable $change, int $timeout ): array {
		try {
			$this->lock->acquire( $timeout );
		} catch ( RuntimeException ) {
			return array( self::BUSY );
		}

		try {
			$this->accounts->forget();

			return $change();
		} finally {
			$this->lock->release();
		}
	}

	/**
	 * Removes the store and every endpoint of its address. What fails stays recorded, to be tried again.
	 *
	 * @return list<string>
	 */
	private function withdraw(): array {
		$account = $this->accounts->get();
		$panel   = $this->failure_of(
			fn () => $this->api->call( PanelClient::class, static fn ( PanelClient $client ) => $client->delete_integration( $account['id'] ) )
		);
		$webhook = $this->failure_of(
			function () use ( $account ): void {
				foreach ( $this->endpoints( $account['webhook_id'] ) as $endpoint ) {
					$this->delete_webhook( (string) $endpoint['id'] );
				}
			}
		);

		if ( '' === $panel ) {
			$this->accounts->update( array( 'listed' => false ) );
		}

		if ( '' === $webhook ) {
			$this->accounts->update(
				array(
					'webhook_id'     => '',
					'webhook_secret' => '',
				)
			);
		}

		return array_values( array_filter( array( $panel, $webhook ) ) );
	}

	/**
	 * Active endpoints of this store: the stored one and those of its address.
	 *
	 * @param string $stored Id of the stored endpoint.
	 * @return list<array<array-key, mixed>>
	 */
	private function endpoints( string $stored ): array {
		$endpoints = $this->api->call( Webhooks::class, static fn ( Webhooks $client ): array => $client->list() );
		$is_ours   = static fn ( mixed $endpoint ): bool => is_array( $endpoint )
			&& ! empty( $endpoint['id'] )
			&& ( $endpoint['is_active'] ?? true )
			&& ( $endpoint['id'] === $stored || ( $endpoint['url'] ?? '' ) === self::webhook_url() );

		return array_values( array_filter( $endpoints, $is_ours ) );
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

		$stored = $this->accounts->get()['webhook_id'];
		$kept   = null;

		foreach ( $this->endpoints( $stored ) as $endpoint ) {
			if ( $endpoint['id'] === $stored && ( $endpoint['url'] ?? '' ) === $url && '' !== $this->accounts->webhook_secret() ) {
				$kept = $endpoint;
			} else {
				$this->delete_webhook( (string) $endpoint['id'] );
			}
		}

		if ( null === $kept ) {
			$secret = bin2hex( random_bytes( 32 ) );
			$id     = $this->api->call( PanelClient::class, static fn ( PanelClient $client ): string => $client->create_webhook( $url, $secret, self::EVENTS ) );
			$this->accounts->keep_webhook( $id, $secret );
			$this->accounts->update( array( 'webhook_events' => implode( ',', self::EVENTS ) ) );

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
		} catch ( InvoiceError ) {
			return self::REFUSED;
		}

		return '';
	}
}
