<?php
/**
 * Plugin bootstrap.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce;

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use Stackin\WooCommerce\Admin\SettingsTab;
use Stackin\WooCommerce\Connection\Api;
use Stackin\WooCommerce\Connection\Authorization;
use Stackin\WooCommerce\Connection\Cipher;
use Stackin\WooCommerce\Connection\ConnectionStore;
use Stackin\WooCommerce\Connection\DatabaseLock;
use Stackin\WooCommerce\Connection\KeepAlive;
use Stackin\WooCommerce\Connection\OAuthServer;

defined( 'ABSPATH' ) || exit;

/**
 * Hooks the plugin into WordPress.
 */
final class Plugin {

	/**
	 * Keeps the main file, which WooCommerce uses to identify the plugin.
	 *
	 * @param string $file Path of the plugin's main file.
	 */
	public function __construct( private readonly string $file ) {}

	/**
	 * Adds the hooks that run on every site, whatever its requirements.
	 */
	public function register(): void {
		add_action( 'before_woocommerce_init', array( $this, 'declare_compatibility' ) );
		add_action( 'plugins_loaded', array( $this, 'boot' ) );
		register_deactivation_hook( $this->file, array( KeepAlive::class, 'unschedule' ) );
	}

	/**
	 * Declares support for order storage in custom tables and for the block checkout.
	 */
	public function declare_compatibility(): void {
		if ( ! class_exists( FeaturesUtil::class ) ) {
			return;
		}

		FeaturesUtil::declare_compatibility( 'custom_order_tables', $this->file, true );
		FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', $this->file, true );
	}

	/**
	 * Starts the plugin, or only a notice when a requirement is unmet.
	 */
	public function boot(): void {
		if ( array() !== $this->requirements()->unmet() ) {
			add_action( 'admin_notices', array( $this, 'render_requirements_notice' ) );

			return;
		}

		require_once $this->libraries();

		$this->start();
	}

	/**
	 * Tells the administrator which requirements are unmet.
	 */
	public function render_requirements_notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		foreach ( $this->requirements()->messages() as $message ) {
			printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $message ) );
		}
	}

	/**
	 * Builds the parts of the plugin and adds their hooks.
	 */
	private function start(): void {
		$key   = defined( 'STACKIN_API_KEY' ) ? constant( 'STACKIN_API_KEY' ) : '';
		$store = new ConnectionStore( new Cipher(), is_string( $key ) ? trim( $key ) : '' );
		$lock  = new DatabaseLock();
		$api   = new Api( $store, $lock );

		( new SettingsTab( $store, new Authorization( $store, $lock, new OAuthServer(), $api ), $api ) )->register();
		( new KeepAlive( $store, $api ) )->register();
	}

	/**
	 * Requirements measured against the running site.
	 */
	private function requirements(): Requirements {
		$version = defined( 'WC_VERSION' ) ? (string) constant( 'WC_VERSION' ) : null;

		return new Requirements( $version, $this->libraries() );
	}

	/**
	 * Path of the autoloader of the prefixed libraries.
	 */
	private function libraries(): string {
		return dirname( $this->file ) . '/vendor-prefixed/autoload.php';
	}
}
