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
	 * Takes the wait limit and what the lock protects.
	 *
	 * @param int    $timeout Seconds to wait for another process.
	 * @param string $purpose Word that tells one lock from another.
	 */
	public function __construct(
		private readonly int $timeout = 15,
		private readonly string $purpose = 'connection'
	) {}

	/**
	 * Waits for the lock.
	 *
	 * @param int|null $timeout Seconds to wait, null for the limit of the lock.
	 * @throws RuntimeException When another process keeps it for longer than the timeout.
	 */
	public function acquire( ?int $timeout = null ): void {
		global $wpdb;

		$taken = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $this->name(), $timeout ?? $this->timeout ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( '1' !== (string) $taken ) {
			throw new RuntimeException( 'The connection to Stackin is busy in another process.' );
		}
	}

	/**
	 * Frees the lock.
	 */
	public function release(): void {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $this->name() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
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

		return "stackin_{$this->purpose}_" . md5( $wpdb->dbname . $wpdb->prefix );
	}
}
