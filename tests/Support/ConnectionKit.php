<?php
/**
 * Connection of a store for the tests.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests\Support;

use Stackin\WooCommerce\Buyer\OwnFields;
use Stackin\WooCommerce\Connection\Api;
use Stackin\WooCommerce\Connection\Authorization;
use Stackin\WooCommerce\Connection\Cipher;
use Stackin\WooCommerce\Connection\Connection;
use Stackin\WooCommerce\Connection\ConnectionStore;
use Stackin\WooCommerce\Connection\DatabaseLock;
use Stackin\WooCommerce\Connection\OAuthServer;
use Stackin\WooCommerce\Invoice\Catalog;
use Stackin\WooCommerce\Invoice\InvoiceJob;
use Stackin\WooCommerce\Invoice\Issuer;
use Stackin\WooCommerce\Invoice\OrderReader;
use Stackin\WooCommerce\Order\OrderReport;
use Stackin\WooCommerce\Panel\AccountStore;
use Stackin\WooCommerce\Panel\Panel;

/**
 * The connection classes wired to the fake transports.
 */
final class ConnectionKit {

	public const COMPANY_ID = '00000000-0000-4000-8000-000000000001';

	/**
	 * API without a network.
	 *
	 * @var FakeStackin
	 */
	public readonly FakeStackin $stackin;

	/**
	 * OAuth server without a network.
	 *
	 * @var FakeOAuthServer
	 */
	public readonly FakeOAuthServer $oauth;

	/**
	 * Storage of the connection.
	 *
	 * @var ConnectionStore
	 */
	public readonly ConnectionStore $store;

	/**
	 * Lock between processes.
	 *
	 * @var DatabaseLock
	 */
	public readonly DatabaseLock $lock;

	/**
	 * Calls to the API.
	 *
	 * @var Api
	 */
	public readonly Api $api;

	/**
	 * Connects and disconnects the store.
	 *
	 * @var Authorization
	 */
	public readonly Authorization $authorization;

	/**
	 * Identity of the store in the panel.
	 *
	 * @var AccountStore
	 */
	public readonly AccountStore $accounts;

	/**
	 * Presence of the store in the panel.
	 *
	 * @var Panel
	 */
	public readonly Panel $panel;

	/**
	 * Background work of the NF-e. Its hooks are not added.
	 *
	 * @var InvoiceJob
	 */
	public readonly InvoiceJob $invoices;

	/**
	 * Wires the classes.
	 *
	 * @param string $api_key Value of STACKIN_API_KEY.
	 */
	public function __construct( string $api_key = '' ) {
		$this->stackin       = new FakeStackin();
		$this->oauth         = FakeOAuthServer::install();
		$this->store         = new ConnectionStore( new Cipher(), $api_key );
		$this->lock          = new DatabaseLock( 1 );
		$this->api           = new Api( $this->store, $this->lock, $this->stackin->attach( ... ) );
		$this->authorization = new Authorization( $this->store, $this->lock, new OAuthServer(), $this->api );
		$this->accounts      = new AccountStore( new Cipher() );
		$this->panel         = new Panel( $this->store, $this->api, $this->accounts, new DatabaseLock( 0, 'panel' ) );
		$issuer              = new Issuer( $this->api, $this->accounts, new Cipher(), new Catalog( $this->api ), new OrderReader( array( new OwnFields() ) ) );
		$this->invoices      = new InvoiceJob( $this->store, $issuer, new OrderReport( $this->store, $this->api, $this->accounts ) );
	}

	/**
	 * Stores an OAuth connection.
	 *
	 * @param int    $expires_in    Seconds until the access token expires.
	 * @param string $refresh_token Refresh token.
	 */
	public function connect( int $expires_in = 3600, string $refresh_token = 'refresh-1' ): Connection {
		$connection = new Connection(
			self::COMPANY_ID,
			'Loja Teste LTDA',
			'11222333000181',
			Connection::HOMOLOGATION,
			'stackin-client',
			'access-1',
			$refresh_token,
			time() + $expires_in,
			site: Connection::current_site()
		);

		$this->store->save( $connection );

		return $connection;
	}

	/**
	 * Changes the address of the site, which wp-env fixes in wp-config.php.
	 *
	 * @param string $url New address.
	 */
	public static function move_site( string $url ): void {
		add_filter( 'option_home', static fn (): string => $url, 20 );
	}

	/**
	 * Answer of GET /me/companies.
	 *
	 * @param int               $count       How many companies the credential reaches.
	 * @param list<string>|null $permissions Permissions of each one, null for those the plugin asks for.
	 * @return array<string, mixed>
	 */
	public static function companies( int $count = 1, ?array $permissions = null ): array {
		$company = array(
			'company_id'  => self::COMPANY_ID,
			'name'        => 'Loja Teste LTDA',
			'tax_id'      => '11222333000181',
			'permissions' => $permissions ?? Authorization::SCOPES,
		);

		return array(
			'environment' => 'homologation',
			'companies'   => $count > 0 ? array_fill( 0, $count, $company ) : array(),
		);
	}

	/**
	 * Answer of GET /company.
	 *
	 * @param array<string, mixed> $fields Fields that replace the defaults.
	 * @return array<string, mixed>
	 */
	public static function readiness( array $fields = array() ): array {
		return array_merge(
			array(
				'ready'                  => true,
				'missing'                => array(),
				'by_document_type'       => array(
					'nfe' => array(
						'ready'    => true,
						'missing'  => array(),
						'warnings' => array(),
					),
				),
				'fix_url'                => null,
				'certificate_expires_at' => '2027-05-10T12:00:00Z',
				'tax_regime'             => '1',
			),
			$fields
		);
	}
}
