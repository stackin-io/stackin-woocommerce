<?php
/**
 * Work of a webhook delivery.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Webhook;

use RuntimeException;
use Stackin\WooCommerce\Connection\Authorization;
use Stackin\WooCommerce\Connection\ConnectionStore;
use Stackin\WooCommerce\Connection\KeepAlive;
use Stackin\WooCommerce\Panel\Panel;

defined( 'ABSPATH' ) || exit;

/**
 * Handles a delivery in the background. Action Scheduler keeps finished jobs for 30 days unless the site changes it, which tells a repeated delivery.
 */
final class WebhookJob {

	public const HOOK = 'stackin_webhook_delivery';

	private const ATTEMPTS = 3;
	private const DELAY    = 5 * MINUTE_IN_SECONDS;

	/**
	 * Takes its collaborators.
	 *
	 * @param ConnectionStore $store         Storage of the connection.
	 * @param Authorization   $authorization Disconnects the store.
	 * @param Panel           $panel         Presence of the store in the panel.
	 */
	public function __construct(
		private readonly ConnectionStore $store,
		private readonly Authorization $authorization,
		private readonly Panel $panel
	) {}

	/**
	 * Adds the hook.
	 */
	public function register(): void {
		add_action( self::HOOK, array( $this, 'run' ), 10, 3 );
	}

	/**
	 * Queues a delivery, unless it was queued before.
	 *
	 * @param string $event       Event of the delivery.
	 * @param string $delivery_id Id of the delivery.
	 * @return bool Whether the delivery is new.
	 * @throws RuntimeException When Action Scheduler does not store the job.
	 */
	public static function enqueue( string $event, string $delivery_id ): bool {
		$arguments = array( $event, $delivery_id );
		$known     = as_get_scheduled_actions(
			array(
				'hook'     => self::HOOK,
				'args'     => $arguments,
				'group'    => KeepAlive::GROUP,
				'per_page' => 1,
			),
			'ids'
		);

		if ( array() !== $known ) {
			return false;
		}

		if ( 0 === as_enqueue_async_action( self::HOOK, $arguments, KeepAlive::GROUP ) ) {
			throw new RuntimeException( 'The webhook delivery was not queued.' );
		}

		return true;
	}

	/**
	 * Removes the pending jobs, when the plugin is deactivated.
	 */
	public static function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK );
		}
	}

	/**
	 * Handles one delivery.
	 *
	 * @param string $event       Event of the delivery.
	 * @param string $delivery_id Id of the delivery.
	 * @param int    $attempt     Which attempt this is.
	 */
	public function run( string $event, string $delivery_id, int $attempt = 1 ): void {
		if ( 'integration.disconnect' === $event && null !== $this->store->get() ) {
			$this->disconnect( $event, $delivery_id, $attempt );
		}
	}

	/**
	 * Takes the store out of the panel and ends the connection, as the button of the settings tab does.
	 * While Stackin does not confirm the removal it tries again, because only a connected store can ask for it.
	 *
	 * @param string $event       Event of the delivery.
	 * @param string $delivery_id Id of the delivery.
	 * @param int    $attempt     Which attempt this is.
	 */
	private function disconnect( string $event, string $delivery_id, int $attempt ): void {
		$failures = $this->panel->leave();

		if ( array() !== $failures && $attempt < self::ATTEMPTS ) {
			as_schedule_single_action( time() + self::DELAY, self::HOOK, array( $event, $delivery_id, $attempt + 1 ), KeepAlive::GROUP );

			return;
		}

		if ( ! $this->authorization->disconnect() ) {
			$failures[] = 'not_revoked';
		}

		$logger = wc_get_logger();
		$logger->info( 'The store was disconnected from the Stackin panel.', array( 'source' => 'stackin' ) );

		if ( array() !== $failures ) {
			$logger->warning( 'Stackin did not confirm the whole disconnection: ' . implode( ', ', $failures ), array( 'source' => 'stackin' ) );
		}
	}
}
