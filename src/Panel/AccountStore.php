<?php
/**
 * Identity of the store in the Stackin panel.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Panel;

use Stackin\WooCommerce\Connection\Cipher;
use Stackin\WooCommerce\Connection\Connection;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the id of the store, its webhook endpoint and what failed last.
 *
 * @phpstan-type Account array{id: string, site: string, listed: bool, webhook_id: string, webhook_secret: string, webhook_events: string, panel_error: string, webhook_error: string}
 */
final class AccountStore {

	public const OPTION = 'stackin_account';

	/**
	 * Takes the cipher that protects the webhook secret.
	 *
	 * @param Cipher $cipher Encrypts the secret.
	 */
	public function __construct( private readonly Cipher $cipher ) {}

	/**
	 * Every field; an id is created for a new store, and for a copy of another one.
	 *
	 * @return Account
	 */
	public function get(): array {
		$account = $this->stored();

		if ( null !== $account && Connection::current_site() === $account['site'] ) {
			return $account;
		}

		$account = array(
			'id'             => wp_generate_uuid4(),
			'site'           => Connection::current_site(),
			'listed'         => false,
			'webhook_id'     => '',
			'webhook_secret' => '',
			'webhook_events' => '',
			'panel_error'    => '',
			'webhook_error'  => '',
		);

		update_option( self::OPTION, $account, false );

		return $account;
	}

	/**
	 * Drops the value cached in this request, which another process may have replaced.
	 */
	public function forget(): void {
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Changes some fields.
	 *
	 * @param array<string, string|bool> $fields Fields to replace.
	 */
	public function update( array $fields ): void {
		update_option( self::OPTION, array_merge( $this->get(), $fields ), false );
	}

	/**
	 * Keeps a new webhook endpoint.
	 *
	 * @param string $id     Id of the endpoint.
	 * @param string $secret Secret that signs its deliveries.
	 */
	public function keep_webhook( string $id, #[\SensitiveParameter] string $secret ): void {
		$this->update(
			array(
				'webhook_id'     => $id,
				'webhook_secret' => $this->cipher->encrypt( $secret ),
			)
		);
	}

	/**
	 * Secret of the webhook endpoint, empty when this site has none. It writes nothing, because anyone can call the route that reads it.
	 */
	public function webhook_secret(): string {
		$account = $this->stored();

		if ( null === $account || Connection::current_site() !== $account['site'] ) {
			return '';
		}

		return (string) $this->cipher->decrypt( $account['webhook_secret'] );
	}

	/**
	 * Keeps the id for the address the store has now.
	 */
	public function adopt_site(): void {
		$account = $this->stored();

		if ( null !== $account ) {
			$account['site'] = Connection::current_site();
			update_option( self::OPTION, $account, false );
		}
	}

	/**
	 * The stored fields, also those of another site.
	 *
	 * @return Account|null
	 */
	private function stored(): ?array {
		$account = get_option( self::OPTION );

		if ( ! is_array( $account ) || empty( $account['id'] ) ) {
			return null;
		}

		return array(
			'id'             => (string) $account['id'],
			'site'           => (string) ( $account['site'] ?? '' ),
			'listed'         => (bool) ( $account['listed'] ?? false ),
			'webhook_id'     => (string) ( $account['webhook_id'] ?? '' ),
			'webhook_secret' => (string) ( $account['webhook_secret'] ?? '' ),
			'webhook_events' => (string) ( $account['webhook_events'] ?? '' ),
			'panel_error'    => (string) ( $account['panel_error'] ?? '' ),
			'webhook_error'  => (string) ( $account['webhook_error'] ?? '' ),
		);
	}
}
