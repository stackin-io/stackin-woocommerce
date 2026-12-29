<?php
/**
 * Plugin Name:          Stackin NF-e for WooCommerce
 * Plugin URI:           https://github.com/stackin-io/stackin-woocommerce
 * Description:          Connects WooCommerce to a Stackin company. This version does not issue invoices yet.
 * Version:              0.1.0
 * Requires at least:    6.5
 * Requires PHP:         8.1
 * Requires Plugins:     woocommerce
 * Author:               Stackin
 * Author URI:           https://stackin.io
 * License:              GPLv2 or later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          stackin-nfe-for-woocommerce
 * Domain Path:          /languages
 * WC requires at least: 8.9
 * WC tested up to:      11.4
 *
 * @package Stackin\WooCommerce
 */

namespace Stackin\WooCommerce;

defined( 'ABSPATH' ) || exit;

if ( version_compare( PHP_VERSION, '8.1', '<' ) ) {
	add_action(
		'admin_notices',
		static function () {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}

			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html__( 'Stackin NF-e for WooCommerce needs PHP 8.1 or later.', 'stackin-nfe-for-woocommerce' )
			);
		}
	);

	return;
}

require_once __DIR__ . '/src/autoload.php';

( new Plugin( __FILE__ ) )->register();
