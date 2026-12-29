<?php
/**
 * Lock of the token renewal.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Connection;

use Stackin\WooCommerce\Vendor\Stackin\OAuthLock;

defined( 'ABSPATH' ) || exit;

/**
 * Lets the SDK renew the tokens only while the pair it holds is the stored one.
 */
final class RenewalLock implements OAuthLock {

	/**
	 * Whether a renewal started and no new pair was kept.
	 *
	 * @var bool
	 */
	private bool $unfinished = false;

	/**
	 * Takes the connection the SDK was given.
	 *
	 * @param DatabaseLock    $lock       Lock between processes.
	 * @param ConnectionStore $store      Storage of the connection.
	 * @param Connection      $connection Connection whose tokens the SDK holds.
	 */
	public function __construct(
		private readonly DatabaseLock $lock,
		private readonly ConnectionStore $store,
		private Connection $connection
	) {}

	/**
	 * Waits for the other processes, then refuses a pair one of them replaced.
	 *
	 * @throws CallAgain When the stored pair is another one.
	 */
	public function acquire(): void {
		$this->lock->acquire();
		$this->store->forget();

		if ( $this->store->get()?->refresh_token !== $this->connection->refresh_token ) {
			$this->lock->release();

			throw new CallAgain( 'Another process replaced the tokens.' );
		}

		$this->unfinished = true;
	}

	/**
	 * Frees the other processes.
	 */
	public function release(): void {
		$this->lock->release();
	}

	/**
	 * Saves the new pair; the SDK calls it before it uses the pair.
	 *
	 * @param string $access_token  Access token.
	 * @param string $refresh_token Refresh token.
	 * @param int    $expires_at    Unix time when the access token expires.
	 */
	public function keep( #[\SensitiveParameter] string $access_token, #[\SensitiveParameter] string $refresh_token, int $expires_at ): void {
		$this->connection = $this->connection->with_tokens( $access_token, $refresh_token, $expires_at );
		$this->store->save( $this->connection );
		$this->unfinished = false;
	}

	/**
	 * Refresh token in force for the SDK.
	 */
	public function refresh_token(): string {
		return $this->connection->refresh_token;
	}

	/**
	 * Whether the last renewal got no new pair.
	 */
	public function failed(): bool {
		return $this->unfinished;
	}
}
