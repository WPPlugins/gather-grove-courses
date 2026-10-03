<?php
/**
 * The page the app shows when there is no network.
 *
 * @package GatherGrove\Core\Pwa
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Pwa;

use GatherGrove\Core\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Slice **P2** of `pwa-tier-spec.md` §6.2 — *"one plugin-owned page saying the
 * studio's name and 'you're offline'. **Never a cached copy of something
 * real.**"*
 *
 * 🔑 **This is the only document the service worker ever caches**, and it is
 * ours: it contains nobody's words, so a shared device cannot leak one
 * member's content to the next person through it. Everything else — a room, a
 * thread, a conversation — is network-only, for exactly that reason.
 *
 * ⚠ It is deliberately not pretty and deliberately not useful. The honest
 * offline story is *"the app opens and tells you the truth"*; a page that
 * looked like the community with nothing in it would be a worse lie than a
 * browser error.
 *
 * ⚠ Self-contained: its own inline CSS, no theme, no `wp_head()`. It is
 * fetched with `credentials: 'omit'` at install time and served to a member
 * who has no connection, so anything it references over the network is a
 * broken image on the one page that must not have one.
 *
 * 0.71.1: the CSS still rides inline — a stylesheet URL is exactly the network
 * reference this page cannot have — but through the dependency API: a
 * source-less `gg-pwa-offline` style handle carrying the rules as
 * `wp_add_inline_style()`, printed with `wp_print_styles()` (wp.org
 * Communities Round 1, "use wp_enqueue commands"). The page is served on
 * `template_redirect`, a full WordPress request, so the API is there to use.
 */
final class Offline {

	public const QUERY_ARG = 'gg-app-offline';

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

	public static function url(): string {
		return add_query_arg( self::QUERY_ARG, '1', home_url( '/' ) );
	}

	/** The source-less style handle that carries the page's rules (0.71.1). */
	public const STYLE_HANDLE = 'gg-pwa-offline';

	public static function maybe_serve(): void {
		if ( '' === (string) get_query_var( self::QUERY_ARG ) ) {
			return;
		}

		status_header( 200 );
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );

		self::render();
		exit;
	}

	/** The document {@see self::maybe_serve()} sends, as a string. */
	public static function document(): string {
		ob_start();
		self::render();
		$html = ob_get_clean();

		return (string) $html;
	}

	/**
	 * Print the document.
	 *
	 * 🚨 Escaped at the echo, not behind an annotation: wp.org's scanner reads
	 * no `phpcs:ignore`. Each piece of markup passes `wp_kses()` unchanged —
	 * the allow-list is exactly the tags below — and the rules go out through
	 * `wp_print_styles()`.
	 */
	private static function render(): void {
		$name  = esc_html( (string) get_bloginfo( 'name' ) );
		$title = esc_html__( 'You’re offline', 'gather-grove-core' );

		echo '<!DOCTYPE html>';
		echo wp_kses(
			'<html><head><meta charset="utf-8">'
				. '<meta name="viewport" content="width=device-width, initial-scale=1">'
				. '<meta name="robots" content="noindex, nofollow">'
				. '<title>' . $title . ' — ' . $name . '</title>',
			self::DOCUMENT_HTML
		);

		if ( ! wp_style_is( self::STYLE_HANDLE, 'registered' ) ) {
			wp_register_style( self::STYLE_HANDLE, false, array(), Core::VERSION );
			wp_add_inline_style( self::STYLE_HANDLE, wp_strip_all_tags( self::css() ) );
		}
		wp_print_styles( array( self::STYLE_HANDLE ) );

		echo wp_kses( '</head>' . self::body(), self::DOCUMENT_HTML );
	}

	/** What {@see self::render()} lets through `wp_kses()`. */
	private const DOCUMENT_HTML = array(
		'html'  => array(),
		'head'  => array(),
		'meta'  => array(
			'charset' => true,
			'name'    => true,
			'content' => true,
		),
		'title' => array(),
		'body'  => array(),
		'div'   => array( 'class' => true ),
		'h1'    => array(),
		'p'     => array(),
		'a'     => array(
			'class' => true,
			'href'  => true,
		),
	);

	/** The page's rules, in the studio's two app colours. */
	private static function css(): string {
		$data  = Manifest::data();
		$theme = esc_attr( (string) $data['theme_color'] );
		$back  = esc_attr( (string) $data['background_color'] );

		return 'body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;'
			. 'font-family:Montserrat,-apple-system,sans-serif;background:' . $back . ';color:' . $theme . ';text-align:center;padding:2rem;}'
			. '.gg-offline{max-width:22rem;}'
			. '.gg-offline h1{font-size:1.5rem;margin:0 0 .5rem;}'
			. '.gg-offline p{line-height:1.6;margin:0 0 1.5rem;opacity:.8;}'
			. '.gg-offline__retry{display:inline-block;border-radius:999px;padding:.6rem 1.4rem;font-weight:600;text-decoration:none;'
			. 'background:' . $theme . ';color:' . $back . ';}';
	}

	private static function body(): string {
		$name    = esc_html( (string) get_bloginfo( 'name' ) );
		$message = esc_html__( 'This page needs a connection. Everything will be here when you’re back.', 'gather-grove-core' );
		$retry   = esc_html__( 'Try again', 'gather-grove-core' );

		return '<body><div class="gg-offline">'
			. '<h1>' . $name . '</h1>'
			. '<p>' . $message . '</p>'
			// An empty href is the page's own address — the one the member
			// asked for, which the worker answered with this page — so following
			// it is a reload: once the connection is back, it gets them there.
			// A link rather than `onclick="location.reload()"`: no script in a
			// page that must work with nothing else loaded.
			. '<a class="gg-offline__retry" href="">' . $retry . '</a>'
			. '</div></body></html>';
	}
}
