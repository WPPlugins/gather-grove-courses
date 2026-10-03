<?php
/**
 * The service worker — what the app does when the network is not there.
 *
 * @package GatherGrove\Core\Pwa
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Pwa;

use GatherGrove\Core\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Slice **P2** of `pwa-tier-spec.md` §6.
 *
 * ## 🚨 The rule this class exists to keep: never cache authenticated HTML
 *
 * A service worker cache is **shared by every profile on the device and
 * survives logout**. Caching a rendered room or a private conversation means a
 * family iPad can show one member's private messages to the next person who
 * opens the app. That is not a performance trade-off; it is a data breach with
 * a loading-spinner benefit.
 *
 * So the policy is deliberately dull, and the dullness is the feature:
 *
 * - **Cache-first** — fonts, CSS, JS, images, the offline page. Static,
 *   identical for every member, versioned by the core version.
 * - **Network-only** — every HTML document and every REST call. No exceptions,
 *   no *"stale-while-revalidate on the room, it's fine"*.
 * - **Offline fallback** — one plugin-owned page that says the studio's name
 *   and "you're offline". **Never a cached copy of something real.**
 *
 * ⚠ So the offline story is *"the app opens and tells you the truth"*, not
 * *"read your rooms on the subway"*. Genuine offline reading needs a
 * per-member encrypted store and a sync model — a different and much larger
 * feature. **Do not let a later change quietly start it here.**
 *
 * ## 🚨 Why this one needs a rewrite when the manifest did not
 *
 * A service worker controls only **its own path and below**. Served from
 * `/?gg-sw=1` its scope would be the query string's path — the site root by
 * accident of URL parsing on some browsers and nothing at all on others — so
 * unlike {@see Manifest} it genuinely needs a real path. That means a rewrite
 * rule, and a rewrite rule lives in an option that only reaches a site when
 * something flushes.
 *
 * Core owns no version-stamped flush (each plugin owns its own), so this class
 * carries the smallest possible one: an option holding the core version, and a
 * flush when it changes. ⚠ It is the ONE thing in core that writes a rewrite
 * rule, and it is worth keeping that way.
 */
final class ServiceWorker {

	/** The path the worker is served from. Root-scoped by construction. */
	public const PATH = 'gg-sw.js';

	public const QUERY_VAR = 'gg_service_worker';

	/** Where the flush stamp lives, so a core upgrade re-registers the rule. */
	private const OPTION_VERSION = 'gg_core_sw_rewrite_version';

	/**
	 * Static payload — never instantiated.
	 */
	private function __construct() {
	}

	public static function register_hooks(): void {
		add_action( 'init', array( __CLASS__, 'register_rewrite' ) );
		add_action( 'init', array( __CLASS__, 'maybe_flush' ), 99 );
		add_filter( 'query_vars', array( __CLASS__, 'register_query_var' ) );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_serve' ) );
	}

	public static function register_rewrite(): void {
		add_rewrite_rule( '^' . self::PATH . '$', 'index.php?' . self::QUERY_VAR . '=1', 'top' );
	}

	/**
	 * ⚠ Keyed on the core version, not flushed on every load:
	 * `flush_rewrite_rules()` is an option write and a full rule rebuild, not
	 * something to do per request. The same shape Communities uses for its own
	 * routes.
	 */
	public static function maybe_flush(): void {
		if ( ! function_exists( 'flush_rewrite_rules' ) ) {
			return;
		}

		if ( get_option( self::OPTION_VERSION ) === Core::VERSION ) {
			return;
		}

		flush_rewrite_rules( false );
		update_option( self::OPTION_VERSION, Core::VERSION, true );
	}

	/**
	 * @param array<int, string> $vars
	 * @return array<int, string>
	 */
	public static function register_query_var( $vars ) {
		if ( is_array( $vars ) ) {
			$vars[] = self::QUERY_VAR;
		}

		return $vars;
	}

	public static function url(): string {
		return home_url( '/' . self::PATH );
	}

	public static function maybe_serve(): void {
		if ( '' === (string) get_query_var( self::QUERY_VAR ) ) {
			return;
		}

		status_header( 200 );
		header( 'Content-Type: application/javascript; charset=utf-8' );
		// ⚠ The worker script itself must not be cached by the HTTP layer, or a
		// studio's browser keeps running last month's caching policy. Browsers
		// already bypass HTTP cache for the worker on update checks; this makes
		// the intermediaries agree.
		header( 'Cache-Control: no-cache, must-revalidate, max-age=0' );

		// ⚠ The one accepted wp.org scanner finding in core: a JavaScript
		// response body has no HTML escaping that would not corrupt it. Every
		// value in it is escaped where it is built (esc_url_raw, wp_json_encode).
		// Listed in bin/wporg/sniff-baseline.txt, so a second one fails CI.
		echo self::script(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a JavaScript document, not HTML.
		exit;
	}

	/**
	 * The worker.
	 *
	 * 🔑 **Versioned cache name.** On activate, every cache whose name is not
	 * the current one is deleted — so a core upgrade cannot leave a member
	 * running a stale shell, and `skipWaiting()` + `clients.claim()` make that
	 * happen on this visit rather than the next.
	 */
	public static function script(): string {
		$cache   = 'gg-static-v' . Core::VERSION;
		$offline = esc_url_raw( add_query_arg( Offline::QUERY_ARG, '1', home_url( '/' ) ) );

		// 🚨 Resolved by WordPress, never assumed. A subdirectory install serves
		// REST at /studio/wp-json/ and admin-ajax at /studio/wp-admin/…, and the
		// hardcoded root paths this replaced never matched there — so member
		// data from both endpoints fell through to the static-asset cache.
		$rest = (string) wp_parse_url( rest_url(), PHP_URL_PATH );
		$ajax = (string) wp_parse_url( admin_url( 'admin-ajax.php' ), PHP_URL_PATH );

		return "/* Gather Grove — the app's offline behaviour. Generated; edit src/Pwa/ServiceWorker.php. */\n"
			. 'var GG_CACHE = ' . wp_json_encode( $cache ) . ";\n"
			. 'var GG_OFFLINE = ' . wp_json_encode( $offline ) . ";\n"
			. 'var GG_REST_PATH = ' . wp_json_encode( $rest ) . ";\n"
			. 'var GG_AJAX_PATH = ' . wp_json_encode( $ajax ) . ";\n"
			. <<<'JS'

self.addEventListener( 'install', function ( event ) {
	// The offline page is the only document ever put in the cache, and it is
	// ours — it contains nobody's content.
	event.waitUntil(
		caches.open( GG_CACHE ).then( function ( cache ) {
			return cache.add( new Request( GG_OFFLINE, { credentials: 'omit' } ) );
		} ).then( function () {
			return self.skipWaiting();
		} )
	);
} );

self.addEventListener( 'activate', function ( event ) {
	// Every cache but this version's goes, so an upgrade cannot leave somebody
	// running last month's shell.
	event.waitUntil(
		caches.keys().then( function ( keys ) {
			return Promise.all( keys.map( function ( key ) {
				return key === GG_CACHE ? null : caches.delete( key );
			} ) );
		} ).then( function () {
			return self.clients.claim();
		} )
	);
} );

/**
 * 🚨 The whole policy, and the reason it is this short.
 *
 * A cache is shared by every profile on the device and survives logout, so an
 * HTML document — a room, a thread, a conversation — is NEVER cached. Static assets
 * are, because they are identical for every member and contain nobody's words.
 */
self.addEventListener( 'fetch', function ( event ) {
	var request = event.request;

	if ( 'GET' !== request.method ) {
		return;
	}

	var url = new URL( request.url );

	// Somebody else's origin is not ours to cache or to serve.
	if ( url.origin !== self.location.origin ) {
		return;
	}

	var isDocument = 'navigate' === request.mode
		|| ( request.headers.get( 'accept' ) || '' ).indexOf( 'text/html' ) !== -1;

	if ( isDocument ) {
		// Network-only, with the offline page as the answer when there is no
		// network. Never a cached copy of a real page.
		event.respondWith(
			fetch( request ).catch( function () {
				return caches.match( GG_OFFLINE );
			} )
		);
		return;
	}

	// REST and admin-ajax carry member data too, and a 200 in a shared cache
	// is the same problem in a different content type.
	if ( ( GG_REST_PATH && url.pathname.indexOf( GG_REST_PATH ) === 0 ) || ( GG_AJAX_PATH && url.pathname === GG_AJAX_PATH ) ) {
		return;
	}

	if ( ! /\.(css|js|woff2?|ttf|otf|png|jpe?g|gif|svg|webp|avif|ico)$/i.test( url.pathname ) ) {
		return;
	}

	event.respondWith(
		caches.match( request ).then( function ( hit ) {
			if ( hit ) {
				return hit;
			}

			return fetch( request ).then( function ( response ) {
				// Only a clean same-origin 200 is worth keeping; an opaque or
				// errored response cached is a broken asset served forever.
				if ( ! response || 200 !== response.status || 'basic' !== response.type ) {
					return response;
				}

				var copy = response.clone();
				caches.open( GG_CACHE ).then( function ( cache ) {
					cache.put( request, copy );
				} );

				return response;
			} );
		} )
	);
} );

/**
 * A push arrived (P3).
 *
 * 🚨 Everything drawn here comes from the payload the site encrypted, and the
 * site never puts a message BODY in one — a notification renders on a lock
 * screen, which is the least private surface a member owns.
 */
self.addEventListener( 'push', function ( event ) {
	var data = {};
	try {
		data = event.data ? event.data.json() : {};
	} catch ( e ) {
		data = {};
	}

	if ( ! data.title ) {
		return;
	}

	event.waitUntil(
		self.registration.showNotification( data.title, {
			body: data.body || '',
			// The tag collapses repeats: five messages from one person is one
			// notification, not five buzzes.
			tag: data.tag || 'gg-message',
			renotify: false,
			data: { url: data.url || '/' }
		} )
	);
} );

/**
 * 🔑 Focus a window the member already has open rather than opening a second
 * one. Somebody tapping a message notification wants the conversation, not a
 * new copy of the app beside the one they were in.
 */
self.addEventListener( 'notificationclick', function ( event ) {
	event.notification.close();

	var target = ( event.notification.data && event.notification.data.url ) || '/';

	event.waitUntil(
		self.clients.matchAll( { type: 'window', includeUncontrolled: true } ).then( function ( windows ) {
			for ( var i = 0; i < windows.length; i++ ) {
				if ( windows[ i ].url === target && 'focus' in windows[ i ] ) {
					return windows[ i ].focus();
				}
			}

			return self.clients.openWindow ? self.clients.openWindow( target ) : null;
		} )
	);
} );
JS;
	}
}
