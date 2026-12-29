<?php
/**
 * Lock shared by every PHP process of the store.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Connection;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * A named lock of the database, which frees it when the process ends.
 */
final class DatabaseLock {

	/**
	 * Takes the wait limit.
	 *
	 * @param int $timeout Seconds to wait for another process.
	 */
	public function __construct( private readonly int $timeout = 15 ) {}

	/**
	 * Waits for the lock.
	 *
	 * @throws RuntimeException When another process keeps it for longer than the timeout.
	 */
	public function acquire(): void {
		global $wpdb;

		$taken = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $this->name(), $this->timeout ) );

		if ( '1' !== (string) $taken ) {
			throw new RuntimeException( 'The connection to Stackin is busy in another process.' );
		}
	}

	/**
	 * Frees the lock.
	 */
	public function release(): void {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $this->name() ) );
	}

	/**
	 * Runs a function while holding the lock.
	 *
	 * @template T
	 * @param callable(): T $work Function to run.
	 * @return T
	 */
	public function hold( callable $work ): mixed {
		$this->acquire();

		try {
			return $work();
		} finally {
			$this->release();
		}
	}

	/**
	 * Name of the lock, which the database server shares between sites.
	 */
	public function name(): string {
		global $wpdb;

		return 'stackin_' . md5( $wpdb->dbname . $wpdb->prefix );
	}
}
