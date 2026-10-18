<?php
/**
 * Making the app installable, and teaching the one gesture that installs it.
 *
 * @package GatherGrove\Core\Pwa
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Pwa;

use GatherGrove\Core\Core;
use GatherGrove\Core\Portal\Shell\MemberSurface;

defined( 'ABSPATH' ) || exit;

/**
 * The other half of slice **P1** — and per `pwa-tier-spec.md` §3, the half
 * that *is* the product.
 *
 * ## 🚨 Why an install prompt is not a nicety
 *
 * On iPhone, **web push works only for a site already added to the Home
 * Screen** (Safari 16.4+), there is no `beforeinstallprompt` event to trigger
 * that, and the gesture is buried in the Share sheet. So on the platform most
 * studio members are using, installation is a *precondition* for everything
 * P3 will ship — and nobody discovers a submenu on their own.
 *
 * Android is the easy case: the browser fires `beforeinstallprompt`, we keep
 * it, and a button spends it.
 *
 * ## ⚠ Asked once, in context, and never again
 *
 * - Only on a **member surface** — the app is the members' area, and a
 *   marketing page advertising an app to a stranger is an ad.
 * - Only when the studio has actually given us an icon
 *   ({@see Manifest::is_installable()}), because an install prompt for an app
 *   that cannot install spends the one ask we get.
 * - Dismissal is remembered in `localStorage`, not a cookie: it is a UI
 *   preference for this device, it must survive logout, and it must never
 *   travel to the server on every request.
 * - Never on a device that is already running the installed app —
 *   `display-mode: standalone` means they said yes months ago.
 *
 * 2026-08-17: the PWA tier is free — *"for the benefit of the masses"* — and
 * the reason is strategic rather than generous: the app IS the "own your
 * business" argument, and behind a plan it is only made to the studios who
 * already bought it.
 */
final class Install {

	/**
	 * Static payload — never instantiated.
	 */
	private function __construct() {
	}

	public static function register_hooks(): void {
		add_action( 'wp_head', array( __CLASS__, 'print_head' ), 5 );
	}

	/** Script handle for the service-worker registration (0.71.1). */
	public const WORKER_HANDLE = 'gg-pwa-worker';

	/** Script AND style handle for the install prompt (0.71.1). */
	public const PROMPT_HANDLE = 'gg-pwa-install';

	/**
	 * The tags that make a page installable, as a string.
	 *
	 * 🚨 **Kept for callers that place the tags themselves**, because the
	 * suite's most-used member surfaces — a room, a campfire, a
	 * conversation — are **standalone documents that never run `wp_head()`**. Prefer
	 * {@see self::print_tags()}, which prints the same thing escaped at the
	 * echo; this returns exactly what it prints.
	 *
	 * 0.71.1: no hand-written `<script>` any more (wp.org Communities Round 1,
	 * "use wp_enqueue commands"). The worker registration is the registered
	 * `gg-pwa-worker` script, printed through `wp_print_scripts()`.
	 */
	public static function head_html(): string {
		ob_start();
		self::print_tags();
		$html = ob_get_clean();

		return (string) $html;
	}

	/**
	 * Print the head tags, escaped at the echo (0.70.0).
	 *
	 * 🚨 wp.org's scanner ignores `phpcs:ignore`, so "built from escaped parts"
	 * behind an annotation is still a finding. The `<link>` / `<meta>` tags go
	 * through `wp_kses()` with an allow-list of exactly those two tags.
	 *
	 * 0.71.1: the worker registration is an enqueue-API script —
	 * `assets/js/gg-pwa-worker.js`, with the two per-site values as a one-line
	 * `wp_add_inline_script()` before it — printed right here through
	 * `wp_print_scripts()`, because the standalone member documents this is
	 * for run no `wp_head()` / `wp_footer()` to print a queue. On a themed page
	 * this runs on `wp_head` and prints the same way; a handle already printed
	 * is not printed twice.
	 */
	public static function print_tags(): void {
		$tags = self::tags_html();

		if ( '' === $tags ) {
			return;
		}

		echo wp_kses( $tags, self::TAG_HTML );

		if ( self::register_worker() ) {
			wp_print_scripts( array( self::WORKER_HANDLE ) );
		}
	}

	/** What {@see self::print_tags()} lets through `wp_kses()`. */
	private const TAG_HTML = array(
		'link' => array(
			'rel'  => true,
			'href' => true,
		),
		'meta' => array(
			'name'    => true,
			'content' => true,
		),
	);

	/**
	 * The manifest link and the meta tags, or '' when the site has no app.
	 */
	private static function tags_html(): string {
		if ( ! Manifest::is_installable() ) {
			return '';
		}

		$manifest = Manifest::url();
		$data     = Manifest::data();
		$icons    = Manifest::icons();
		$apple    = function_exists( 'get_site_icon_url' ) ? (string) get_site_icon_url( 180 ) : '';

		$html = '<link rel="manifest" href="' . esc_url( $manifest ) . '">' . "\n"
			. '<meta name="theme-color" content="' . esc_attr( (string) $data['theme_color'] ) . '">' . "\n"
			// iOS ignores the manifest for the home-screen title and icon and
			// reads these instead. Both sets are required; neither is legacy.
			. '<meta name="apple-mobile-web-app-capable" content="yes">' . "\n"
			. '<meta name="apple-mobile-web-app-status-bar-style" content="default">' . "\n"
			. '<meta name="apple-mobile-web-app-title" content="' . esc_attr( (string) $data['short_name'] ) . '">' . "\n";

		if ( '' !== $apple ) {
			$html .= '<link rel="apple-touch-icon" href="' . esc_url( $apple ) . '">' . "\n";
		} elseif ( array() !== $icons ) {
			$html .= '<link rel="apple-touch-icon" href="' . esc_url( (string) $icons[0]['src'] ) . '">' . "\n";
		}

		return $html;
	}

	/**
	 * Register the service-worker start-up script (P2), or false when there is
	 * no worker to start.
	 *
	 * ⚠ **Printed with the head tags rather than on its own hook**, because
	 * the surfaces that matter are standalone documents which run no
	 * `wp_head()` — the same reason {@see self::head_html()} exists. One
	 * source, one place to keep in step.
	 *
	 * The file carries the logic; the only thing that crosses from PHP is the
	 * worker URL and its scope, as one `window.ggPwaWorker = {…};` line.
	 */
	private static function register_worker(): bool {
		if ( ! class_exists( ServiceWorker::class ) ) {
			return false;
		}

		if ( wp_script_is( self::WORKER_HANDLE, 'registered' ) ) {
			return true;
		}

		wp_register_script(
			self::WORKER_HANDLE,
			Core::asset_url( 'assets/js/gg-pwa-worker.js' ),
			array(),
			Core::VERSION,
			array(
				'in_footer' => false,
				'strategy'  => 'defer',
			)
		);

		$config = array(
			'url'   => esc_url_raw( ServiceWorker::url() ),
			'scope' => esc_url_raw( home_url( '/' ) ),
		);

		wp_add_inline_script( self::WORKER_HANDLE, 'window.ggPwaWorker = ' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );

		return true;
	}

	/**
	 * ⚠ Member surfaces only, and asked on `wp_head` — which runs after `wp`,
	 * so {@see MemberSurface::is_current()} answers honestly rather than
	 * tripping its own guard.
	 */
	public static function print_head(): void {
		if ( ! self::on_member_surface() ) {
			return;
		}

		self::print_tags();
	}

	/** Should this page offer the prompt at all? */
	public static function should_offer(): bool {
		return Manifest::is_installable() && is_user_logged_in();
	}

	/**
	 * The prompt itself — one calm line, dismissible, platform-aware.
	 *
	 * Rendered by a host plugin where it makes sense (the community home, a
	 * conversation), never injected site-wide by core: core does not own a
	 * member-facing screen (portal-shell contract §9.4), and a floating banner
	 * that appears on somebody else's page is the opposite of the boundary the
	 * whole R-arc drew.
	 */
	public static function prompt_html(): string {
		ob_start();
		self::print_prompt();
		$html = ob_get_clean();

		return (string) $html;
	}

	/**
	 * Print the install prompt, escaped at the echo (0.70.0) — the same
	 * output {@see self::prompt_html()} returns. Markup through `wp_kses()`
	 * with an allow-list of exactly its tags and data attributes.
	 *
	 * 0.71.1: the behaviour and the rules are files —
	 * `assets/js/gg-pwa-install.js` and `assets/css/gg-pwa-install.css`, one
	 * `gg-pwa-install` handle each — printed here through `wp_print_styles()`
	 * and `wp_print_scripts()` rather than queued, because the host pages
	 * include standalone documents that print no queue. Printed once per page.
	 */
	public static function print_prompt(): void {
		if ( ! self::should_offer() ) {
			return;
		}

		echo wp_kses( self::prompt_markup(), self::PROMPT_HTML );

		self::register_prompt_assets();
		wp_print_styles( array( self::PROMPT_HANDLE ) );
		wp_print_scripts( array( self::PROMPT_HANDLE ) );
	}

	/**
	 * The prompt's script and stylesheet. Static files: nothing per-site
	 * crosses, so there is no inline data at all.
	 */
	private static function register_prompt_assets(): void {
		if ( ! wp_style_is( self::PROMPT_HANDLE, 'registered' ) ) {
			wp_register_style(
				self::PROMPT_HANDLE,
				Core::asset_url( 'assets/css/gg-pwa-install.css' ),
				array(),
				Core::VERSION
			);
		}

		if ( ! wp_script_is( self::PROMPT_HANDLE, 'registered' ) ) {
			wp_register_script(
				self::PROMPT_HANDLE,
				Core::asset_url( 'assets/js/gg-pwa-install.js' ),
				array(),
				Core::VERSION,
				array(
					'in_footer' => true,
					'strategy'  => 'defer',
				)
			);
		}
	}

	/** What {@see self::print_prompt()} lets through `wp_kses()`. */
	private const PROMPT_HTML = array(
		'div'    => array(
			'class'               => true,
			'data-gg-pwa-install' => true,
			'hidden'              => true,
		),
		'p'      => array(
			'class'           => true,
			'data-gg-pwa-ios' => true,
			'hidden'          => true,
		),
		'button' => array(
			'type'                => true,
			'class'               => true,
			'data-gg-pwa-go'      => true,
			'data-gg-pwa-dismiss' => true,
			'hidden'              => true,
		),
	);

	private static function prompt_markup(): string {

		$name = (string) Manifest::data()['short_name'];

		$html = '<div class="gg-pwa-install" data-gg-pwa-install hidden>'
			. '<p class="gg-pwa-install__text">'
			. esc_html(
				sprintf(
					/* translators: %s: the studio's short name. */
					__( 'Add %s to your home screen — it opens full screen, like an app.', 'gather-grove-core' ),
					$name
				)
			)
			. '</p>'
			// Android's real install button. Hidden until the browser tells us
			// it is possible, because a button that fails is worse than none.
			. '<button type="button" class="gg-pwa-install__go" data-gg-pwa-go hidden>'
			. esc_html__( 'Add to home screen', 'gather-grove-core' )
			. '</button>'
			// 🚨 iOS gets NO button, ever — Apple provides no way to trigger
			// the install, so the gesture is the whole instruction. It is
			// therefore written as a STEP, not as a trailing aside: the first
			// version put it in a span after the copy, and on a phone that read
			// as a wall of words with no button and nothing to press. Reported
			// from a real device, 2026-08-17.
			. '<p class="gg-pwa-install__ios" data-gg-pwa-ios hidden>'
			. esc_html__( 'On iPhone: tap the Share button below, then “Add to Home Screen”.', 'gather-grove-core' )
			. '</p>'
			. '<button type="button" class="gg-pwa-install__no" data-gg-pwa-dismiss>'
			. esc_html__( 'Not now', 'gather-grove-core' )
			. '</button>'
			. '</div>';

		return $html;
	}

	private static function on_member_surface(): bool {
		return class_exists( MemberSurface::class ) && MemberSurface::is_current();
	}
}
