<?php
/**
 * Plugin bootstrap.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests;

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use Stackin\WooCommerce\Plugin;
use WP_UnitTestCase;

/**
 * Covers Plugin.
 */
final class PluginTest extends WP_UnitTestCase {

	/**
	 * WooCommerce lists the plugin as compatible with both features.
	 *
	 * @dataProvider declared_features
	 *
	 * @param string $feature WooCommerce feature id.
	 */
	public function test_declares_compatibility( string $feature ): void {
		$plugins = FeaturesUtil::get_compatible_plugins_for_feature( $feature );

		$this->assertContains( plugin_basename( dirname( __DIR__ ) . '/stackin-nfe-for-woocommerce.php' ), $plugins['compatible'] );
	}

	/**
	 * Features the plugin declares.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function declared_features(): array {
		return array(
			'custom order tables' => array( 'custom_order_tables' ),
			'block checkout'      => array( 'cart_checkout_blocks' ),
		);
	}

	/**
	 * A supported site gets no notice.
	 */
	public function test_boots_without_a_notice(): void {
		$plugin = new Plugin( dirname( __DIR__ ) . '/stackin-nfe-for-woocommerce.php' );
		$plugin->boot();

		$this->assertFalse( has_action( 'admin_notices', array( $plugin, 'render_requirements_notice' ) ) );
	}

	/**
	 * An incomplete package shows a notice to who can fix it, and only to them.
	 */
	public function test_shows_the_notice_only_to_administrators(): void {
		$plugin = new Plugin( '/missing/stackin-nfe-for-woocommerce.php' );
		$plugin->boot();

		$this->assertSame( 10, has_action( 'admin_notices', array( $plugin, 'render_requirements_notice' ) ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertStringContainsString( 'bundled libraries are missing', get_echo( array( $plugin, 'render_requirements_notice' ) ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( '', get_echo( array( $plugin, 'render_requirements_notice' ) ) );
	}
}
