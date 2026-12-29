<?php
/**
 * Removal of the plugin.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce;

use Stackin\WooCommerce\Connection\Authorization;
use Stackin\WooCommerce\Connection\Cipher;
use Stackin\WooCommerce\Connection\ConnectionStore;
use Stackin\WooCommerce\Connection\OAuthServer;

defined( 'ABSPATH' ) || exit;

/**
 * Revokes the connection and deletes what the plugin stored.
 */
final class Uninstaller {

	/**
	 * Takes the OAuth server that revokes the connection.
	 *
	 * @param OAuthServer $server OAuth server of Stackin.
	 */
	public function __construct( private readonly OAuthServer $server ) {}

	/**
	 * Removes everything.
	 */
	public function run(): void {
		$connection = ( new ConnectionStore( new Cipher() ) )->stored();

		if ( null !== $connection && '' !== $connection->refresh_token && $connection->belongs_here() ) {
			$this->server->revoke( $connection->refresh_token );
		}

		delete_option( ConnectionStore::OPTION );
		delete_option( Authorization::CLIENT_OPTION );
	}
}
