<?php
/**
 * Making the app installable, and teaching the one gesture that installs it.
 *
 * @package GatherGrove\Core\Pwa
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Pwa;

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

	/**
	 * The tags that make a page installable.
	 *
	 * 🚨 **Returned as a string, not just echoed on `wp_head`**, because the
	 * suite's most-used member surfaces — a room, a campfire, the messages
	 * inbox — are **standalone documents that never run `wp_head()`**. A
	 * manifest link emitted only on that hook would be missing from exactly
	 * the pages a member would want to install. Those views print this
	 * themselves; see the Communities side of P1 — or, better, call
	 * {@see self::print_tags()}, which prints the same thing escaped at the
	 * echo.
	 */
	public static function head_html(): string {
		$tags = self::tags_html();

		if ( '' === $tags ) {
			return '';
		}

		$js = self::worker_js();

		return $tags . ( '' !== $js ? '<script>' . $js . '</script>' . "\n" : '' );
	}

	/**
	 * Print the head tags, escaped at the echo (0.70.0).
	 *
	 * 🚨 wp.org's scanner ignores `phpcs:ignore`, so "built from escaped parts"
	 * behind an annotation is still a finding. The `<link>` / `<meta>` tags go
	 * through `wp_kses()` with an allow-list of exactly those two tags, and the
	 * worker registration through `wp_print_inline_script_tag()`. The output
	 * is the same markup {@see self::head_html()} returns.
	 *
	 * For the standalone member documents that run no `wp_head()`.
	 */
	public static function print_tags(): void {
		$tags = self::tags_html();

		if ( '' === $tags ) {
			return;
		}

		echo wp_kses( $tags, self::TAG_HTML );

		$js = self::worker_js();

		if ( '' !== $js ) {
			wp_print_inline_script_tag( $js );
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
	 * Start the service worker (P2).
	 *
	 * ⚠ **Registered from the head tags rather than on its own hook**, because
	 * the surfaces that matter are standalone documents which run no
	 * `wp_head()` — the same reason {@see self::head_html()} is a string. One
	 * source, one place to keep in step.
	 *
	 * 🔑 `scope: '/'` is stated explicitly. The worker is served from the site
	 * root so its default scope is already right, and saying so means a browser
	 * that resolves the URL oddly fails loudly here rather than quietly
	 * controlling nothing.
	 */
	private static function worker_js(): string {
		if ( ! class_exists( ServiceWorker::class ) ) {
			return '';
		}

		$url   = esc_url( ServiceWorker::url() );
		$scope = esc_url( home_url( '/' ) );

		return 'if("serviceWorker" in navigator){window.addEventListener("load",function(){'
			. 'navigator.serviceWorker.register("' . $url . '",{scope:"' . $scope . '"}).catch(function(){});'
			. '});}';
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
	 * Rendered by a host plugin where it makes sense (the community home, the
	 * inbox), never injected site-wide by core: core does not own a
	 * member-facing screen (portal-shell contract §9.4), and a floating banner
	 * that appears on somebody else's page is the opposite of the boundary the
	 * whole R-arc drew.
	 */
	public static function prompt_html(): string {
		if ( ! self::should_offer() ) {
			return '';
		}

		return self::prompt_markup() . '<script>' . self::prompt_js() . '</script><style>' . self::prompt_css() . '</style>';
	}

	/**
	 * Print the install prompt, escaped at the echo (0.70.0) — the same
	 * output {@see self::prompt_html()} returns. Markup through `wp_kses()`
	 * with an allow-list of exactly its tags and data attributes, the script
	 * through `wp_print_inline_script_tag()`, the rules through `wp_kses()`
	 * allowing `<style>` alone (the CSS holds no `>` or `&` for it to touch).
	 */
	public static function print_prompt(): void {
		if ( ! self::should_offer() ) {
			return;
		}

		echo wp_kses( self::prompt_markup(), self::PROMPT_HTML );
		wp_print_inline_script_tag( self::prompt_js() );
		echo wp_kses( '<style>' . self::prompt_css() . '</style>', array( 'style' => array() ) );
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

	/**
	 * ⚠ Inline, like the shell's own behaviour budget: this is ~30 lines that
	 * must run on standalone documents which load no enqueued assets at all.
	 */
	private static function prompt_js(): string {
		return '(function(){'
			. 'var box=document.querySelector("[data-gg-pwa-install]");if(!box)return;'
			// Already installed? Then this was answered long ago.
			. 'if(window.matchMedia&&window.matchMedia("(display-mode: standalone)").matches)return;'
			. 'if(window.navigator.standalone)return;'
			// 🚨 **"Not now" means not now, not never.** The first version stored
			// a permanent flag, so one tap — or a mis-tap on a small × — closed
			// the only invitation a member would ever get, with no way back.
			// Found the hard way on a real phone. It now expires, and the KEY
			// NAME CHANGED deliberately: an old permanent dismissal is ignored
			// rather than migrated, so anybody stuck behind one gets the offer
			// back on this release.
			. 'try{var until=parseInt(window.localStorage.getItem("ggPwaSnoozedUntil")||"0",10);'
			. 'if(until&&Date.now()<until)return;}catch(e){}'
			. 'var go=box.querySelector("[data-gg-pwa-go]"),ios=box.querySelector("[data-gg-pwa-ios]"),no=box.querySelector("[data-gg-pwa-dismiss]");'
			. 'var deferred=null;'
			. 'window.addEventListener("beforeinstallprompt",function(e){e.preventDefault();deferred=e;box.hidden=false;if(go)go.hidden=false;});'
			// iOS: no event will ever come, so decide from the platform and
			// show the gesture instead.
			. 'var isIos=/iPad|iPhone|iPod/.test(window.navigator.userAgent)&&!window.MSStream;'
			. 'if(isIos){box.hidden=false;if(ios)ios.hidden=false;}'
			. 'if(go){go.addEventListener("click",function(){if(!deferred)return;deferred.prompt();deferred=null;box.hidden=true;});}'
			. 'if(no){no.addEventListener("click",function(){box.hidden=true;'
			. 'try{window.localStorage.setItem("ggPwaSnoozedUntil",String(Date.now()+30*24*60*60*1000));}catch(e){}});}'
			. '})();';
	}

	/**
	 * ⚠ Literal fallbacks on every token: a standalone Communities document
	 * loads no `tokens.css` (the 1.5.0 lesson, still true).
	 */
	private static function prompt_css(): string {
		// ⚠ Stacked, not a row. The first version was a flex row of copy +
		// hint + a bare ×, which on a phone wrapped into an unreadable block
		// with the one thing you could press hidden at the end of it.
		return '.gg-pwa-install{display:flex;flex-direction:column;align-items:flex-start;gap:.5rem;'
			. 'margin:1.25rem 0;padding:1rem 1.1rem;'
			. 'border-radius:var(--gg-radius-lg,16px);background:var(--gg-color-surface,#FFFFFF);'
			. 'box-shadow:var(--gg-shadow-sm,0 2px 12px rgba(28,26,22,.06));font-size:.9rem;line-height:1.5;}'
			. '.gg-pwa-install[hidden]{display:none;}'
			. '.gg-pwa-install__text{margin:0;font-weight:600;}'
			. '.gg-pwa-install__ios{margin:0;color:var(--gg-color-text-muted,#6b675f);}'
			. '.gg-pwa-install__go{border:0;border-radius:999px;padding:.55rem 1.2rem;font:inherit;font-weight:600;cursor:pointer;'
			. 'background:var(--gg-color-primary,#254032);color:var(--gg-color-text-inverse,#FEFAF7);}'
			// A labelled control, not a bare ×: a member should know what they
			// are pressing, and "Not now" says what it now actually does.
			. '.gg-pwa-install__no{border:0;background:none;font:inherit;font-size:.85rem;cursor:pointer;padding:.35rem 0;'
			. 'color:var(--gg-color-text-muted,#6b675f);text-decoration:underline;min-height:2.75rem;}';
	}

	private static function on_member_surface(): bool {
		return class_exists( MemberSurface::class ) && MemberSurface::is_current();
	}
}
