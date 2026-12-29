<?php
/**
 * Connection of the store to one Stackin company.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Connection;

defined( 'ABSPATH' ) || exit;

/**
 * The company the store issues for and the credential that reaches it.
 */
final class Connection {

	public const HOMOLOGATION = 'homologation';
	public const PRODUCTION   = 'production';

	/**
	 * Id of this approval, which stays when the tokens are renewed and changes when the store connects again.
	 *
	 * @var string
	 */
	public readonly string $id;

	/**
	 * Takes the parts; a connection has either tokens or the fingerprint of the key in wp-config.php.
	 *
	 * @param string      $company_id      Company id at Stackin.
	 * @param string      $company_name    Company name.
	 * @param string      $tax_id          Company CNPJ, digits only.
	 * @param string      $environment     One of the environment constants.
	 * @param string      $client_id       OAuth client that holds the tokens.
	 * @param string      $access_token    Access token.
	 * @param string      $refresh_token   Refresh token.
	 * @param int         $expires_at      Unix time when the access token expires.
	 * @param string      $key_fingerprint Fingerprint of the API key, empty for OAuth.
	 * @param string      $site            Address of the site that connected, as current_site() gives it.
	 * @param string|null $id              Id of the approval, null for a new one.
	 */
	public function __construct(
		public readonly string $company_id,
		public readonly string $company_name,
		public readonly string $tax_id,
		public readonly string $environment,
		public readonly string $client_id = '',
		#[\SensitiveParameter]
		public readonly string $access_token = '',
		#[\SensitiveParameter]
		public readonly string $refresh_token = '',
		public readonly int $expires_at = 0,
		public readonly string $key_fingerprint = '',
		public readonly string $site = '',
		?string $id = null
	) {
		$this->id = $id ?? wp_generate_uuid4();
	}

	/**
	 * The same connection with a renewed pair of tokens.
	 *
	 * @param string $access_token  Access token.
	 * @param string $refresh_token Refresh token.
	 * @param int    $expires_at    Unix time when the access token expires.
	 */
	public function with_tokens( #[\SensitiveParameter] string $access_token, #[\SensitiveParameter] string $refresh_token, int $expires_at ): self {
		return new self(
			$this->company_id,
			$this->company_name,
			$this->tax_id,
			$this->environment,
			$this->client_id,
			$access_token,
			$refresh_token,
			$expires_at,
			$this->key_fingerprint,
			$this->site,
			$this->id
		);
	}

	/**
	 * The same connection for the address the site has now.
	 */
	public function for_current_site(): self {
		return new self(
			$this->company_id,
			$this->company_name,
			$this->tax_id,
			$this->environment,
			$this->client_id,
			$this->access_token,
			$this->refresh_token,
			$this->expires_at,
			$this->key_fingerprint,
			self::current_site(),
			$this->id
		);
	}

	/**
	 * Whether the site that connected is this one, and not the original of a copy.
	 */
	public function belongs_here(): bool {
		return self::current_site() === $this->site;
	}

	/**
	 * Address of this site without the scheme.
	 */
	public static function current_site(): string {
		return untrailingslashit( (string) preg_replace( '#^https?://#i', '', (string) get_option( 'home' ) ) );
	}

	/**
	 * Whether the credential is the API key of wp-config.php.
	 */
	public function uses_key(): bool {
		return '' !== $this->key_fingerprint;
	}

	/**
	 * Rebuilds a connection, or null when a part is missing.
	 *
	 * @param mixed $data Result of to_array().
	 */
	public static function from_array( mixed $data ): ?self {
		if ( ! is_array( $data ) || empty( $data['company_id'] ) ) {
			return null;
		}

		return new self(
			(string) $data['company_id'],
			(string) ( $data['company_name'] ?? '' ),
			(string) ( $data['tax_id'] ?? '' ),
			(string) ( $data['environment'] ?? '' ),
			(string) ( $data['client_id'] ?? '' ),
			(string) ( $data['access_token'] ?? '' ),
			(string) ( $data['refresh_token'] ?? '' ),
			(int) ( $data['expires_at'] ?? 0 ),
			(string) ( $data['key_fingerprint'] ?? '' ),
			(string) ( $data['site'] ?? '' ),
			(string) ( $data['id'] ?? '' )
		);
	}

	/**
	 * Every part, to be encrypted.
	 *
	 * @return array<string, string|int>
	 */
	public function to_array(): array {
		return get_object_vars( $this );
	}

	/**
	 * What a dump shows: never the tokens.
	 *
	 * @return array<string, string>
	 */
	public function __debugInfo(): array {
		return array(
			'company_id'  => $this->company_id,
			'environment' => $this->environment,
		);
	}
}
