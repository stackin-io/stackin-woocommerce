<?php
/**
 * Signal of a renewal made by another process.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Connection;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * The tokens in memory are not the stored ones any more; nothing was sent with them.
 */
final class TokensReplaced extends RuntimeException {}
