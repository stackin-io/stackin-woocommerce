<?php
/**
 * Runs when the plugin is deleted: takes the store out of Stackin and deletes the options.
 *
 * @package Stackin\WooCommerce
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( version_compare( PHP_VERSION, '8.1', '>=' ) ) {
	require_once __DIR__ . '/src/autoload.php';

	( new Stackin\WooCommerce\Plugin( __DIR__ . '/stackin-nfe-for-woocommerce.php' ) )->uninstall();
}
