<?php
/**
 * Connecting and disconnecting the store.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests\Connection;

use Stackin\WooCommerce\Connection\Authorization;
use Stackin\WooCommerce\Connection\ConnectionError;
use Stackin\WooCommerce\Connection\ConnectionStore;
use Stackin\WooCommerce\Tests\Support\ConnectionKit;
use WP_UnitTestCase;

/**
 * Covers Authorization and OAuthServer.
 */
final class AuthorizationTest extends WP_UnitTestCase {

	private const USER = 7;

	/**
	 * Gives the site an HTTPS admin address.
	 */
	public function set_up(): void {
		parent::set_up();
		add_filter( 'admin_url', static fn ( string $url ): string => (string) preg_replace( '#^http://[^/]+#', 'https://loja.example', $url ) );
	}

	/**
	 * The consent page gets the S256 challenge of a verifier that stays in the store.
	 */
	public function test_starts_with_pkce_and_state(): void {
		$kit     = new ConnectionKit();
		$query   = $this->begin( $kit );
		$pending = get_transient( 'stackin_oauth_pending_' . self::USER );

		$this->assertSame( 'https://loja.example/wp-admin/admin-post.php?action=stackin_callback', $query['redirect_uri'] );
		$this->assertSame( 'S256', $query['code_challenge_method'] );
		$this->assertSame( rtrim( strtr( base64_encode( hash( 'sha256', $pending['verifier'], true ) ), '+/', '-_' ), '=' ), $query['code_challenge'] );
		$this->assertSame( $pending['state'], $query['state'] );
		$this->assertSame( 'invoice:issue invoice:read integration:read webhook:manage', $query['scope'] );
		$this->assertSame( 64, strlen( $pending['verifier'] ) );
	}

	/**
	 * The store registers its client once, and again only for another callback address.
	 */
	public function test_registers_one_client(): void {
		$kit = new ConnectionKit();
		$this->begin( $kit );
		$this->begin( $kit );
		$first = $kit->oauth->sent( '/oauth/register' );

		add_filter( 'admin_url', static fn ( string $url ): string => str_replace( 'loja.example', 'nova.example', $url ), 20 );
		$this->begin( $kit );

		$this->assertCount( 1, $first );
		$this->assertSame( array( 'https://nova.example/wp-admin/admin-post.php?action=stackin_callback' ), $kit->oauth->requests[1]['body']['redirect_uris'] );
	}

	/**
	 * A public site without HTTPS sends nothing to Stackin.
	 */
	public function test_refuses_a_site_without_https(): void {
		add_filter( 'admin_url', static fn ( string $url ): string => str_replace( 'https://', 'http://', $url ), 20 );
		$kit = new ConnectionKit();

		$this->assert_fails( ConnectionError::INSECURE_SITE, fn () => $kit->authorization->begin( self::USER ) );
		$this->assertSame( array(), $kit->oauth->requests );
	}

	/**
	 * An approved callback stores the company, the environment and the tokens.
	 */
	public function test_connects_with_an_approved_callback(): void {
		$kit   = new ConnectionKit();
		$query = $this->begin( $kit );
		$kit->stackin->will_answer( 200, ConnectionKit::companies() );

		$kit->authorization->complete( self::USER, $this->approval( $query['state'] ) );

		$connection = $kit->store->get();
		$this->assertSame( 'Loja Teste LTDA', $connection?->company_name );
		$this->assertSame( 'homologation', $connection->environment );
		$this->assertSame( 'refresh-1', $connection->refresh_token );
		$this->assertSame( 'the-code', $kit->oauth->sent( '/oauth/token' )[0]['code'] );
		$this->assertSame( $query['redirect_uri'], $kit->oauth->sent( '/oauth/token' )[0]['redirect_uri'] );
		$this->assertSame( array(), $kit->oauth->sent( '/oauth/revoke' ) );
	}

	/**
	 * A callback nobody asked for, or changed on the way, reaches neither the token route nor the storage.
	 *
	 * @dataProvider forged_callbacks
	 *
	 * @param array<string, string> $change Fields that replace those of the approval.
	 * @param int                   $user   User who comes back.
	 */
	public function test_refuses_a_forged_callback( array $change, int $user = self::USER ): void {
		$kit   = new ConnectionKit();
		$query = $this->begin( $kit );

		$this->assert_fails(
			ConnectionError::INVALID_STATE,
			fn () => $kit->authorization->complete( $user, array_merge( $this->approval( $query['state'] ), $change ) )
		);
		$this->assertSame( array(), $kit->oauth->sent( '/oauth/token' ) );
		$this->assertSame( ConnectionStore::NONE, $kit->store->status() );
	}

	/**
	 * Forged callbacks.
	 *
	 * @return array<string, array{0: array<string, string>, 1?: int}>
	 */
	public static function forged_callbacks(): array {
		return array(
			'wrong state'    => array( array( 'state' => 'other' ) ),
			'no state'       => array( array( 'state' => '' ) ),
			'another issuer' => array( array( 'iss' => 'https://evil.example' ) ),
			'no issuer'      => array( array( 'iss' => '' ) ),
			'another user'   => array( array(), 8 ),
		);
	}

	/**
	 * The state works once.
	 */
	public function test_refuses_a_repeated_callback(): void {
		$kit   = new ConnectionKit();
		$query = $this->begin( $kit );
		$kit->stackin->will_answer( 200, ConnectionKit::companies() );
		$kit->authorization->complete( self::USER, $this->approval( $query['state'] ) );

		$this->assert_fails( ConnectionError::INVALID_STATE, fn () => $kit->authorization->complete( self::USER, $this->approval( $query['state'] ) ) );
	}

	/**
	 * A refused consent stores nothing.
	 */
	public function test_stores_nothing_when_denied(): void {
		$kit   = new ConnectionKit();
		$query = $this->begin( $kit );

		$this->assert_fails(
			ConnectionError::DENIED,
			fn () => $kit->authorization->complete( self::USER, array( 'error' => 'access_denied' ) + $this->approval( $query['state'] ) )
		);
		$this->assertSame( ConnectionStore::NONE, $kit->store->status() );
	}

	/**
	 * A consent the store cannot use is revoked, and nothing is stored.
	 *
	 * @dataProvider unusable_consents
	 *
	 * @param array<string, mixed> $companies Answer of GET /me/companies.
	 * @param string               $reason    Expected reason.
	 */
	public function test_revokes_an_unusable_consent( array $companies, string $reason ): void {
		$kit   = new ConnectionKit();
		$query = $this->begin( $kit );
		$kit->stackin->will_answer( 200, $companies );

		$this->assert_fails( $reason, fn () => $kit->authorization->complete( self::USER, $this->approval( $query['state'] ) ) );
		$this->assertSame( array( array( 'token' => 'refresh-1' ) ), $kit->oauth->sent( '/oauth/revoke' ) );
		$this->assertSame( ConnectionStore::NONE, $kit->store->status() );
	}

	/**
	 * Consents that do not fit one store.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: string}>
	 */
	public static function unusable_consents(): array {
		return array(
			'no company'         => array( ConnectionKit::companies( 0 ), ConnectionError::NO_COMPANY ),
			'two companies'      => array( ConnectionKit::companies( 2 ), ConnectionError::MANY_COMPANIES ),
			'missing permission' => array( ConnectionKit::companies( 1, array( 'invoice:read' ) ), ConnectionError::PERMISSIONS ),
		);
	}

	/**
	 * A refusal of the OAuth server is told apart from too many requests.
	 */
	public function test_names_the_refusal_of_the_server(): void {
		$kit = new ConnectionKit();
		$kit->oauth->will_answer( '/oauth/register', 429, array( 'detail' => array( 'error' => 'slow_down' ) ) );
		$this->assert_fails( ConnectionError::RATE_LIMITED, fn () => $kit->authorization->begin( self::USER ) );

		$kit->oauth->will_answer( '/oauth/register', 502, array() );
		$this->assert_fails( ConnectionError::UNREACHABLE, fn () => $kit->authorization->begin( self::USER ) );
		$this->assertFalse( get_option( Authorization::CLIENT_OPTION ) );
	}

	/**
	 * The key of wp-config.php connects without OAuth and is not stored.
	 */
	public function test_connects_with_the_key(): void {
		$kit = new ConnectionKit( 'key-secret' );
		$kit->stackin->will_answer( 200, ConnectionKit::companies() )->will_answer( 200, ConnectionKit::companies() );

		$kit->authorization->connect_with_key();
		$kit->api->call( \Stackin\WooCommerce\Vendor\Stackin\Invoice::class, static fn ( $client ): array => $client->companies() );

		$this->assertTrue( $kit->store->get()?->uses_key() );
		$this->assertStringNotContainsString( 'key-secret', (string) wp_json_encode( $kit->store->get()->to_array() ) );
		$this->assertSame( 'Bearer key-secret', $kit->stackin->requests()[1]->getHeaderLine( 'Authorization' ) );
		$this->assertSame( array(), $kit->oauth->requests );
	}

	/**
	 * A refused key keeps the message of the API and stores nothing.
	 */
	public function test_refuses_an_invalid_key(): void {
		$kit = new ConnectionKit( 'key-secret' );
		$kit->stackin->will_answer( 401, array( 'detail' => 'Invalid API key' ) );

		try {
			$kit->authorization->connect_with_key();
			$this->fail( 'The key was accepted.' );
		} catch ( ConnectionError $error ) {
			$this->assertSame( ConnectionError::REFUSED, $error->reason );
			$this->assertSame( 'Invalid API key', $error->detail );
		}

		$this->assertSame( ConnectionStore::NONE, $kit->store->status() );
	}

	/**
	 * Disconnecting removes the tokens and revokes the grant.
	 */
	public function test_disconnects(): void {
		$kit = new ConnectionKit();
		$kit->connect();

		$this->assertTrue( $kit->authorization->disconnect() );
		$this->assertSame( ConnectionStore::NONE, $kit->store->status() );
		$this->assertSame( array( array( 'token' => 'refresh-1' ) ), $kit->oauth->sent( '/oauth/revoke' ) );
	}

	/**
	 * A revocation Stackin did not confirm is told apart.
	 */
	public function test_reports_a_revocation_that_failed(): void {
		$kit = new ConnectionKit();
		$kit->connect();
		$kit->oauth->will_answer( '/oauth/revoke', 503, array() );

		$this->assertFalse( $kit->authorization->disconnect() );
		$this->assertSame( ConnectionStore::NONE, $kit->store->status() );
	}

	/**
	 * Disconnecting a copy leaves the original store connected.
	 */
	public function test_does_not_revoke_the_connection_of_the_original_store(): void {
		$kit = new ConnectionKit();
		$kit->connect();
		ConnectionKit::move_site( 'https://staging.example' );

		$kit->authorization->disconnect();

		$this->assertSame( array(), $kit->oauth->requests );
		$this->assertSame( ConnectionStore::NONE, $kit->store->status() );
	}

	/**
	 * A store that only moved keeps its connection.
	 */
	public function test_keeps_the_connection_of_a_store_that_moved(): void {
		$kit = new ConnectionKit();
		$kit->connect();
		ConnectionKit::move_site( 'https://nova.example' );

		$kit->authorization->confirm_site();

		$this->assertSame( 'refresh-1', $kit->store->get()?->refresh_token );
		$this->assertSame( array(), $kit->oauth->requests );
	}

	/**
	 * A grant the store could not save is revoked.
	 */
	public function test_revokes_a_grant_that_was_not_saved(): void {
		$kit   = new ConnectionKit();
		$query = $this->begin( $kit );
		$kit->stackin->will_answer( 200, ConnectionKit::companies() );
		add_filter( 'pre_update_option_' . ConnectionStore::OPTION, static fn ( $value, $old ) => $old, 10, 2 );

		$this->assert_fails( ConnectionError::NOT_SAVED, fn () => $kit->authorization->complete( self::USER, $this->approval( $query['state'] ) ) );
		$this->assertSame( array( array( 'token' => 'refresh-1' ) ), $kit->oauth->sent( '/oauth/revoke' ) );
	}

	/**
	 * Starts the flow and returns the query of the consent page.
	 *
	 * @param ConnectionKit $kit Connection classes.
	 * @return array<array-key, string>
	 */
	private function begin( ConnectionKit $kit ): array {
		$url = $kit->authorization->begin( self::USER );
		$this->assertStringStartsWith( 'https://api.stackin.io/oauth/authorize?', $url );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

		return array_filter( $query, 'is_string' );
	}

	/**
	 * Fields of an approved callback.
	 *
	 * @param string $state State of the request.
	 * @return array<string, string>
	 */
	private function approval( string $state ): array {
		return array(
			'state' => $state,
			'iss'   => 'https://api.stackin.io',
			'code'  => 'the-code',
		);
	}

	/**
	 * Checks the reason of a failure.
	 *
	 * @param string   $reason Expected reason.
	 * @param callable $work   Function that fails.
	 */
	private function assert_fails( string $reason, callable $work ): void {
		try {
			$work();
		} catch ( ConnectionError $error ) {
			$this->assertSame( $reason, $error->reason );

			return;
		}

		$this->fail( "Expected {$reason}." );
	}
}
