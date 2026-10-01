<?php
/**
 * The web app manifest — a studio's app, per studio, by construction.
 *
 * @package GatherGrove\Core\Pwa
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Pwa;

use GatherGrove\Core\Brand\StyleBridge;

defined( 'ABSPATH' ) || exit;

/**
 * Slice **P1** of `pwa-tier-spec.md` — the tier that puts the studio's own
 * icon on a member's home screen with no app store, no review queue and no
 * developer account.
 *
 * ## 🔑 Why this is core's and not Communities'
 *
 * A Booking-only studio deserves the app: half the value is *"my Schedule, one
 * tap from the home screen"*. And there must be exactly **one** manifest per
 * site — two plugins each declaring one is two apps fighting over one icon —
 * which is a problem `GG_Core_Loader` arbitration already solves (spec §4).
 *
 * ## 🚨 The URL is a query arg, not a rewrite, and that is deliberate
 *
 * A rewrite rule lives in an option and only reaches a site when something
 * flushes; core has no version-stamped flush of its own (each plugin owns
 * that), so a manifest behind a rewrite would be a 404 on every existing
 * install until an unrelated plugin happened to bump its version. A query arg
 * on the home URL works on every permalink structure the moment the code
 * lands. ⚠ The service worker (P2) is different — its **scope** is derived
 * from its URL, so it genuinely needs a root path, and that slice will have to
 * own the flush.
 *
 * ## The icon (spec §5, Rob 2026-08-17)
 *
 * 🔑 **WordPress already has this setting** — Settings → General → Site Icon.
 * Square by construction, ≥512px enforced by core, and 192/512/180 variants
 * generated for us. Rob's decision was *"a dedicated setting, never derived
 * from the logo"*, and this honours it exactly while adding no second field
 * for a studio to leave empty: a wide wordmark squeezed into a circular iOS
 * mask is the failure being avoided, and the Site Icon cannot be one.
 *
 * ⚠ **Never falls back to the Gather Grove leaf.** An app icon is the most
 * visible branding in the entire product, and shipping *our* mark to a
 * member's home screen contradicts what the shell does everywhere else (the
 * studio's logo already wins over ours wherever both exist). No site icon, no
 * icons array — the browser then declines to install, which is the honest
 * outcome and the one that makes the admin notice worth reading.
 */
final class Manifest {

	/** The query arg the manifest answers on. Machine-facing; never pretty. */
	public const QUERY_ARG = 'gg-app-manifest';

	/**
	 * Filter names, so a host plugin can point the app at its own front door
	 * without core learning what a "community home" is.
	 */
	public const FILTER_NAME      = 'gather_grove/pwa/name';
	public const FILTER_SHORT     = 'gather_grove/pwa/short_name';
	public const FILTER_START_URL = 'gather_grove/pwa/start_url';
	public const FILTER_MANIFEST  = 'gather_grove/pwa/manifest';

	/**
	 * Static payload — never instantiated.
	 */
	private function __construct() {
	}

	public static function register_hooks(): void {
		add_filter( 'query_vars', array( __CLASS__, 'register_query_var' ) );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_serve' ) );
	}

	/**
	 * @param array<int, string> $vars
	 * @return array<int, string>
	 */
	public static function register_query_var( $vars ) {
		if ( is_array( $vars ) ) {
			$vars[] = self::QUERY_ARG;
		}

		return $vars;
	}

	/** Where the `<link rel="manifest">` points. */
	public static function url(): string {
		return add_query_arg( self::QUERY_ARG, '1', home_url( '/' ) );
	}

	public static function maybe_serve(): void {
		if ( '' === (string) get_query_var( self::QUERY_ARG ) ) {
			return;
		}

		status_header( 200 );
		nocache_headers();
		header( 'Content-Type: application/manifest+json; charset=utf-8' );

		echo wp_json_encode( self::data(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON document, not HTML.
		exit;
	}

	/**
	 * Every value in here is the studio's. That is the whole point of the
	 * tier: per-studio-ness is free, because every studio already is its own
	 * site.
	 *
	 * @return array<string, mixed>
	 */
	public static function data(): array {
		$name = (string) apply_filters( self::FILTER_NAME, get_bloginfo( 'name' ) );

		$manifest = array(
			'name'             => $name,
			// ⚠ iOS truncates around 12 characters. First word beats an
			// ellipsis: "Inspire" is a studio somebody recognises, "Inspire
			// Roots Fam…" is a mistake.
			'short_name'       => (string) apply_filters( self::FILTER_SHORT, self::first_word( $name ) ),
			'start_url'        => (string) apply_filters( self::FILTER_START_URL, home_url( '/' ) ),
			'scope'            => home_url( '/' ),
			// `standalone`, never `fullscreen` — members need the clock and
			// the battery. This is somebody's studio, not a game.
			'display'          => 'standalone',
			'orientation'      => 'portrait',
			'theme_color'      => self::color( 'primary', '#254032' ),
			'background_color' => self::color( 'background', '#FEFAF7' ),
			'icons'            => self::icons(),
		);

		/**
		 * The whole manifest, last word to the site.
		 *
		 * @param array<string, mixed> $manifest
		 */
		return (array) apply_filters( self::FILTER_MANIFEST, $manifest );
	}

	/**
	 * Has the studio given us something we can put on a home screen?
	 *
	 * Used by the admin notice and by {@see Install::should_offer()} — an
	 * install prompt for an app with no icon wastes the one ask it gets.
	 */
	public static function is_installable(): bool {
		return array() !== self::icons();
	}

	/**
	 * @return list<array<string, string>>
	 */
	public static function icons(): array {
		$icons = array();

		foreach ( array( 192, 512 ) as $size ) {
			$url = function_exists( 'get_site_icon_url' ) ? (string) get_site_icon_url( $size ) : '';
			if ( '' === $url ) {
				continue;
			}

			$icons[] = array(
				'src'     => $url,
				'sizes'   => $size . 'x' . $size,
				'type'    => 'image/png',
				// `maskable` lets Android crop to whatever shape the launcher
				// uses without a white letterbox. The Site Icon is already
				// square and centred, which is exactly what maskable assumes.
				'purpose' => 'any maskable',
			);
		}

		return $icons;
	}

	/**
	 * A resolved brand colour, or the Gather Grove default.
	 *
	 * Reads the studio's **explicit** Brand-tab overrides through
	 * {@see StyleBridge::resolve_palette()}, which returns only what they
	 * actually set — so an unset key falls through here rather than being
	 * guessed at.
	 *
	 * ⚠ Colour is the one place our default IS the right fallback: an
	 * unbranded forest-green status bar is a reasonable neutral, where an
	 * unbranded *icon* would be our logo on somebody else's home screen (see
	 * the class docblock — that one falls back to nothing at all).
	 *
	 * 🚨 A manifest needs a literal `#rrggbb`, not a CSS custom property: it
	 * is read by the operating system's launcher, which has never heard of
	 * `var()`. That is why this resolves rather than emitting a token.
	 */
	private static function color( string $key, string $default ): string {
		if ( ! class_exists( StyleBridge::class ) ) {
			return $default;
		}

		$palette = ( new StyleBridge() )->resolve_palette();
		$value   = isset( $palette[ $key ] ) ? trim( (string) $palette[ $key ] ) : '';

		return '' !== $value && 1 === preg_match( '/^#[0-9a-f]{3,8}$/i', $value ) ? $value : $default;
	}

	private static function first_word( string $name ): string {
		$name  = trim( $name );
		$parts = preg_split( '/\s+/', $name );
		$first = is_array( $parts ) && isset( $parts[0] ) ? (string) $parts[0] : $name;

		return '' !== $first ? $first : $name;
	}
}
