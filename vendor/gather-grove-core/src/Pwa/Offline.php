<?php
/**
 * The page the app shows when there is no network.
 *
 * @package GatherGrove\Core\Pwa
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Pwa;

defined( 'ABSPATH' ) || exit;

/**
 * Slice **P2** of `pwa-tier-spec.md` §6.2 — *"one plugin-owned page saying the
 * studio's name and 'you're offline'. **Never a cached copy of something
 * real.**"*
 *
 * 🔑 **This is the only document the service worker ever caches**, and it is
 * ours: it contains nobody's words, so a shared device cannot leak one
 * member's content to the next person through it. Everything else — a room, a
 * thread, an inbox — is network-only, for exactly that reason.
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

	public static function maybe_serve(): void {
		if ( '' === (string) get_query_var( self::QUERY_ARG ) ) {
			return;
		}

		status_header( 200 );
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );

		// 🚨 Escaped at the echo, not behind an annotation: wp.org's scanner
		// reads no `phpcs:ignore`. The markup passes `wp_kses()` unchanged —
		// the allow-list is exactly the tags below.
		echo '<!DOCTYPE html>';
		echo wp_kses( self::markup(), self::DOCUMENT_HTML );
		exit;
	}

	/** What {@see self::maybe_serve()} lets through `wp_kses()`. */
	private const DOCUMENT_HTML = array(
		'html'  => array(),
		'head'  => array(),
		'meta'  => array(
			'charset' => true,
			'name'    => true,
			'content' => true,
		),
		'title' => array(),
		'style' => array(),
		'body'  => array(),
		'div'   => array( 'class' => true ),
		'h1'    => array(),
		'p'     => array(),
		'a'     => array(
			'class' => true,
			'href'  => true,
		),
	);

	public static function document(): string {
		return '<!DOCTYPE html>' . self::markup();
	}

	private static function markup(): string {
		$name  = esc_html( (string) get_bloginfo( 'name' ) );
		$data  = Manifest::data();
		$theme = esc_attr( (string) $data['theme_color'] );
		$back  = esc_attr( (string) $data['background_color'] );

		$title   = esc_html__( 'You’re offline', 'gather-grove-core' );
		$message = esc_html__( 'This page needs a connection. Everything will be here when you’re back.', 'gather-grove-core' );
		$retry   = esc_html__( 'Try again', 'gather-grove-core' );

		return '<html><head><meta charset="utf-8">'
			. '<meta name="viewport" content="width=device-width, initial-scale=1">'
			. '<meta name="robots" content="noindex, nofollow">'
			. '<title>' . $title . ' — ' . $name . '</title>'
			. '<style>'
			. 'body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;'
			. 'font-family:Montserrat,-apple-system,sans-serif;background:' . $back . ';color:' . $theme . ';text-align:center;padding:2rem;}'
			. '.gg-offline{max-width:22rem;}'
			. '.gg-offline h1{font-size:1.5rem;margin:0 0 .5rem;}'
			. '.gg-offline p{line-height:1.6;margin:0 0 1.5rem;opacity:.8;}'
			. '.gg-offline__retry{display:inline-block;border-radius:999px;padding:.6rem 1.4rem;font-weight:600;text-decoration:none;'
			. 'background:' . $theme . ';color:' . $back . ';}'
			. '</style></head><body><div class="gg-offline">'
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
