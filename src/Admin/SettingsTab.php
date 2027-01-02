<?php
/**
 * Settings tab of the plugin.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Admin;

use Exception;
use Stackin\WooCommerce\Buyer\BrazilianMarket;
use Stackin\WooCommerce\Checkout\FieldRules;
use Stackin\WooCommerce\Connection\Api;
use Stackin\WooCommerce\Connection\Authorization;
use Stackin\WooCommerce\Connection\Connection;
use Stackin\WooCommerce\Connection\ConnectionError;
use Stackin\WooCommerce\Connection\ConnectionStore;
use Stackin\WooCommerce\Connection\OAuthServer;
use Stackin\WooCommerce\Images\ImageError;
use Stackin\WooCommerce\Images\ImageJob;
use Stackin\WooCommerce\Images\ImageState;
use Stackin\WooCommerce\Invoice\Catalog;
use Stackin\WooCommerce\Invoice\IssueSettings;
use Stackin\WooCommerce\Invoice\RecipientAddress;
use Stackin\WooCommerce\Panel\AccountStore;
use Stackin\WooCommerce\Panel\Panel;
use Stackin\WooCommerce\Products\NewProductJob;
use Stackin\WooCommerce\Products\Options;
use Stackin\WooCommerce\Products\StatusJob;
use Stackin\WooCommerce\Vendor\Stackin\Invoice;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce > Settings > Stackin: connects the store and shows its company.
 */
final class SettingsTab {

	public const TAB        = 'stackin';
	public const CAPABILITY = 'manage_woocommerce';

	public const CONNECT     = 'stackin_connect';
	public const CONNECT_KEY = 'stackin_connect_key';
	public const DISCONNECT  = 'stackin_disconnect';
	public const SAME_STORE  = 'stackin_same_store';
	public const SYNC        = 'stackin_sync';
	public const OPEN_PANEL  = 'stackin_open_panel';
	public const SYNC_IMAGES = 'stackin_sync_images';
	public const SEND_NEW    = 'stackin_send_new_products_now';
	public const APPLY_STATE = 'stackin_apply_item_state_now';

	private const NONCE         = 'stackin_nonce';
	private const CONNECTED     = 'connected';
	private const DISCONNECTED  = 'disconnected';
	private const SYNCED        = 'synced';
	private const NOT_SYNCED    = 'not_synced';
	private const SYNC_BUSY     = 'sync_busy';
	private const NOT_REVOKED   = 'not_revoked';
	private const NOT_REMOVED   = 'not_removed';
	private const IMAGES_QUEUED = 'images_queued';
	private const IMAGES_BUSY   = 'images_busy';
	private const NEW_QUEUED    = 'new_queued';
	private const NEW_BUSY      = 'new_busy';
	private const STATE_QUEUED  = 'state_queued';
	private const STATE_BUSY    = 'state_busy';
	private const STATE_OFF     = 'state_off';
	private const NO_ITEMS      = 'no_items';
	private const IMAGE_ROWS    = 20;
	private const SIMPLES       = array( '1', '2', '4' );
	private const NOTICE_PREFIX = 'stackin_notice_';

	/**
	 * Takes its collaborators.
	 *
	 * @param ConnectionStore $store         Storage of the connection.
	 * @param Authorization   $authorization Connects and disconnects the store.
	 * @param Api             $api           Calls to the API.
	 * @param Panel           $panel         Presence of the store in the panel.
	 * @param AccountStore    $accounts      Identity of the store in the panel.
	 */
	public function __construct(
		private readonly ConnectionStore $store,
		private readonly Authorization $authorization,
		private readonly Api $api,
		private readonly Panel $panel,
		private readonly AccountStore $accounts
	) {}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_filter( 'woocommerce_settings_tabs_array', array( $this, 'add_tab' ), 60 );
		add_action( 'woocommerce_settings_' . self::TAB, array( $this, 'render' ) );
		add_action( 'woocommerce_update_options_' . self::TAB, array( $this, 'save' ) );
		add_filter( 'woocommerce_admin_settings_sanitize_option_' . IssueSettings::SERIES_OPTION, array( IssueSettings::class, 'clean_series' ) );
		add_action( 'admin_notices', array( $this, 'render_lost_notice' ) );
		add_action( 'admin_post_' . self::CONNECT, array( $this, 'handle_connect' ) );
		add_action( 'admin_post_' . self::CONNECT_KEY, array( $this, 'handle_connect_key' ) );
		add_action( 'admin_post_' . self::DISCONNECT, array( $this, 'handle_disconnect' ) );
		add_action( 'admin_post_' . self::SAME_STORE, array( $this, 'handle_same_store' ) );
		add_action( 'admin_post_' . self::SYNC, array( $this, 'handle_sync' ) );
		add_action( 'admin_post_' . self::OPEN_PANEL, array( $this, 'handle_open_panel' ) );
		add_action( 'admin_post_' . self::SYNC_IMAGES, array( $this, 'handle_sync_images' ) );
		add_action( 'admin_post_' . self::SEND_NEW, array( $this, 'handle_send_new' ) );
		add_action( 'admin_post_' . self::APPLY_STATE, array( $this, 'handle_apply_state' ) );
		add_action( 'admin_post_' . Authorization::CALLBACK_ACTION, array( $this, 'handle_callback' ) );
	}

	/**
	 * Adds the tab to the WooCommerce settings.
	 *
	 * @param array<string, string> $tabs Tab labels by id.
	 * @return array<string, string>
	 */
	public function add_tab( array $tabs ): array {
		$tabs[ self::TAB ] = __( 'Stackin', 'stackin-nfe-for-woocommerce' );

		return $tabs;
	}

	/**
	 * Address of the tab.
	 */
	public static function url(): string {
		return admin_url( 'admin.php?page=wc-settings&tab=' . self::TAB );
	}

	/**
	 * Sends the merchant to the consent page.
	 */
	public function handle_connect(): void {
		$this->authorize( self::CONNECT );

		try {
			$url = $this->authorization->begin( get_current_user_id() );
		} catch ( ConnectionError $error ) {
			$this->leave( $error->reason, $error->detail );
		}

		$this->go_to( $url );
	}

	/**
	 * Receives the merchant back. The state replaces the nonce: only this user's own request has it.
	 */
	public function handle_callback(): void {
		$this->require_capability();

		$query = array();

		foreach ( array( 'state', 'iss', 'code', 'error' ) as $field ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$query[ $field ] = isset( $_GET[ $field ] ) ? sanitize_text_field( wp_unslash( $_GET[ $field ] ) ) : '';
		}

		$this->finish( fn (): Connection => $this->authorization->complete( get_current_user_id(), $query ) );
	}

	/**
	 * Connects with the API key of wp-config.php.
	 */
	public function handle_connect_key(): void {
		$this->authorize( self::CONNECT_KEY );
		$this->finish( fn (): Connection => $this->authorization->connect_with_key() );
	}

	/**
	 * Disconnects the store.
	 */
	public function handle_disconnect(): void {
		$this->authorize( self::DISCONNECT );

		$failures = $this->panel->leave();

		try {
			$is_revoked = $this->authorization->disconnect();
		} catch ( ConnectionError $error ) {
			$this->leave( $error->reason );
		}

		$this->leave(
			match ( true ) {
				! $is_revoked          => self::NOT_REVOKED,
				array() !== $failures  => self::NOT_REMOVED,
				default                => self::DISCONNECTED,
			}
		);
	}

	/**
	 * Keeps the connection after the merchant says that only the address of the store changed.
	 */
	public function handle_same_store(): void {
		$this->authorize( self::SAME_STORE );
		$this->finish(
			function (): Connection {
				$connection = $this->authorization->confirm_site();
				$this->accounts->adopt_site();

				return $connection;
			}
		);
	}

	/**
	 * Repeats the registration in the panel.
	 */
	public function handle_sync(): void {
		$this->authorize( self::SYNC );

		$failures = $this->panel->sync();

		$this->leave(
			match ( $failures ) {
				array()              => self::SYNCED,
				array( Panel::BUSY ) => self::SYNC_BUSY,
				default              => self::NOT_SYNCED,
			}
		);
	}

	/**
	 * Opens the store in the Stackin panel.
	 */
	public function handle_open_panel(): void {
		$this->authorize( self::OPEN_PANEL );

		try {
			$url = $this->panel->handoff_url();
		} catch ( ConnectionError $error ) {
			$this->leave( $error->reason );
		}

		$this->go_to( $url );
	}

	/**
	 * Queues the images of every product that is in the catalog.
	 */
	public function handle_sync_images(): void {
		$this->authorize( self::SYNC_IMAGES );

		$connection = $this->store->get();

		if ( null === $connection ) {
			$this->leave( ConnectionError::NOT_CONNECTED );
		}

		if ( array() === ImageJob::products( Catalog::META, Catalog::scope( $connection ), 1 ) ) {
			$this->leave( self::NO_ITEMS );
		}

		$this->leave( ImageJob::enqueue_all() ? self::IMAGES_QUEUED : self::IMAGES_BUSY );
	}

	/**
	 * Queues the products of the store that have no item yet.
	 */
	public function handle_send_new(): void {
		$this->authorize( self::SEND_NEW );

		if ( null === $this->store->get() ) {
			$this->leave( ConnectionError::NOT_CONNECTED );
		}

		$this->leave( NewProductJob::enqueue_all() ? self::NEW_QUEUED : self::NEW_BUSY );
	}

	/**
	 * Queues the products of the catalog, to take to draft the ones whose item is inactive.
	 */
	public function handle_apply_state(): void {
		$this->authorize( self::APPLY_STATE );

		$connection = $this->store->get();

		if ( null === $connection ) {
			$this->leave( ConnectionError::NOT_CONNECTED );
		}

		if ( ! Options::drafts_inactive() ) {
			$this->leave( self::STATE_OFF );
		}

		if ( array() === ImageJob::products( Catalog::META, Catalog::scope( $connection ), 1 ) ) {
			$this->leave( self::NO_ITEMS );
		}

		$this->leave( StatusJob::enqueue_all() ? self::STATE_QUEUED : self::STATE_BUSY );
	}

	/**
	 * Shows the tab.
	 */
	public function render(): void {
		$this->render_notice();

		echo '<h2>' . esc_html__( 'Connection to Stackin', 'stackin-nfe-for-woocommerce' ) . '</h2>';

		$connection = $this->store->get();

		if ( null === $connection ) {
			$this->render_disconnected();

			return;
		}

		$readiness = null;
		$failure   = '';

		try {
			$readiness = $this->api->call( Invoice::class, static fn ( Invoice $client ): array => $client->readiness() );
		} catch ( ConnectionError ) {
			$this->render_disconnected();

			return;
		} catch ( Exception $error ) {
			$failure = $error->getMessage();
		}

		echo '<button type="submit" name="save" value="1" class="screen-reader-text" tabindex="-1" aria-hidden="true"></button>';
		$this->render_connection( $connection, $readiness, $failure );
		woocommerce_admin_fields( self::issue_settings() );
		woocommerce_admin_fields( self::image_settings() );
		$this->render_images( $connection );
		woocommerce_admin_fields( self::product_settings() );
		$this->render_products();

		if ( FieldRules::has_a_checkout() ) {
			woocommerce_admin_fields( self::checkout_settings() );
		}
	}

	/**
	 * Saves the settings. WooCommerce has checked the nonce of its form.
	 */
	public function save(): void {
		$this->require_capability();

		if ( null === $this->store->get() ) {
			return;
		}

		woocommerce_update_options( self::issue_settings() );
		woocommerce_update_options( self::image_settings() );
		woocommerce_update_options( self::product_settings() );

		if ( FieldRules::has_a_checkout() ) {
			woocommerce_update_options( self::checkout_settings() );
		}
	}

	/**
	 * Warns on every admin screen that the store has to connect again.
	 */
	public function render_lost_notice(): void {
		if ( ! current_user_can( self::CAPABILITY ) || ! in_array( $this->store->status(), array( ConnectionStore::REVOKED, ConnectionStore::UNREADABLE, ConnectionStore::OTHER_SITE ), true ) ) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p>%s <a href="%s">%s</a></p></div>',
			esc_html__( 'This store is not connected to Stackin any more.', 'stackin-nfe-for-woocommerce' ),
			esc_url( self::url() ),
			esc_html__( 'Connect again', 'stackin-nfe-for-woocommerce' )
		);
	}

	/**
	 * Hides the save button of WooCommerce where there is nothing to save.
	 */
	private static function hide_save_button(): void {
		$GLOBALS['hide_save_button'] = true; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
	}

	/**
	 * Settings of the issuing, as WooCommerce takes them.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function issue_settings(): array {
		return array(
			array(
				'type'  => 'title',
				'id'    => 'stackin_issue',
				'title' => __( 'NF-e of the orders', 'stackin-nfe-for-woocommerce' ),
				'desc'  => __( 'WordPress works in the background only when someone visits the site. If the store has few visits, set DISABLE_WP_CRON to true in wp-config.php and have the server call wp-cron.php every minute, so that the NF-e does not wait.', 'stackin-nfe-for-woocommerce' ),
			),
			array(
				'type'    => 'select',
				'id'      => IssueSettings::TRIGGER_OPTION,
				'title'   => __( 'Issue the NF-e', 'stackin-nfe-for-woocommerce' ),
				'default' => IssueSettings::ON_PAYMENT,
				'options' => array(
					IssueSettings::ON_PAYMENT => __( 'When the order is paid', 'stackin-nfe-for-woocommerce' ),
					IssueSettings::MANUAL     => __( 'Only when I choose Issue NF-e now in the order', 'stackin-nfe-for-woocommerce' ),
				),
			),
			array(
				'type'     => 'select',
				'id'       => IssueSettings::ADDRESS_OPTION,
				'title'    => __( 'Address of the buyer in the NF-e', 'stackin-nfe-for-woocommerce' ),
				'desc_tip' => __( 'An order with a single address uses that one.', 'stackin-nfe-for-woocommerce' ),
				'default'  => RecipientAddress::BILLING,
				'options'  => array(
					RecipientAddress::BILLING  => __( 'Billing address', 'stackin-nfe-for-woocommerce' ),
					RecipientAddress::SHIPPING => __( 'Shipping address', 'stackin-nfe-for-woocommerce' ),
				),
			),
			array(
				'type'              => 'text',
				'id'                => IssueSettings::SERIES_OPTION,
				'title'             => __( 'Series', 'stackin-nfe-for-woocommerce' ),
				'desc'              => __( 'Up to three digits. Leave it empty for the series set at Stackin.', 'stackin-nfe-for-woocommerce' ),
				'default'           => '',
				'css'               => 'width: 5em;',
				'custom_attributes' => array(
					'maxlength' => '3',
					'pattern'   => '[0-9]*',
				),
			),
			array(
				'type' => 'sectionend',
				'id'   => 'stackin_issue',
			),
		);
	}

	/**
	 * Settings of the images, as WooCommerce takes them.
	 *
	 * @return list<array<string, string>>
	 */
	private static function image_settings(): array {
		return array(
			array(
				'type'  => 'title',
				'id'    => 'stackin_images',
				'title' => __( 'Images of the products', 'stackin-nfe-for-woocommerce' ),
				'desc'  => __( 'A sync takes the main image and the gallery of each product to its item in the catalog of Stackin, and brings the images added at Stackin to the store. It covers the products that are already in the catalog: a product enters it when it is first sold. An image you remove where it was added leaves the other side too, and the plugin never deletes a file of your media library.', 'stackin-nfe-for-woocommerce' ),
			),
			array(
				'type'    => 'checkbox',
				'id'      => ImageJob::AUTOMATIC_OPTION,
				'title'   => __( 'Sync automatically', 'stackin-nfe-for-woocommerce' ),
				'desc'    => __( 'Sync a product when it is saved with other images or another main image, and when it enters the catalog', 'stackin-nfe-for-woocommerce' ),
				'default' => 'no',
			),
			array(
				'type' => 'sectionend',
				'id'   => 'stackin_images',
			),
		);
	}

	/**
	 * Settings of the products, as WooCommerce takes them.
	 *
	 * @return list<array<string, string>>
	 */
	private static function product_settings(): array {
		return array(
			array(
				'type'  => 'title',
				'id'    => 'stackin_products',
				'title' => __( 'Products', 'stackin-nfe-for-woocommerce' ),
				'desc'  => __( 'A product in the catalog of Stackin keeps its name, SKU and price in sync with its item. When both sides changed the same field, the store wins.', 'stackin-nfe-for-woocommerce' ),
			),
			array(
				'type'    => 'checkbox',
				'id'      => Options::SEND_EDITS,
				'title'   => __( 'Changes in the store', 'stackin-nfe-for-woocommerce' ),
				'desc'    => __( 'Send the name, SKU or price of a product to its item when it changes in the store. Only the field that changed is sent. Turning this on sends nothing by itself.', 'stackin-nfe-for-woocommerce' ),
				'default' => 'no',
			),
			array(
				'type'    => 'checkbox',
				'id'      => Options::SEND_NEW,
				'title'   => __( 'New products', 'stackin-nfe-for-woocommerce' ),
				'desc'    => __( 'Give an item in the catalog to a product as soon as it is published in the store, instead of when it is first sold. The item has no fiscal codes: you classify it at Stackin.', 'stackin-nfe-for-woocommerce' ),
				'default' => 'no',
			),
			array(
				'type'    => 'checkbox',
				'id'      => Options::DRAFT_INACTIVE,
				'title'   => __( 'Inactive items', 'stackin-nfe-for-woocommerce' ),
				'desc'    => __( 'Take a product to draft when its item is inactive at Stackin, and publish it again when the item is active, if this plugin took it to draft. It happens when you click Update the products from Stackin. Stackin does not tell the store when an item changes.', 'stackin-nfe-for-woocommerce' ),
				'default' => 'no',
			),
			array(
				'type' => 'sectionend',
				'id'   => 'stackin_products',
			),
		);
	}

	/**
	 * Settings of the checkout, as WooCommerce takes them.
	 *
	 * @return list<array<string, string>>
	 */
	private static function checkout_settings(): array {
		$description = BrazilianMarket::is_active()
			? __( 'Brazilian Market on WooCommerce is active. It keeps its own fields in the classic checkout, and this plugin adds its fields only to the block checkout.', 'stackin-nfe-for-woocommerce' )
			: __( 'The checkout asks the buyer for the CPF or CNPJ, the state registration, and the number and the neighborhood of the address.', 'stackin-nfe-for-woocommerce' );

		return array(
			array(
				'type'  => 'title',
				'id'    => 'stackin_checkout',
				'title' => __( 'Checkout', 'stackin-nfe-for-woocommerce' ),
				'desc'  => $description,
			),
			array(
				'type'    => 'checkbox',
				'id'      => FieldRules::REQUIRE_OPTION,
				'title'   => __( 'CPF or CNPJ', 'stackin-nfe-for-woocommerce' ),
				'desc'    => __( 'Require a CPF or CNPJ from a buyer whose billing address is in Brazil', 'stackin-nfe-for-woocommerce' ),
				'default' => 'yes',
			),
			array(
				'type' => 'sectionend',
				'id'   => 'stackin_checkout',
			),
		);
	}

	/**
	 * Shows how to connect.
	 */
	private function render_disconnected(): void {
		self::hide_save_button();

		$uses_key = '' !== $this->store->api_key();
		$why      = match ( $this->store->status() ) {
			ConnectionStore::REVOKED    => __( 'Stackin refused the saved connection: it was revoked or it expired. Connect again.', 'stackin-nfe-for-woocommerce' ),
			ConnectionStore::UNREADABLE => __( 'The saved connection cannot be read, because the security keys of wp-config.php changed. Connect again.', 'stackin-nfe-for-woocommerce' ),
			ConnectionStore::OTHER_KEY  => __( 'The saved connection does not belong to the STACKIN_API_KEY of wp-config.php. Connect again to use this key.', 'stackin-nfe-for-woocommerce' ),
			ConnectionStore::OTHER_SITE => __( 'The address of this site is not the one that connected to Stackin, so the plugin sends nothing.', 'stackin-nfe-for-woocommerce' ),
			default                     => '',
		};

		if ( '' !== $why ) {
			printf( '<p><strong>%s</strong></p>', esc_html( $why ) );
		}

		if ( ConnectionStore::OTHER_SITE === $this->store->status() ) {
			printf( '<p>%s</p>', esc_html__( 'If this is the same store and only its address changed, keep the connection. If this is a copy, such as a staging site, connect it separately: the original store stays connected.', 'stackin-nfe-for-woocommerce' ) );
			$this->render_button( self::SAME_STORE, __( 'It is the same store', 'stackin-nfe-for-woocommerce' ), 'button-secondary' );
		}

		if ( $uses_key ) {
			printf( '<p>%s</p>', esc_html__( 'wp-config.php defines STACKIN_API_KEY. The store connects to the company and the environment of that key.', 'stackin-nfe-for-woocommerce' ) );
			$this->render_button( self::CONNECT_KEY, __( 'Connect with the API key', 'stackin-nfe-for-woocommerce' ), 'button-primary' );
		} else {
			printf( '<p>%s</p>', esc_html__( 'You approve the connection on a Stackin page, where you choose one company and the environment. The plugin sends nothing to Stackin before you click.', 'stackin-nfe-for-woocommerce' ) );
			$this->render_button( self::CONNECT, __( 'Connect with Stackin', 'stackin-nfe-for-woocommerce' ), 'button-primary' );
		}

		printf(
			'<p class="description"><a href="%s">%s</a> | <a href="%s">%s</a></p>',
			esc_url( 'https://app.stackin.io/terms' ),
			esc_html__( 'Stackin terms of use', 'stackin-nfe-for-woocommerce' ),
			esc_url( 'https://app.stackin.io/privacy' ),
			esc_html__( 'Stackin privacy policy', 'stackin-nfe-for-woocommerce' )
		);
	}

	/**
	 * Shows the company, the environment and what the company still needs.
	 *
	 * @param Connection                   $connection Connection in force.
	 * @param array<array-key, mixed>|null $readiness  Answer of GET /company, null when it failed.
	 * @param string                       $failure    Why it failed.
	 */
	private function render_connection( Connection $connection, ?array $readiness, string $failure ): void {
		$rows = array(
			__( 'Company', 'stackin-nfe-for-woocommerce' ) => $connection->company_name,
			__( 'CNPJ', 'stackin-nfe-for-woocommerce' )    => self::format_cnpj( $connection->tax_id ),
			__( 'Environment', 'stackin-nfe-for-woocommerce' ) => Connection::PRODUCTION === $connection->environment
				? __( 'Production', 'stackin-nfe-for-woocommerce' )
				: __( 'Homologation (tests, no fiscal value)', 'stackin-nfe-for-woocommerce' ),
			__( 'Credential', 'stackin-nfe-for-woocommerce' ) => $connection->uses_key()
				? __( 'STACKIN_API_KEY of wp-config.php', 'stackin-nfe-for-woocommerce' )
				: __( 'Approved on Stackin', 'stackin-nfe-for-woocommerce' ),
		);

		echo '<table class="form-table"><tbody>';

		foreach ( $rows as $label => $value ) {
			printf( '<tr><th scope="row">%s</th><td>%s</td></tr>', esc_html( $label ), esc_html( $value ) );
		}

		printf( '<tr><th scope="row">%s</th><td>', esc_html__( 'NF-e', 'stackin-nfe-for-woocommerce' ) );

		if ( null === $readiness ) {
			printf(
				/* translators: %s: error message. */
				esc_html__( 'Stackin did not say whether the company is ready: %s', 'stackin-nfe-for-woocommerce' ),
				esc_html( $failure )
			);
		} else {
			$this->render_readiness( $readiness );
		}

		printf( '</td></tr><tr><th scope="row">%s</th><td>', esc_html__( 'Stackin panel', 'stackin-nfe-for-woocommerce' ) );
		$this->render_panel();
		echo '</td></tr></tbody></table>';

		$this->render_button( self::DISCONNECT, __( 'Disconnect', 'stackin-nfe-for-woocommerce' ), 'button-secondary' );
	}

	/**
	 * Shows the buttons that bring the products to the catalog and the state of the items to the products.
	 */
	private function render_products(): void {
		printf( '<p>%s</p>', esc_html__( 'A product that is already published enters the catalog with this button, whatever the option above says.', 'stackin-nfe-for-woocommerce' ) );
		$this->render_button( self::SEND_NEW, __( 'Send the products now', 'stackin-nfe-for-woocommerce' ), 'button-secondary' );
		printf( '<p>%s</p>', esc_html__( 'With Inactive items ticked, this button reads the items and takes to draft the products whose item is inactive.', 'stackin-nfe-for-woocommerce' ) );
		$this->render_button( self::APPLY_STATE, __( 'Update the products from Stackin', 'stackin-nfe-for-woocommerce' ), 'button-secondary' );
	}

	/**
	 * Shows the button that syncs the images and the products whose images were not synced.
	 *
	 * @param Connection $connection Connection in force.
	 */
	private function render_images( Connection $connection ): void {
		printf( '<p>%s</p>', esc_html__( 'Stackin does not tell the store when an image changes there. To bring it, use this button.', 'stackin-nfe-for-woocommerce' ) );
		$this->render_button( self::SYNC_IMAGES, __( 'Sync the images now', 'stackin-nfe-for-woocommerce' ), 'button-secondary' );

		$product_ids = ImageJob::products( ImageState::PROBLEMS_META );

		if ( array() !== $product_ids ) {
			$product_ids = array_values( array_intersect( $product_ids, ImageJob::products( Catalog::META, Catalog::scope( $connection ) ) ) );
		}

		if ( array() === $product_ids ) {
			return;
		}

		printf( '<p><strong>%s</strong></p><ul class="ul-disc">', esc_html__( 'Images that were not synced:', 'stackin-nfe-for-woocommerce' ) );

		foreach ( array_slice( $product_ids, 0, self::IMAGE_ROWS ) as $product_id ) {
			$product = wc_get_product( $product_id );

			if ( $product instanceof WC_Product ) {
				printf(
					'<li><a href="%s">%s</a>: %s</li>',
					esc_url( (string) get_edit_post_link( $product_id, 'raw' ) ),
					esc_html( $product->get_name() ),
					esc_html( implode( ' ', array_map( array( ImageError::class, 'describe' ), ImageState::problems( $product ) ) ) )
				);
			}
		}

		echo '</ul>';

		if ( count( $product_ids ) > self::IMAGE_ROWS ) {
			printf( '<p>%s</p>', esc_html__( 'More products have images that were not synced. They appear here as the ones above are solved.', 'stackin-nfe-for-woocommerce' ) );
		}
	}

	/**
	 * Shows whether the store is in the panel and what failed.
	 */
	private function render_panel(): void {
		$account  = $this->accounts->get();
		$failures = array_filter( array( self::describe_panel( $account['panel_error'] ), self::describe_webhook( $account['webhook_error'] ) ) );

		if ( $account['listed'] ) {
			printf( '<p>%s</p>', esc_html__( 'The store is listed in the integrations of the company.', 'stackin-nfe-for-woocommerce' ) );
			$this->render_button( self::OPEN_PANEL, __( 'Open in the Stackin panel', 'stackin-nfe-for-woocommerce' ), 'button-secondary' );
		} elseif ( array() === $failures ) {
			$failures[] = __( 'The store is not in the integrations of the company yet.', 'stackin-nfe-for-woocommerce' );
		}

		foreach ( $failures as $failure ) {
			printf( '<p><strong>%s</strong></p>', esc_html( $failure ) );
		}

		if ( array() !== $failures ) {
			$this->render_button( self::SYNC, __( 'Try again', 'stackin-nfe-for-woocommerce' ), 'button-secondary' );
		}
	}

	/**
	 * Text of a failure to list the store.
	 *
	 * @param string $code One of the constants of Panel, or empty.
	 */
	private static function describe_panel( string $code ): string {
		return match ( $code ) {
			''                     => '',
			Panel::OWNED_ELSEWHERE => __( 'This store is connected to another Stackin company. Connect to that company again, use Disconnect here, and then connect to the new one.', 'stackin-nfe-for-woocommerce' ),
			Panel::ANOTHER_APP     => __( 'This store was listed by another connected app of the company. Disconnect that app at Stackin first.', 'stackin-nfe-for-woocommerce' ),
			Panel::UNREACHABLE     => __( 'Stackin did not answer when the store was being listed.', 'stackin-nfe-for-woocommerce' ),
			default                => __( 'Stackin refused to list the store.', 'stackin-nfe-for-woocommerce' ),
		};
	}

	/**
	 * Text of a failure to register the webhook endpoint.
	 *
	 * @param string $code One of the constants of Panel, or empty.
	 */
	private static function describe_webhook( string $code ): string {
		return match ( $code ) {
			''                 => '',
			Panel::NOT_PUBLIC  => __( 'Stackin cannot send notices to this site: it needs a public address with HTTPS.', 'stackin-nfe-for-woocommerce' ),
			Panel::UNREACHABLE => __( 'Stackin did not answer when the address for its notices was being registered.', 'stackin-nfe-for-woocommerce' ),
			default            => __( 'Stackin refused the address for its notices.', 'stackin-nfe-for-woocommerce' ),
		};
	}

	/**
	 * Shows whether the company can issue an NF-e and what blocks it.
	 *
	 * @param array<array-key, mixed> $readiness Answer of GET /company.
	 */
	private function render_readiness( array $readiness ): void {
		$nfe     = is_array( $readiness['by_document_type']['nfe'] ?? null ) ? $readiness['by_document_type']['nfe'] : array();
		$missing = is_array( $nfe['missing'] ?? null ) ? $nfe['missing'] : array();
		$fix_url = $readiness['fix_url'] ?? null;

		if ( true === ( $nfe['ready'] ?? null ) ) {
			printf( '<p>%s</p>', esc_html__( 'The company is ready to issue NF-e.', 'stackin-nfe-for-woocommerce' ) );
		} else {
			printf( '<p>%s</p><ul class="ul-disc">', esc_html__( 'The company cannot issue NF-e yet. Missing at Stackin:', 'stackin-nfe-for-woocommerce' ) );

			foreach ( $missing as $issue ) {
				printf( '<li>%s</li>', esc_html( self::describe_issue( is_array( $issue ) ? $issue : array() ) ) );
			}

			echo '</ul>';

			if ( is_string( $fix_url ) && '' !== $fix_url ) {
				printf(
					'<p><a href="%s">%s</a></p>',
					esc_url( $fix_url ),
					esc_html__( 'Fix it at Stackin', 'stackin-nfe-for-woocommerce' )
				);
			}
		}

		$expires_at = strtotime( (string) ( $readiness['certificate_expires_at'] ?? '' ) );

		if ( false !== $expires_at ) {
			printf(
				'<p>%s</p>',
				esc_html(
					sprintf(
						/* translators: %s: date. */
						__( 'Certificate valid until %s.', 'stackin-nfe-for-woocommerce' ),
						wp_date( (string) get_option( 'date_format' ), $expires_at )
					)
				)
			);
		}

		$tax_regime = (string) ( $readiness['tax_regime'] ?? '' );

		if ( '' === $tax_regime ) {
			printf( '<p><strong>%s</strong></p>', esc_html__( 'The tax regime of the company is not set at Stackin. This plugin supports only the Simples Nacional and the MEI.', 'stackin-nfe-for-woocommerce' ) );
		} elseif ( ! in_array( $tax_regime, self::SIMPLES, true ) ) {
			printf(
				'<p><strong>%s</strong></p>',
				esc_html__( 'This plugin does not support the tax regime of this company: only the Simples Nacional and the MEI are supported.', 'stackin-nfe-for-woocommerce' )
			);
		}
	}

	/**
	 * Text of one blocker.
	 *
	 * @param array<array-key, mixed> $issue Blocker with its code and fields.
	 */
	private static function describe_issue( array $issue ): string {
		$code   = (string) ( $issue['code'] ?? '' );
		$fields = is_array( $issue['fields'] ?? null ) ? implode( ', ', array_filter( $issue['fields'], 'is_string' ) ) : '';
		$text   = match ( $code ) {
			'certificate'            => __( 'digital certificate', 'stackin-nfe-for-woocommerce' ),
			'certificate_expired'    => __( 'digital certificate: it has expired', 'stackin-nfe-for-woocommerce' ),
			'certificate_unreadable' => __( 'digital certificate: it cannot be read', 'stackin-nfe-for-woocommerce' ),
			'address'                => __( 'company address', 'stackin-nfe-for-woocommerce' ),
			'state_registration'     => __( 'state registration (IE)', 'stackin-nfe-for-woocommerce' ),
			'plan'                   => __( 'a plan that allows production', 'stackin-nfe-for-woocommerce' ),
			default                  => $code,
		};

		return '' === $fields ? $text : "{$text} ({$fields})";
	}

	/**
	 * Shows one button that posts to its own handler from inside the WooCommerce form.
	 *
	 * @param string $action Handler of admin-post.php.
	 * @param string $label  Text of the button.
	 * @param string $style  CSS class of the button.
	 */
	private function render_button( string $action, string $label, string $style ): void {
		printf(
			'<p><button type="submit" class="button %s" formnovalidate formaction="%s">%s</button></p>',
			esc_attr( $style ),
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . $action ), $action, self::NONCE ) ),
			esc_html( $label )
		);
	}

	/**
	 * Shows the result of the last action of this user, once.
	 */
	private function render_notice(): void {
		$notice = get_transient( self::NOTICE_PREFIX . get_current_user_id() );

		if ( ! is_array( $notice ) ) {
			return;
		}

		delete_transient( self::NOTICE_PREFIX . get_current_user_id() );

		$is_success = in_array( $notice['code'], array( self::CONNECTED, self::DISCONNECTED, self::SYNCED, self::IMAGES_QUEUED ), true );
		$text       = self::describe_notice( (string) $notice['code'] );

		if ( '' !== $notice['detail'] ) {
			$text .= ' ' . $notice['detail'];
		}

		printf( '<div class="notice inline notice-%s"><p>%s</p></div>', $is_success ? 'success' : 'error', esc_html( $text ) );
	}

	/**
	 * Text of a result.
	 *
	 * @param string $code Result of the action.
	 */
	private static function describe_notice( string $code ): string {
		return match ( $code ) {
			self::CONNECTED                 => __( 'The store is connected to Stackin.', 'stackin-nfe-for-woocommerce' ),
			self::DISCONNECTED              => __( 'The store is disconnected from Stackin.', 'stackin-nfe-for-woocommerce' ),
			self::SYNCED                    => __( 'The store is registered in the Stackin panel.', 'stackin-nfe-for-woocommerce' ),
			self::NOT_SYNCED                => __( 'The registration in the Stackin panel failed again. The reason is below.', 'stackin-nfe-for-woocommerce' ),
			self::NOT_REVOKED               => __( 'The store is disconnected, but Stackin did not confirm that it ended the access. Remove this store from the connected apps at app.stackin.io.', 'stackin-nfe-for-woocommerce' ),
			self::SYNC_BUSY                 => __( 'The store is already being registered in the Stackin panel. Reload this page in a minute.', 'stackin-nfe-for-woocommerce' ),
			self::NOT_REMOVED               => __( 'The store is disconnected, but Stackin did not confirm that it left the integrations of the company. To remove it, connect to the same company again and then disconnect.', 'stackin-nfe-for-woocommerce' ),
			self::IMAGES_QUEUED             => __( 'The images are being synced in the background. What fails appears below.', 'stackin-nfe-for-woocommerce' ),
			self::IMAGES_BUSY               => __( 'The images are already waiting to be synced.', 'stackin-nfe-for-woocommerce' ),
			self::NEW_QUEUED                => __( 'The products without an item are being sent to the catalog in the background.', 'stackin-nfe-for-woocommerce' ),
			self::NEW_BUSY                  => __( 'The products are already waiting to be sent.', 'stackin-nfe-for-woocommerce' ),
			self::STATE_QUEUED              => __( 'The products are being updated from their items in the background.', 'stackin-nfe-for-woocommerce' ),
			self::STATE_BUSY                => __( 'The products are already waiting to be updated.', 'stackin-nfe-for-woocommerce' ),
			self::STATE_OFF                 => __( 'Tick Inactive items and save before updating the products.', 'stackin-nfe-for-woocommerce' ),
			self::NO_ITEMS                  => __( 'No product is in the catalog of this company and environment yet. A product enters it when it is first sold.', 'stackin-nfe-for-woocommerce' ),
			ConnectionError::NOT_CONNECTED  => __( 'The store is not connected to Stackin.', 'stackin-nfe-for-woocommerce' ),
			ConnectionError::NOT_LISTED     => __( 'The store is not in the integrations of the company any more. List it again below.', 'stackin-nfe-for-woocommerce' ),
			ConnectionError::PANEL_REFUSED  => __( 'Stackin refused to open this store in the panel.', 'stackin-nfe-for-woocommerce' ),
			ConnectionError::NOT_SAVED      => __( 'The database of the store did not save the change. Try again.', 'stackin-nfe-for-woocommerce' ),
			ConnectionError::DENIED         => __( 'The connection was not approved on Stackin.', 'stackin-nfe-for-woocommerce' ),
			ConnectionError::INVALID_STATE  => __( 'The answer does not belong to a connection you started, or it took too long. Connect again.', 'stackin-nfe-for-woocommerce' ),
			ConnectionError::INSECURE_SITE  => __( 'Stackin only connects a store whose admin address uses HTTPS.', 'stackin-nfe-for-woocommerce' ),
			ConnectionError::RATE_LIMITED   => __( 'Stackin received too many connection requests from this server. Try again in one hour.', 'stackin-nfe-for-woocommerce' ),
			ConnectionError::UNREACHABLE    => __( 'Stackin did not answer. Try again.', 'stackin-nfe-for-woocommerce' ),
			ConnectionError::NO_COMPANY     => __( 'No company was approved. Connect again and choose one company.', 'stackin-nfe-for-woocommerce' ),
			ConnectionError::MANY_COMPANIES => __( 'More than one company was approved. Connect again and choose only the company of this store.', 'stackin-nfe-for-woocommerce' ),
			ConnectionError::PERMISSIONS    => __( 'A permission the plugin needs was not approved. Connect again and keep all of them.', 'stackin-nfe-for-woocommerce' ),
			default                         => __( 'Stackin refused the connection.', 'stackin-nfe-for-woocommerce' ),
		};
	}

	/**
	 * Runs a connection and leaves with its result.
	 *
	 * @param callable(): Connection $connect Connects the store.
	 */
	private function finish( callable $connect ): never {
		try {
			$connect();
		} catch ( ConnectionError $error ) {
			$this->leave( $error->reason, $error->detail );
		}

		$this->panel->sync();
		$this->leave( self::CONNECTED );
	}

	/**
	 * Leaves to a page of Stackin.
	 *
	 * @param string $url Address of the page.
	 */
	private function go_to( string $url ): never {
		add_filter(
			'allowed_redirect_hosts',
			static fn ( array $hosts ): array => array_merge( $hosts, array( (string) wp_parse_url( OAuthServer::URL, PHP_URL_HOST ), Panel::HOST ) )
		);
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Goes back to the tab with a result to show.
	 *
	 * @param string $code   Result of the action.
	 * @param string $detail Text of the API.
	 */
	private function leave( string $code, string $detail = '' ): never {
		set_transient(
			self::NOTICE_PREFIX . get_current_user_id(),
			array(
				'code'   => $code,
				'detail' => $detail,
			),
			MINUTE_IN_SECONDS
		);
		wp_safe_redirect( self::url() );
		exit;
	}

	/**
	 * Stops a request without the capability or without the nonce of its button.
	 *
	 * @param string $action Handler of admin-post.php.
	 */
	private function authorize( string $action ): void {
		$this->require_capability();
		check_admin_referer( $action, self::NONCE );
	}

	/**
	 * Stops a user who cannot manage WooCommerce.
	 */
	private function require_capability(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You cannot manage the connection to Stackin.', 'stackin-nfe-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * CNPJ with its usual punctuation.
	 *
	 * @param string $tax_id Fourteen digits or letters.
	 */
	private static function format_cnpj( string $tax_id ): string {
		return (string) preg_replace( '/^(\w{2})(\w{3})(\w{3})(\w{4})(\w{2})$/', '$1.$2.$3/$4-$5', $tax_id );
	}
}
