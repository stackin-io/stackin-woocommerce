<?php
/**
 * REST route of the webhook endpoint.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Webhook;

use ActionScheduler;
use ActionScheduler_AsyncRequest_QueueRunner;
use Closure;
use RuntimeException;
use Stackin\WooCommerce\Connection\Connection;
use Stackin\WooCommerce\Connection\ConnectionStore;
use Stackin\WooCommerce\Connection\DatabaseLock;
use Stackin\WooCommerce\Invoice\InvoiceJob;
use Stackin\WooCommerce\Invoice\OrderReader;
use Stackin\WooCommerce\Panel\AccountStore;
use Stackin\WooCommerce\Panel\Panel;
use WC_Order;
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

		if ( ! is_array( $envelope ) || null === $connection || ! self::is_for_this_company( $envelope, $connection ) ) {
			return new WP_REST_Response( array( 'status' => 'ignored' ) );
		}

		$data = is_array( $envelope['data'] ?? null ) ? $envelope['data'] : array();
		$job  = $this->job( (string) $envelope['event'], $data, $delivery_id, $connection );

		if ( null === $job ) {
			return new WP_REST_Response( array( 'status' => 'ignored' ) );
		}

		try {
			$is_new = $this->lock->hold( static fn (): bool => self::enqueue_once( $signature, $delivery_id, $job ) );
		} catch ( RuntimeException ) {
			return new WP_Error( 'stackin_not_queued', __( 'The delivery was not queued. Send it again.', 'stackin-nfe-for-woocommerce' ), array( 'status' => 503 ) );
		}

		if ( $is_new ) {
			self::start_queue();
		}

		return new WP_REST_Response( array( 'status' => $is_new ? 'queued' : 'repeated' ) );
	}

	/**
	 * Queues a delivery whose signature and id were not used yet. The id is not signed, so it does not tell a replay by itself, and Stackin signs again each time it repeats a delivery.
	 *
	 * @param string          $signature   Value of the Stackin-Signature header, already checked.
	 * @param string          $delivery_id Id of the delivery.
	 * @param Closure(): bool $job         Queues the work and says whether it is new.
	 * @return bool Whether the delivery is new.
	 */
	private static function enqueue_once( string $signature, string $delivery_id, Closure $job ): bool {
		$used = self::USED . hash( 'sha256', $signature );
		$seen = self::USED . hash( 'sha256', "id:{$delivery_id}" );

		if ( false !== get_transient( $used ) || false !== get_transient( $seen ) ) {
			return false;
		}

		$is_new = $job();
		set_transient( $used, '1', 2 * Signature::TOLERANCE );
		set_transient( $seen, '1', DAY_IN_SECONDS );

		return $is_new;
	}

	/**
	 * Work of an event about this store, or null for any other one. An invoice event only says which order to look up at Stackin.
	 *
	 * @param string                  $event       Event of the delivery.
	 * @param array<array-key, mixed> $data        Data of the event.
	 * @param string                  $delivery_id Id of the delivery.
	 * @param Connection              $connection  Connection in force.
	 * @return (Closure(): bool)|null
	 */
	private function job( string $event, array $data, string $delivery_id, Connection $connection ): ?Closure {
		$account = $this->accounts->get()['id'];

		if ( ! in_array( $event, Panel::INVOICES, true ) ) {
			if ( self::PROVIDER !== ( $data['provider'] ?? null ) || ( $data['external_account_id'] ?? null ) !== $account ) {
				return null;
			}

			return Panel::DISCONNECT === $event ? static fn (): bool => WebhookJob::enqueue( $event, $delivery_id, $connection->id ) : self::order_job( $data );
		}

		$reference = is_string( $data['external_reference'] ?? null ) ? $data['external_reference'] : '';
		$order_id  = (int) substr( $reference, (int) strrpos( $reference, ':' ) + 1 );

		if ( $order_id <= 0 || OrderReader::reference( $account, $order_id ) !== $reference ) {
			return null;
		}

		return static fn (): bool => InvoiceJob::enqueue_check( $order_id );
	}

	/**
	 * Work of an order the merchant asked for in the panel, or null when the store does not have it.
	 *
	 * @param array<array-key, mixed> $data Data of the event.
	 * @return (Closure(): bool)|null
	 */
	private static function order_job( array $data ): ?Closure {
		$value    = $data['external_order_id'] ?? null;
		$order_id = is_string( $value ) && ctype_digit( $value ) ? (int) $value : 0;

		if ( 0 === $order_id || ! wc_get_order( $order_id ) instanceof WC_Order ) {
			wc_get_logger()->warning( 'The Stackin panel asked for the NF-e of an order that this store does not have.', array( 'source' => 'stackin' ) );

			return null;
		}

		return static fn (): bool => InvoiceJob::enqueue_ask( $order_id );
	}

	/**
	 * Starts the queue in another request, as Action Scheduler does in the admin. Without it a store with no visits keeps the delivery waiting.
	 */
	private static function start_queue(): void {
		( new ActionScheduler_AsyncRequest_QueueRunner( ActionScheduler::store() ) )->maybe_dispatch();
	}

	/**
	 * Whether the plugin handles the event and it is about the company and the environment of the store.
	 *
	 * @param array<array-key, mixed> $envelope   Signed body.
	 * @param Connection              $connection Connection in force.
	 */
	private static function is_for_this_company( array $envelope, Connection $connection ): bool {
		return in_array( $envelope['event'] ?? null, Panel::EVENTS, true )
			&& ( $envelope['company_id'] ?? null ) === $connection->company_id
			&& ( $envelope['environment'] ?? null ) === $connection->environment;
	}
}
