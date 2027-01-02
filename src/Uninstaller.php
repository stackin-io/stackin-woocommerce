<?php
/**
 * Removal of the plugin.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce;

use Stackin\WooCommerce\Checkout\FieldRules;
use Stackin\WooCommerce\Connection\Authorization;
use Stackin\WooCommerce\Connection\ConnectionStore;
use Stackin\WooCommerce\Connection\OAuthServer;
use Stackin\WooCommerce\Images\ImageJob;
use Stackin\WooCommerce\Images\ImageState;
use Stackin\WooCommerce\Images\Media;
use Stackin\WooCommerce\Invoice\IssueSettings;
use Stackin\WooCommerce\Invoice\ProductLink;
use Stackin\WooCommerce\Panel\AccountStore;
use Stackin\WooCommerce\Panel\Panel;
use Stackin\WooCommerce\Products\Options;
use Stackin\WooCommerce\Products\StatusJob;

defined( 'ABSPATH' ) || exit;

/**
 * Takes the store out of the panel, revokes the connection and deletes what the plugin stored.
 */
final class Uninstaller {

	/**
	 * Takes its collaborators.
	 *
	 * @param OAuthServer     $server OAuth server of Stackin.
	 * @param ConnectionStore $store  Storage of the connection.
	 * @param Panel|null      $panel  Presence of the store in the panel, null without the bundled libraries.
	 */
	public function __construct(
		private readonly OAuthServer $server,
		private readonly ConnectionStore $store,
		private readonly ?Panel $panel
	) {}

	/**
	 * Removes everything.
	 */
	public function run(): void {
		$this->panel?->leave();
		$this->store->forget();

		$connection = $this->store->stored();

		if ( null !== $connection && '' !== $connection->refresh_token && $connection->belongs_here() ) {
			$this->server->revoke( $connection->refresh_token );
		}

		delete_option( ConnectionStore::OPTION );
		delete_option( Authorization::CLIENT_OPTION );
		delete_option( AccountStore::OPTION );
		delete_option( FieldRules::REQUIRE_OPTION );
		delete_option( ImageJob::AUTOMATIC_OPTION );

		foreach ( Options::all() as $option ) {
			delete_option( $option );
		}

		delete_post_meta_by_key( ProductLink::META );
		delete_post_meta_by_key( StatusJob::META );
		delete_post_meta_by_key( ImageState::META );
		delete_post_meta_by_key( ImageState::PROBLEMS_META );
		delete_post_meta_by_key( Media::ORIGIN_META );
		IssueSettings::delete();
	}
}
