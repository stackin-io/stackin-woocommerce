<?php
/**
 * Runtime requirements.
 *
 * @package Stackin\WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Tests;

use Stackin\WooCommerce\Requirements;
use WP_UnitTestCase;

/**
 * Covers Requirements.
 */
final class RequirementsTest extends WP_UnitTestCase {

	/**
	 * A supported WooCommerce with the libraries in place leaves nothing unmet.
	 */
	public function test_accepts_a_supported_site(): void {
		$this->assertSame( array(), ( new Requirements( Requirements::MIN_WOOCOMMERCE, __FILE__ ) )->unmet() );
	}

	/**
	 * Every unmet requirement is reported.
	 *
	 * @dataProvider unsupported_sites
	 *
	 * @param string|null  $version   WooCommerce version.
	 * @param string       $libraries Path of the libraries.
	 * @param list<string> $expected  Expected codes.
	 */
	public function test_reports_what_is_missing( ?string $version, string $libraries, array $expected ): void {
		$requirements = new Requirements( $version, $libraries );

		$this->assertSame( $expected, $requirements->unmet() );
		$this->assertCount( count( $expected ), array_filter( $requirements->messages() ) );
	}

	/**
	 * Sites the plugin refuses to run on.
	 *
	 * @return array<string, array{0: string|null, 1: string, 2: list<string>}>
	 */
	public static function unsupported_sites(): array {
		return array(
			'WooCommerce inactive' => array( null, __FILE__, array( Requirements::WOOCOMMERCE_INACTIVE ) ),
			'WooCommerce outdated' => array( '8.8.6', __FILE__, array( Requirements::WOOCOMMERCE_OUTDATED ) ),
			'libraries missing'    => array( '11.4.2', '/missing/autoload.php', array( Requirements::LIBRARIES_MISSING ) ),
			'both'                 => array( null, '/missing/autoload.php', array( Requirements::WOOCOMMERCE_INACTIVE, Requirements::LIBRARIES_MISSING ) ),
		);
	}
}
