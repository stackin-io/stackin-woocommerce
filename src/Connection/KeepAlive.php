<?php
/**
 * Daily use of the connection.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Connection;

use Stackin\WooCommerce\Panel\Panel;

defined( 'ABSPATH' ) || exit;

/**
 * Syncs the panel every day, which also renews the tokens: an unused refresh token expires in 30 days.
 */
final class KeepAlive {

	public const HOOK  = 'stackin_keep_connection';
	public const GROUP = 'stackin';

	/**
	 * Takes its collaborators.
	 *
	 * @param ConnectionStore $store Storage of the connection.
	 * @param Panel           $panel Presence of the store in the panel.
	 */
	public function __construct(
		private readonly ConnectionStore $store,
		private readonly Panel $panel
	) {}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( self::HOOK, array( $this, 'run' ) );
		add_action( 'admin_init', array( $this, 'schedule' ) );
		add_action( 'update_option_blogname', array( $this, 'rename' ) );
	}

	/**
	 * Schedules the daily run while the store is connected, starting now, and syncs soon after an update that handles other events.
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
			as_schedule_recurring_action( time(), DAY_IN_SECONDS, self::HOOK, array(), self::GROUP );
		}

		if ( $this->panel->claim_new_events() ) {
			as_enqueue_async_action( self::HOOK, array(), self::GROUP );
		}
	}

	/**
	 * Syncs soon after the site gets another title, which names the store in the panel.
	 */
	public function rename(): void {
		if ( null !== $this->store->get() ) {
			as_enqueue_async_action( self::HOOK, array(), self::GROUP );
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
	 * Syncs once and logs what failed.
	 */
	public function run(): void {
		$failures = $this->panel->sync();

		if ( array() !== $failures ) {
			wc_get_logger()->warning( 'The sync with the Stackin panel failed: ' . implode( ', ', $failures ), array( 'source' => 'stackin' ) );
		}
	}
}
