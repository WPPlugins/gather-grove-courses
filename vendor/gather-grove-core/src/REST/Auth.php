<?php
/**
 * Permission-callback helpers for REST controllers.
 *
 * Generic capability + nonce checks; the capability strings and the error-code
 * prefix stay per-plugin. Obtain a prefix-bound instance with {@see Auth::for()}
 * and use its methods directly as `permission_callback`, or call them from a
 * controller for a richer message. Errors come back in the canonical shape via
 * {@see Errors} (ecosystem-conventions §5).
 *
 * @package GatherGrove\Core\REST
 */

declare( strict_types=1 );

namespace GatherGrove\Core\REST;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Prefix-bound, stateless permission helpers. One instance per `gg_<plugin>`
 * code prefix, cached by {@see for()}.
 */
final class Auth {

	/**
	 * Cached instances keyed by code prefix.
	 *
	 * @var array<string, self>
	 */
	private static $instances = array();

	/**
	 * The error factory bound to this instance's plugin code prefix.
	 *
	 * @var Errors
	 */
	private $errors;

	/**
	 * Private — obtain instances through {@see for()}.
	 *
	 * @param string $prefix The `gg_<plugin>` code prefix.
	 */
	private function __construct( string $prefix ) {
		$this->errors = Errors::for( $prefix );
	}

	/**
	 * The auth helper bound to a plugin's code prefix.
	 *
	 * @param string $prefix The `gg_<plugin>` segment (e.g. `gg_forms`, `gg_booking`).
	 * @return self
	 */
	public static function for( string $prefix ): self {
		$prefix = rtrim( $prefix, '_' );
		if ( ! isset( self::$instances[ $prefix ] ) ) {
			self::$instances[ $prefix ] = new self( $prefix );
		}
		return self::$instances[ $prefix ];
	}

	/**
	 * Require the given capability. Returns true on pass, WP_Error on fail.
	 *
	 * For write routes (POST/PUT/DELETE), use {@see require_capability_and_nonce()}
	 * — capability over cookie auth without a nonce is CSRF-vulnerable.
	 *
	 * @param string $capability The WP capability to require.
	 * @return true|WP_Error
	 */
	public function require_capability( string $capability ) {
		if ( ! is_user_logged_in() ) {
			return $this->errors->unauthorized();
		}
		if ( ! current_user_can( $capability ) ) {
			return $this->errors->forbidden();
		}
		return true;
	}

	/**
	 * Capability + nonce check for write routes.
	 *
	 * WP REST auto-validates `X-WP-Nonce` against the `wp_rest` nonce for
	 * cookie-authenticated requests; application-password / JWT / OAuth requests
	 * bypass the nonce per WP REST conventions. This is for cookie auth.
	 *
	 * @param string $capability The WP capability to require.
	 * @return true|WP_Error
	 */
	public function require_capability_and_nonce( string $capability ) {
		$cap_check = $this->require_capability( $capability );
		if ( $cap_check instanceof WP_Error ) {
			return $cap_check;
		}

		// rest_cookie_check_errors() returns WP_Error if a cookie-auth request is
		// missing or has a bad nonce; null for other auth methods.
		$cookie_check = rest_cookie_check_errors( null );
		if ( $cookie_check instanceof WP_Error ) {
			return $this->errors->forbidden( $cookie_check->get_error_message() );
		}

		return true;
	}
}
