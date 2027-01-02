<?php
/**
 * Plugin bootstrap.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce;

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use Stackin\WooCommerce\Admin\OrderActions;
use Stackin\WooCommerce\Admin\OrderInvoice;
use Stackin\WooCommerce\Admin\SettingsTab;
use Stackin\WooCommerce\Buyer\BrazilianMarket;
use Stackin\WooCommerce\Buyer\OwnFields;
use Stackin\WooCommerce\Checkout\BlockCheckout;
use Stackin\WooCommerce\Checkout\ClassicCheckout;
use Stackin\WooCommerce\Checkout\FieldRules;
use Stackin\WooCommerce\Connection\Api;
use Stackin\WooCommerce\Connection\Authorization;
use Stackin\WooCommerce\Connection\Cipher;
use Stackin\WooCommerce\Connection\ConnectionStore;
use Stackin\WooCommerce\Connection\DatabaseLock;
use Stackin\WooCommerce\Connection\KeepAlive;
use Stackin\WooCommerce\Connection\OAuthServer;
use Stackin\WooCommerce\Images\ImageDownload;
use Stackin\WooCommerce\Images\ImageJob;
use Stackin\WooCommerce\Images\ImageSync;
use Stackin\WooCommerce\Images\Media;
use Stackin\WooCommerce\Invoice\Catalog;
use Stackin\WooCommerce\Invoice\InvoiceJob;
use Stackin\WooCommerce\Invoice\Issuer;
use Stackin\WooCommerce\Invoice\OrderReader;
use Stackin\WooCommerce\Invoice\SecondLook;
use Stackin\WooCommerce\Order\OrderReport;
use Stackin\WooCommerce\Panel\AccountStore;
use Stackin\WooCommerce\Panel\Panel;
use Stackin\WooCommerce\Privacy\PersonalData;
use Stackin\WooCommerce\Products\EditJob;
use Stackin\WooCommerce\Products\NewProductJob;
use Stackin\WooCommerce\Products\StatusJob;
use Stackin\WooCommerce\Webhook\WebhookJob;
use Stackin\WooCommerce\Webhook\WebhookRoute;
use WP_Textdomain_Registry;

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
		add_action( 'init', array( $this, 'load_translations' ), 0 );
		add_action( 'plugins_loaded', array( $this, 'boot' ) );
		register_deactivation_hook( $this->file, array( $this, 'deactivate' ) );
	}

	/**
	 * Tells WordPress where the translations bundled in the plugin are. It loads them when the first text is needed, in the language of the site or, in the admin, of the user.
	 */
	public function load_translations(): void {
		global $wp_textdomain_registry;

		if ( $wp_textdomain_registry instanceof WP_Textdomain_Registry ) {
			$wp_textdomain_registry->set_custom_path( 'stackin-nfe-for-woocommerce', plugin_dir_path( $this->file ) . 'languages' );
		}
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
	 * Takes the store out of the panel when the plugin is deactivated; the connection stays for the next activation.
	 */
	public function deactivate(): void {
		KeepAlive::unschedule();
		WebhookJob::unschedule();
		OrderReport::unschedule();
		InvoiceJob::unschedule();
		SecondLook::unschedule();
		ImageJob::unschedule();
		EditJob::unschedule();
		NewProductJob::unschedule();
		StatusJob::unschedule();

		if ( array() === $this->requirements()->unmet() ) {
			require_once $this->libraries();

			$this->panel( $this->connection_store() )->leave();
		}
	}

	/**
	 * Removes everything when the plugin is deleted. WooCommerce may already be gone.
	 */
	public function uninstall(): void {
		$store = $this->connection_store();
		$panel = null;

		if ( is_readable( $this->libraries() ) ) {
			require_once $this->libraries();

			$panel = $this->panel( $store );
		}

		( new Uninstaller( new OAuthServer(), $store, $panel ) )->run();
	}

	/**
	 * Builds the parts of the plugin and adds their hooks.
	 */
	private function start(): void {
		$store         = $this->connection_store();
		$api           = $this->api( $store );
		$panel         = $this->panel( $store );
		$accounts      = new AccountStore( new Cipher() );
		$authorization = new Authorization( $store, new DatabaseLock(), new OAuthServer(), $api );
		$report        = new OrderReport( $store, $api, $accounts );
		$reader        = new OrderReader( array( new OwnFields(), new BrazilianMarket() ) );
		$catalog       = new Catalog( $api );
		$issuer        = new Issuer( $api, $accounts, new Cipher(), $catalog, $reader );
		$invoices      = new InvoiceJob( $store, $issuer, $report );

		( new PersonalData( $reader ) )->register();
		( new SettingsTab( $store, $authorization, $api, $panel, $accounts ) )->register();
		( new KeepAlive( $store, $panel ) )->register();
		( new WebhookRoute( $store, $accounts, new DatabaseLock( 5, 'webhook' ) ) )->register();
		( new WebhookJob( $store, $authorization, $panel ) )->register();
		$report->register();
		$invoices->register();
		( new SecondLook( $store, $invoices ) )->register();
		( new ImageJob( $store, $accounts, new ImageSync( $api, new Media( new ImageDownload() ) ) ) )->register();
		( new EditJob( $store, $api ) )->register();
		( new NewProductJob( $store, $catalog, $accounts ) )->register();
		( new StatusJob( $store, $api ) )->register();
		( new OrderActions( $invoices ) )->register();
		( new OrderInvoice( $store, $api ) )->register();
		( new BlockCheckout( new FieldRules( $store ) ) )->register();
		( new ClassicCheckout( new FieldRules( $store ) ) )->register();
	}

	/**
	 * Storage of the connection, with the key of wp-config.php.
	 */
	private function connection_store(): ConnectionStore {
		$key = defined( 'STACKIN_API_KEY' ) ? constant( 'STACKIN_API_KEY' ) : '';

		return new ConnectionStore( new Cipher(), is_string( $key ) ? trim( $key ) : '' );
	}

	/**
	 * Calls to the API.
	 *
	 * @param ConnectionStore $store Storage of the connection.
	 */
	private function api( ConnectionStore $store ): Api {
		return new Api( $store, new DatabaseLock() );
	}

	/**
	 * Presence of the store in the panel.
	 *
	 * @param ConnectionStore $store Storage of the connection.
	 */
	private function panel( ConnectionStore $store ): Panel {
		return new Panel( $store, $this->api( $store ), new AccountStore( new Cipher() ), new DatabaseLock( 0, 'panel' ) );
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
