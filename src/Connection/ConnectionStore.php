<?php
/**
 * Storage of the connection.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Connection;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the connection encrypted in one option.
 */
final class ConnectionStore {

	public const OPTION = 'stackin_connection';

	public const NONE       = 'none';
	public const CONNECTED  = 'connected';
	public const REVOKED    = 'revoked';
	public const UNREADABLE = 'unreadable';
	public const OTHER_KEY  = 'other_key';
	public const OTHER_SITE = 'other_site';

	/**
	 * Takes the cipher and the key of wp-config.php.
	 *
	 * @param Cipher $cipher  Encrypts the option.
	 * @param string $api_key Value of STACKIN_API_KEY, empty when it is not defined.
	 */
	public function __construct(
		private readonly Cipher $cipher,
		#[\SensitiveParameter]
		private readonly string $api_key = ''
	) {}

	/**
	 * API key of wp-config.php, empty when there is none.
	 */
	public function api_key(): string {
		return $this->api_key;
	}

	/**
	 * Fingerprint of the API key in force.
	 */
	public function key_fingerprint(): string {
		return $this->cipher->fingerprint( $this->api_key );
	}

	/**
	 * The connection in force, or null.
	 */
	public function get(): ?Connection {
		return self::CONNECTED === $this->status() ? $this->stored() : null;
	}

	/**
	 * Where the store stands: one of the class constants.
	 */
	public function status(): string {
		$option = get_option( self::OPTION );

		if ( false === $option ) {
			return self::NONE;
		}

		if ( self::REVOKED === $option ) {
			return self::REVOKED;
		}

		$connection = $this->stored();

		if ( null === $connection ) {
			return self::UNREADABLE;
		}

		if ( ! $connection->belongs_here() ) {
			return self::OTHER_SITE;
		}

		if ( '' === $this->api_key ) {
			return $connection->uses_key() ? self::NONE : self::CONNECTED;
		}

		return hash_equals( $this->key_fingerprint(), $connection->key_fingerprint ) ? self::CONNECTED : self::OTHER_KEY;
	}

	/**
	 * The stored connection, whether or not its credential is in force.
	 */
	public function stored(): ?Connection {
		$option = get_option( self::OPTION );
		$plain  = is_string( $option ) ? $this->cipher->decrypt( $option ) : null;

		return null === $plain ? null : Connection::from_array( json_decode( $plain, true ) );
	}

	/**
	 * Drops what this process has in memory, so the next read sees what another process saved.
	 */
	public function forget(): void {
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Saves the connection.
	 *
	 * @param Connection $connection Connection to keep.
	 * @throws RuntimeException When the database refuses it.
	 */
	public function save( Connection $connection ): void {
		$encrypted = $this->cipher->encrypt( (string) wp_json_encode( $connection->to_array() ) );

		if ( ! update_option( self::OPTION, $encrypted, false ) ) {
			throw new RuntimeException( 'The connection to Stackin could not be saved.' );
		}
	}

	/**
	 * Replaces the connection by the record that Stackin refused it.
	 */
	public function mark_revoked(): void {
		update_option( self::OPTION, self::REVOKED, false );
	}

	/**
	 * Removes the connection.
	 */
	public function clear(): void {
		delete_option( self::OPTION );
	}

	/**
	 * What a dump shows: never the API key.
	 *
	 * @return array<string, string>
	 */
	public function __debugInfo(): array {
		return array( 'status' => $this->status() );
	}
}
