<?php
/**
 * Registry of genuinely-public GG REST routes, plus the guard that stops a
 * stale nonce from 403ing an anonymous caller on one.
 *
 * Companion to `Nonce` — read that file's docblock first for the failure this
 * exists to prevent.
 *
 * THE ARGUMENT. A route declared `'permission_callback' => '__return_true'`
 * is, by its own declaration, callable by anyone. For a caller with no session,
 * the `wp_rest` nonce on such a route protects nothing: CSRF is the forging of
 * a request *as somebody*, and there is nobody to forge as. All the nonce
 * actually does there is bind the request to a 24-hour window — which is fatal
 * the moment the page carrying it is cached for longer than that.
 *
 * So: when an ANONYMOUS caller hits an allow-listed public GG route with a
 * nonce WP rejected, serve the request as the plain anonymous request it always
 * was, instead of returning "Cookie check failed".
 *
 * WHAT THIS DELIBERATELY WILL NOT DO. It never touches a request that carries a
 * valid login cookie. A signed-in member with a stale nonce keeps getting the
 * 403 — silently downgrading THAT request to anonymous would hand a logged-in
 * person a guest-shaped result (a booking filed against no account, an empty
 * portal) with no error to explain it, and would drop the CSRF protection that
 * is real once a session exists. Their recovery is the client-side refresh in
 * `assets/js/gg-rest-nonce.js`, which replays the call with a live nonce.
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core\REST;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Allow-list of public GG REST routes + the anonymous-nonce guard.
 */
final class PublicRoutes {

	/**
	 * Allow-listed route prefixes, each a leading-slash path like
	 * `/gather-grove/v1/auth/`.
	 *
	 * @var string[]
	 */
	private static $allowed = array();

	/**
	 * Wire the guard. Called once from bootstrap.php by the winning copy.
	 *
	 * ⚠️ Priority MUST stay above 100. WordPress registers its own
	 * `rest_cookie_check_errors()` on this filter at **100**, not the default 10
	 * (`wp-includes/default-filters.php`) — so anything at a lower priority runs
	 * BEFORE the nonce is checked, is handed `null`, and silently does nothing.
	 * That exact mistake shipped in a first draft of this class and passed its
	 * unit tests (they call the callback directly); only a live request caught
	 * it. If you change this number, re-verify with a real HTTP call.
	 *
	 * @return void
	 */
	public static function register_hooks(): void {
		add_filter( 'rest_authentication_errors', array( self::class, 'forgive_anonymous_nonce' ), 110 );
	}

	/**
	 * Declare a route (or a whole family of them) as publicly callable.
	 *
	 * Matching is a PREFIX match on the literal path, so passing
	 * `'gather-grove/v1'` + `'/auth/'` covers `/auth/login`, `/auth/register`
	 * and `/auth/reset-request` in one call. Pass literal path segments — never
	 * the `(?P<id>…)` regex a route was registered with.
	 *
	 * Only ever list routes whose `permission_callback` really is open. Listing
	 * a capability-gated route here would NOT bypass its permission callback
	 * (that still runs and still refuses), but it would make an anonymous
	 * caller's rejection arrive from the wrong layer — so keep the list honest.
	 *
	 * @param string $namespace REST namespace, e.g. 'gather-grove/booking/v1'.
	 * @param string $route     Literal route prefix, e.g. '/auth/'.
	 * @return void
	 */
	public static function allow( string $namespace, string $route ): void {
		$path = '/' . trim( $namespace, '/' ) . '/' . ltrim( $route, '/' );

		if ( ! in_array( $path, self::$allowed, true ) ) {
			self::$allowed[] = $path;
		}
	}

	/**
	 * Every prefix registered so far. Test seam / introspection.
	 *
	 * @return string[]
	 */
	public static function allowed(): array {
		return self::$allowed;
	}

	/**
	 * Drop `rest_cookie_invalid_nonce` for anonymous callers on public GG routes.
	 *
	 * @param mixed $result Current authentication verdict (null|true|WP_Error).
	 * @return mixed
	 */
	public static function forgive_anonymous_nonce( $result ) {
		if ( ! is_wp_error( $result ) ) {
			return $result;
		}

		/** @var WP_Error $result */
		if ( 'rest_cookie_invalid_nonce' !== $result->get_error_code() ) {
			return $result;
		}

		// A real session is in play — never silently downgrade it. See the
		// file docblock.
		if ( is_user_logged_in() ) {
			return $result;
		}

		if ( ! self::is_allowed( self::current_route() ) ) {
			return $result;
		}

		// Exactly what core does for a request that carried no nonce at all.
		wp_set_current_user( 0 );

		return true;
	}

	/**
	 * Whether a route path sits under an allow-listed prefix.
	 *
	 * @param string $route Leading-slash route path.
	 * @return bool
	 */
	private static function is_allowed( string $route ): bool {
		if ( '' === $route ) {
			return false;
		}

		foreach ( self::$allowed as $prefix ) {
			if ( 0 === strpos( $route, $prefix ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The REST route being served, with a leading slash.
	 *
	 * `rest_authentication_errors` fires from `WP_REST_Server::check_authentication()`,
	 * which runs BEFORE dispatch — so no `WP_REST_Request` is available and the
	 * route has not been matched yet. `rest_api_loaded()` has however already
	 * put the requested path in the `rest_route` query var (it is the value it
	 * hands to `serve_request()`), for both pretty and plain permalinks.
	 *
	 * @return string
	 */
	private static function current_route(): string {
		if ( isset( $GLOBALS['wp'] ) && ! empty( $GLOBALS['wp']->query_vars['rest_route'] ) ) {
			return '/' . ltrim( (string) $GLOBALS['wp']->query_vars['rest_route'], '/' );
		}

		return '';
	}

	/**
	 * Reset the registry. Test seam only.
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$allowed = array();
	}
}
