<?php
/**
 * Daily use of the connection.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Connection;

use Exception;
use Stackin\WooCommerce\Vendor\Stackin\Invoice;

defined( 'ABSPATH' ) || exit;

/**
 * Renews the tokens every day, because an unused refresh token expires in 30 days.
 */
final class KeepAlive {

	public const HOOK  = 'stackin_keep_connection';
	public const GROUP = 'stackin';

	/**
	 * Takes its collaborators.
	 *
	 * @param ConnectionStore $store Storage of the connection.
	 * @param Api             $api   Calls to the API.
	 */
	public function __construct(
		private readonly ConnectionStore $store,
		private readonly Api $api
	) {}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( self::HOOK, array( $this, 'run' ) );
		add_action( 'admin_init', array( $this, 'schedule' ) );
	}

	/**
	 * Schedules the daily run while the store is connected.
	 */
	public function schedule(): void {
		$scheduled = as_has_scheduled_action( self::HOOK, array(), self::GROUP );

		if ( null === $this->store->get() ) {
			if ( $scheduled ) {
				self::unschedule();
			}

			return;
		}

		if ( ! $scheduled ) {
			as_schedule_recurring_action( time() + DAY_IN_SECONDS, DAY_IN_SECONDS, self::HOOK, array(), self::GROUP );
		}
	}

	/**
	 * Removes the daily run, when the plugin is deactivated.
	 */
	public static function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, array(), self::GROUP );
		}
	}

	/**
	 * Uses the credential once, which renews it when it has expired.
	 */
	public function run(): void {
		if ( null === $this->store->get() ) {
			return;
		}

		try {
			$this->api->call( Invoice::class, static fn ( Invoice $client ): array => $client->companies() );
		} catch ( Exception $error ) {
			wc_get_logger()->warning( 'The connection to Stackin could not be checked: ' . $error->getMessage(), array( 'source' => 'stackin' ) );
		}
	}
}
