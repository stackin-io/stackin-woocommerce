<?php
/**
 * REST route of the webhook endpoint.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Webhook;

use RuntimeException;
use Stackin\WooCommerce\Connection\Connection;
use Stackin\WooCommerce\Connection\ConnectionStore;
use Stackin\WooCommerce\Connection\DatabaseLock;
use Stackin\WooCommerce\Panel\AccountStore;
use Stackin\WooCommerce\Panel\Panel;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Receives the deliveries of Stackin and queues those meant for this store.
 */
final class WebhookRoute {

	private const PROVIDER = 'woocommerce';
	private const USED     = 'stackin_webhook_used_';

	/**
	 * Takes its collaborators.
	 *
	 * @param ConnectionStore $store    Storage of the connection.
	 * @param AccountStore    $accounts Identity of the store and secret of its endpoint.
	 * @param DatabaseLock    $lock     Lock that keeps one delivery from being queued twice.
	 */
	public function __construct(
		private readonly ConnectionStore $store,
		private readonly AccountStore $accounts,
		private readonly DatabaseLock $lock
	) {}

	/**
	 * Adds the hook.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'add_route' ) );
	}

	/**
	 * Adds the route. It is public because the signature of each delivery proves its origin.
	 */
	public function add_route(): void {
		register_rest_route(
			Panel::ROUTE_NAMESPACE,
			Panel::ROUTE_PATH,
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'receive' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Checks a delivery, queues it and answers at once.
	 *
	 * @param WP_REST_Request $request Delivery.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function receive( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$body      = (string) $request->get_body();
		$signature = (string) $request->get_header( 'Stackin-Signature' );

		if ( ! Signature::is_valid( $signature, $body, $this->accounts->webhook_secret() ) ) {
			return new WP_Error( 'stackin_invalid_signature', __( 'The signature is not valid.', 'stackin-nfe-for-woocommerce' ), array( 'status' => 401 ) );
		}

		$delivery_id = (string) $request->get_header( 'Stackin-Delivery-Id' );

		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{1,64}$/D', $delivery_id ) ) {
			return new WP_Error( 'stackin_invalid_delivery', __( 'The delivery has no valid id.', 'stackin-nfe-for-woocommerce' ), array( 'status' => 400 ) );
		}

		$envelope   = json_decode( $body, true );
		$connection = $this->store->get();

		if ( ! is_array( $envelope ) || null === $connection || ! $this->is_for_this_store( $envelope, $connection ) ) {
			return new WP_REST_Response( array( 'status' => 'ignored' ) );
		}

		try {
			$is_new = $this->lock->hold( static fn (): bool => self::enqueue_once( $signature, $envelope['event'], $delivery_id, $connection->id ) );
		} catch ( RuntimeException ) {
			return new WP_Error( 'stackin_not_queued', __( 'The delivery was not queued. Send it again.', 'stackin-nfe-for-woocommerce' ), array( 'status' => 503 ) );
		}

		return new WP_REST_Response( array( 'status' => $is_new ? 'queued' : 'repeated' ) );
	}

	/**
	 * Queues a delivery whose signature was not used yet. The id of a delivery is not signed, so it does not tell a replay by itself.
	 *
	 * @param string $signature     Value of the Stackin-Signature header, already checked.
	 * @param string $event         Event of the delivery.
	 * @param string $delivery_id   Id of the delivery.
	 * @param string $connection_id Id of the connection in force.
	 * @return bool Whether the delivery is new.
	 */
	private static function enqueue_once( string $signature, string $event, string $delivery_id, string $connection_id ): bool {
		$used = self::USED . hash( 'sha256', $signature );

		if ( false !== get_transient( $used ) ) {
			return false;
		}

		$is_new = WebhookJob::enqueue( $event, $delivery_id, $connection_id );
		set_transient( $used, '1', 2 * Signature::TOLERANCE );

		return $is_new;
	}

	/**
	 * Whether the plugin handles the event and it is about this store, its company and its environment.
	 *
	 * @param array<array-key, mixed> $envelope   Signed body.
	 * @param Connection              $connection Connection in force.
	 */
	private function is_for_this_store( array $envelope, Connection $connection ): bool {
		$data = is_array( $envelope['data'] ?? null ) ? $envelope['data'] : array();

		return in_array( $envelope['event'] ?? null, Panel::EVENTS, true )
			&& ( $envelope['company_id'] ?? null ) === $connection->company_id
			&& ( $envelope['environment'] ?? null ) === $connection->environment
			&& self::PROVIDER === ( $data['provider'] ?? null )
			&& ( $data['external_account_id'] ?? null ) === $this->accounts->get()['id'];
	}
}
