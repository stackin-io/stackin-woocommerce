<?php
/**
 * Signal that a call can be repeated.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Connection;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * The API did not take the call, because the tokens in memory were replaced or their renewal was cut.
 */
final class CallAgain extends RuntimeException {}
