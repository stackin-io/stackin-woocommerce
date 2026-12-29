<?php
/**
 * Failure of the connection.
 *
 * @package Stackin\WooCommerce
 */

declare( strict_types=1 );

namespace Stackin\WooCommerce\Connection;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * Why the store could not connect, or is not connected any more.
 */
final class ConnectionError extends RuntimeException {

	public const NOT_CONNECTED  = 'not_connected';
	public const LOST           = 'lost';
	public const INSECURE_SITE  = 'insecure_site';
	public const INVALID_STATE  = 'invalid_state';
	public const DENIED         = 'denied';
	public const REFUSED        = 'refused';
	public const RATE_LIMITED   = 'rate_limited';
	public const UNREACHABLE    = 'unreachable';
	public const NO_COMPANY     = 'no_company';
	public const MANY_COMPANIES = 'many_companies';
	public const PERMISSIONS    = 'permissions';
	public const NOT_SAVED      = 'not_saved';
	public const NOT_LISTED     = 'not_listed';
	public const PANEL_REFUSED  = 'panel_refused';

	/**
	 * Takes the reason and what Stackin said about it.
	 *
	 * @param self::* $reason One of the class constants.
	 * @param string  $detail Text of the API, empty when there is none.
	 */
	public function __construct( public readonly string $reason, public readonly string $detail = '' ) {
		parent::__construct( '' === $detail ? $reason : "{$reason}: {$detail}" );
	}
}
