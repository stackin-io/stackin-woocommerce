<?php
/**
 * Loads WordPress, WooCommerce and the plugin for the test suite.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

use Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer;

$stackin_tests_root = getenv( 'WP_TESTS_DIR' ) ? getenv( 'WP_TESTS_DIR' ) : '/wordpress-phpunit';

if ( ! is_file( $stackin_tests_root . '/includes/functions.php' ) ) {
	fwrite( STDERR, "The WordPress test suite is not in {$stackin_tests_root}. Run composer test, or set WP_TESTS_DIR.\n" );
	exit( 1 );
}

require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once $stackin_tests_root . '/includes/functions.php';

$stackin_order_storage = 'legacy' === getenv( 'ORDER_STORAGE' ) ? 'no' : 'yes';

tests_add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', static fn (): string => $stackin_order_storage );
tests_add_filter( 'pre_option_woocommerce_custom_orders_table_data_sync_enabled', static fn (): string => 'no' );

tests_add_filter(
	'pre_http_request',
	static function ( $response, array $arguments, string $url ): WP_Error {
		return new WP_Error( 'network_blocked', "The test suite does not reach the network: {$url}" );
	},
	10,
	3
);

tests_add_filter(
	'muplugins_loaded',
	static function (): void {
		require_once WP_PLUGIN_DIR . '/woocommerce/woocommerce.php';
		require_once dirname( __DIR__ ) . '/stackin-nfe-for-woocommerce.php';
	}
);

tests_add_filter(
	'setup_theme',
	static function (): void {
		wc_get_container()->get( DataSynchronizer::class )->create_database_tables();
		WC_Install::install();
		$GLOBALS['wp_roles'] = null;
		wp_roles();
	}
);

require_once $stackin_tests_root . '/includes/bootstrap.php';
