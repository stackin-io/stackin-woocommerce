<?php
/**
 * OAuth server of Stackin.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Connection;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The calls of the authorization flow that the SDK does not make.
 */
final class OAuthServer {

	public const URL = 'https://api.stackin.io';

	/**
	 * Registers this store as a public client and returns its id.
	 *
	 * @param string $name         Name the consent page shows.
	 * @param string $redirect_uri Address of the callback.
	 * @param string $scope        Permissions, separated by spaces.
	 * @throws ConnectionError When Stackin refuses or does not answer.
	 */
	public function register( string $name, string $redirect_uri, string $scope ): string {
		$answer = $this->post(
			'/oauth/register',
			(string) wp_json_encode(
				array(
					'client_name'   => $name,
					'redirect_uris' => array( $redirect_uri ),
					'scope'         => $scope,
				)
			),
			'application/json'
		);

		$client_id = $answer['client_id'] ?? null;

		if ( ! is_string( $client_id ) || '' === $client_id ) {
			throw new ConnectionError( 'refused' );
		}

		return $client_id;
	}

	/**
	 * Address of the consent page.
	 *
	 * @param string $client_id    Client of this store.
	 * @param string $redirect_uri Address of the callback.
	 * @param string $scope        Permissions, separated by spaces.
	 * @param string $state        Value the callback brings back.
	 * @param string $verifier     PKCE verifier, sent only as its S256 challenge.
	 */
	public function authorize_url( string $client_id, string $redirect_uri, string $scope, string $state, #[\SensitiveParameter] string $verifier ): string {
		$query = array(
			'response_type'         => 'code',
			'client_id'             => $client_id,
			'redirect_uri'          => $redirect_uri,
			'code_challenge'        => self::encode( hash( 'sha256', $verifier, true ) ),
			'code_challenge_method' => 'S256',
			'scope'                 => $scope,
			'state'                 => $state,
		);

		return self::URL . '/oauth/authorize?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Trades the authorization code for the first pair of tokens.
	 *
	 * @param string $client_id    Client of this store.
	 * @param string $redirect_uri Address of the callback.
	 * @param string $code         Authorization code.
	 * @param string $verifier     PKCE verifier.
	 * @return array{access_token: string, refresh_token: string, expires_at: int}
	 * @throws ConnectionError When Stackin refuses or does not answer.
	 */
	public function exchange( string $client_id, string $redirect_uri, #[\SensitiveParameter] string $code, #[\SensitiveParameter] string $verifier ): array {
		$answer = $this->post(
			'/oauth/token',
			array(
				'grant_type'    => 'authorization_code',
				'client_id'     => $client_id,
				'redirect_uri'  => $redirect_uri,
				'code'          => $code,
				'code_verifier' => $verifier,
			)
		);

		$access  = $answer['access_token'] ?? null;
		$refresh = $answer['refresh_token'] ?? null;

		if ( ! is_string( $access ) || ! is_string( $refresh ) || '' === $access || '' === $refresh ) {
			throw new ConnectionError( 'refused' );
		}

		return array(
			'access_token'  => $access,
			'refresh_token' => $refresh,
			'expires_at'    => time() + (int) ( $answer['expires_in'] ?? 3600 ),
		);
	}

	/**
	 * Revokes the grant of a refresh token. A failure is not reported: the merchant can revoke it at Stackin.
	 *
	 * @param string $refresh_token Refresh token.
	 */
	public function revoke( #[\SensitiveParameter] string $refresh_token ): bool {
		try {
			$this->post( '/oauth/revoke', array( 'token' => $refresh_token ) );
		} catch ( ConnectionError ) {
			return false;
		}

		return true;
	}

	/**
	 * Random value for the state and the PKCE verifier.
	 */
	public static function random(): string {
		return self::encode( random_bytes( 48 ) );
	}

	/**
	 * Base64 for addresses, without padding.
	 *
	 * @param string $bytes Bytes to encode.
	 */
	private static function encode( string $bytes ): string {
		return sodium_bin2base64( $bytes, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING );
	}

	/**
	 * Sends one request and returns its JSON.
	 *
	 * @param string                       $path Path under the server.
	 * @param array<string, string>|string $body Form fields or a JSON text.
	 * @param string                       $type Content type.
	 * @return array<array-key, mixed>
	 * @throws ConnectionError When Stackin refuses or does not answer.
	 */
	private function post( string $path, #[\SensitiveParameter] array|string $body, string $type = 'application/x-www-form-urlencoded' ): array {
		$response = wp_remote_post(
			self::URL . $path,
			array(
				'timeout'     => 15,
				'redirection' => 0,
				'headers'     => array(
					'Accept'       => 'application/json',
					'Content-Type' => $type,
				),
				'body'        => $body,
			)
		);

		if ( $response instanceof WP_Error ) {
			throw new ConnectionError( 'unreachable' );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$answer = json_decode( wp_remote_retrieve_body( $response ), true );
		$answer = is_array( $answer ) ? $answer : array();

		if ( $status >= 200 && $status < 300 ) {
			return $answer;
		}

		if ( $status >= 500 ) {
			throw new ConnectionError( 'unreachable' );
		}

		$detail  = $answer['detail']['error_description'] ?? '';
		$refusal = new ConnectionError(
			429 === $status ? ConnectionError::RATE_LIMITED : ConnectionError::REFUSED,
			is_string( $detail ) ? $detail : ''
		);

		throw $refusal;
	}
}
