<?php
/**
 * Connector routes of the Stackin API.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Panel;

use stdClass;
use Stackin\WooCommerce\Vendor\Stackin\Client;

defined( 'ABSPATH' ) || exit;

/**
 * The routes of an integration that the SDK does not have.
 */
final class PanelClient extends Client {

	private const PROVIDER = 'woocommerce';

	/**
	 * Lists the store in the panel, or updates it.
	 *
	 * @param string $account_id   Id of the store.
	 * @param string $display_name Name of the store.
	 */
	public function put_integration( string $account_id, string $display_name ): void {
		$this->send(
			'PUT',
			self::path( $account_id ),
			array(
				'display_name'    => $display_name,
				'status'          => 'active',
				'settings_schema' => array(
					'type'       => 'object',
					'properties' => new stdClass(),
				),
				'settings'        => new stdClass(),
			)
		);
	}

	/**
	 * Marks the store as uninstalled in the panel.
	 *
	 * @param string $account_id Id of the store.
	 */
	public function delete_integration( string $account_id ): void {
		$this->send( 'DELETE', self::path( $account_id ) );
	}

	/**
	 * Replaces the state of an order in the panel.
	 *
	 * @param string               $account_id Id of the store.
	 * @param string               $order_id   Id of the order.
	 * @param array<string, mixed> $state      Whole state of the order.
	 */
	public function put_order( string $account_id, string $order_id, array $state ): void {
		$this->send( 'PUT', self::path( $account_id ) . '/orders/' . rawurlencode( $order_id ), $state );
	}

	/**
	 * One-time code that opens the store in the panel.
	 *
	 * @param string $account_id Id of the store.
	 */
	public function handoff( string $account_id ): string {
		return (string) ( $this->request( 'POST', self::path( $account_id ) . '/handoff' )['code'] ?? '' );
	}

	/**
	 * Registers a webhook endpoint and returns its id.
	 *
	 * @param string       $url    Address of the endpoint.
	 * @param string       $secret Secret that signs the deliveries.
	 * @param list<string> $events Events to receive.
	 */
	public function create_webhook( string $url, #[\SensitiveParameter] string $secret, array $events ): string {
		$endpoint = $this->request(
			'POST',
			'/webhooks',
			array(
				'url'    => $url,
				'secret' => $secret,
				'events' => $events,
			)
		);

		return (string) ( $endpoint['id'] ?? '' );
	}

	/**
	 * Replaces the events of a webhook endpoint.
	 *
	 * @param string       $id     Id of the endpoint.
	 * @param list<string> $events Events to receive.
	 */
	public function update_webhook( string $id, array $events ): void {
		$this->send( 'PATCH', '/webhooks/' . rawurlencode( $id ), array( 'events' => $events ) );
	}

	/**
	 * Path of the store.
	 *
	 * @param string $account_id Id of the store.
	 */
	private static function path( string $account_id ): string {
		return '/integrations/' . self::PROVIDER . '/' . rawurlencode( $account_id );
	}
}
