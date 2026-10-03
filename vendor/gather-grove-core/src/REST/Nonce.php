<?php
/**
 * Ecosystem REST-nonce handling: safe emission, a live refresh endpoint, and
 * the shared client-side resilience script.
 *
 * WHY THIS EXISTS. Every Gather Grove plugin renders a `wp_rest` nonce into
 * page HTML and sends it back as `X-WP-Nonce`. A `wp_rest` nonce is valid for
 * 24 hours. A full-page cache (Varnish on Cloudways, Breeze, Cloudflare) will
 * happily serve that same HTML for days — so the nonce inside it dies while the
 * page lives on, and every anonymous visitor gets
 * `{"code":"rest_cookie_invalid_nonce","message":"Cookie check failed"}` (403)
 * on submit. Observed live 2026-08-03 on a site whose `/register/` was being
 * served at `age: 260959` (3.02 days): registration, login, guest booking and
 * membership purchase were ALL dead for anonymous visitors, with a message that
 * blames the visitor's cookies.
 *
 * The fix has two halves, and both are needed:
 *
 *   1. `for_output()` — emit NOTHING when the visitor is logged out. There is
 *      no session to protect, so the nonce buys no security on a public route;
 *      it only makes the page cache-fragile. Pair it with a client that OMITS
 *      the header when the value is empty (see the note on `''` below).
 *   2. `PublicRoutes` + the `gg-rest-nonce` script — the safety nets, for the
 *      stale-nonce cases emission alone cannot reach (a logged-IN member's tab
 *      left open past 24h, or third-party JS that sends the header anyway).
 *
 * ⚠️ `X-WP-Nonce: ''` IS NOT THE SAME AS NO HEADER. WP core's
 * `rest_cookie_check_errors()` branches on `isset( $_SERVER['HTTP_X_WP_NONCE'] )`
 * — not on the value being truthy. An empty header is therefore checked, fails,
 * and 403s, while an ABSENT header makes core call `wp_set_current_user( 0 )`
 * and serve the request as an ordinary anonymous one. Any client consuming
 * `for_output()` must drop the header entirely when it is `''`; the bundled
 * script does this for every `fetch()` on a `gather-grove/*` route so consumers
 * don't have to touch each call site.
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core\REST;

use GatherGrove\Core\Core;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * REST-nonce emission, refresh endpoint, and the shared client script.
 */
final class Nonce {

	/**
	 * The namespace the refresh route lives under (ecosystem-conventions §5).
	 */
	public const NAMESPACE = 'gather-grove/v1';

	/**
	 * The refresh route, relative to the namespace.
	 */
	public const ROUTE = '/nonce';

	/**
	 * The WP nonce action every GG REST call authenticates against.
	 */
	public const ACTION = 'wp_rest';

	/**
	 * Registered script handle. Declare this in a `wp_register_script()` deps
	 * array and WordPress guarantees it loads first.
	 */
	public const HANDLE = 'gather-grove-rest-nonce';

	/**
	 * Wire the payload. Called once from bootstrap.php by the winning copy.
	 *
	 * @return void
	 */
	public static function register_hooks(): void {
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'register_script' ), 0 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'register_script' ), 0 );
	}

	/**
	 * The nonce to render into page HTML.
	 *
	 * Returns `''` for logged-out visitors ON PURPOSE — see the file docblock.
	 * Consumers must omit the `X-WP-Nonce` header entirely when this is empty.
	 *
	 * @return string A `wp_rest` nonce, or '' when nobody is signed in.
	 */
	public static function for_output(): string {
		return is_user_logged_in() ? wp_create_nonce( self::ACTION ) : '';
	}

	/**
	 * Register `GET /gather-grove/v1/nonce`.
	 *
	 * Public by necessity: its whole job is to hand a fresh nonce to a client
	 * whose page-embedded one has expired, and that client may not be signed in.
	 * It discloses nothing — a nonce for the CALLER's own session is already
	 * derivable by loading any page as that caller.
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			self::ROUTE,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( self::class, 'read' ),
					// Public on purpose: it only mints a nonce for the caller's OWN session (expired-nonce clients may be logged out); it discloses nothing.
					'permission_callback' => '__return_true',
				),
			)
		);
	}

	/**
	 * Hand back a nonce minted for THIS request — always fresh by construction.
	 *
	 * @return WP_REST_Response
	 */
	public static function read(): WP_REST_Response {
		$response = new WP_REST_Response(
			array(
				'nonce'     => wp_create_nonce( self::ACTION ),
				'loggedIn'  => is_user_logged_in(),
			)
		);

		// The one response on the site that must NEVER be cached — a cached
		// nonce endpoint would recreate the exact bug this payload exists to
		// kill, and would do it somewhere much harder to notice.
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
		$response->header( 'Pragma', 'no-cache' );

		return $response;
	}

	/**
	 * Register (not enqueue) the client-side resilience script.
	 *
	 * Consumers declare `Nonce::HANDLE` as a dependency of their own front-end
	 * handles; WordPress then enqueues and prints this first. Nothing ships on
	 * a page that has no GG script on it.
	 *
	 * @return void
	 */
	public static function register_script(): void {
		if ( wp_script_is( self::HANDLE, 'registered' ) ) {
			return;
		}

		wp_register_script(
			self::HANDLE,
			Core::asset_url( 'assets/js/gg-rest-nonce.js' ),
			array(),
			Core::VERSION,
			true
		);

		wp_localize_script( self::HANDLE, 'ggRestNonce', self::script_config() );
	}

	/**
	 * Config the client script reads.
	 *
	 * @return array<string, mixed>
	 */
	private static function script_config(): array {
		return array(
			'url'     => esc_url_raw( rest_url( trim( self::NAMESPACE, '/' ) . self::ROUTE ) ),
			// Substring match against the request URL. Covers both pretty
			// (`/wp-json/gather-grove/…`) and plain (`?rest_route=/gather-grove/…`)
			// permalink forms, and keeps the interceptor off every route
			// that isn't ours.
			'prefix'  => '/gather-grove/',
			/**
			 * JS globals carrying a `nonce` / `restNonce` the refresh should
			 * write back into, so one refresh repairs every later call on
			 * the page instead of one request at a time.
			 *
			 * Each plugin appends the globals it localises.
			 *
			 * @param string[] $globals JS global variable names.
			 */
			'globals' => array_values( array_unique( array_filter( (array) apply_filters( 'gather_grove/core/rest_nonce_globals', array() ), 'is_string' ) ) ),
		);
	}

	/**
	 * Print the script inline, for surfaces that never run `wp_footer()`.
	 *
	 * Communities renders member rooms and profiles as standalone documents
	 * rather than through the theme, so `wp_enqueue_script()` on those pages
	 * queues a script nothing ever prints — the same reason those views emit
	 * their own boot object inline. Call this immediately before that boot
	 * object so the interceptor is installed before any of it can fetch.
	 *
	 * Idempotent, and a no-op when the handle already went out the normal way,
	 * so a page that has both a queued script and an inline surface gets one
	 * copy rather than two competing wrappers.
	 *
	 * @return void
	 */
	public static function print_inline_boot(): void {
		static $printed = false;

		if ( $printed || wp_script_is( self::HANDLE, 'done' ) ) {
			return;
		}

		$printed = true;

		// 0.71.1 — the registered handle, printed through the dependency API
		// (wp.org Communities Round 1: "use wp_enqueue commands"). Same output
		// as before in substance: the config object (now via the
		// `wp_localize_script()` that registration already attaches), then the
		// file. `wp_print_scripts()` marks the handle done, so a later
		// `wp_footer()` on the same page does not print a second copy.
		self::register_script();
		wp_print_scripts( array( self::HANDLE ) );
	}
}
