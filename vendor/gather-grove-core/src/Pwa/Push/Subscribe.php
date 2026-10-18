<?php
/**
 * The one time a member is asked about notifications.
 *
 * @package GatherGrove\Core\Pwa\Push
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Pwa\Push;

use GatherGrove\Core\Core;
use GatherGrove\Core\REST\Nonce;

defined( 'ABSPATH' ) || exit;

/**
 * `pwa-tier-spec.md` §7.4 — *"asked late, once, and never again."*
 *
 * ## ⚠ Never on page load
 *
 * The browser's own heuristics punish a site that asks on arrival, and it is
 * rude besides: a member who has not yet sent a message has no idea what they
 * would be agreeing to. So the control renders **beside the envelope**, where
 * somebody is already thinking about messages, and it asks only when they
 * press it — a permission prompt must come from a gesture or Safari refuses it
 * outright.
 *
 * ## 🚨 One ask, one answer
 *
 * A refusal is permanent as far as this plugin is concerned. `Notification
 * .permission === 'denied'` renders nothing at all — no second banner in a
 * fortnight, no "are you sure?", and nothing that would teach a member to
 * distrust the interface. The browser keeps that decision; we do not try to
 * route around it.
 *
 * ⚠ **On iOS this is invisible until the app is installed** (§3), which is why
 * P1's install prompt is the precondition rather than a nicety: `Notification`
 * is not even defined in a Safari tab.
 */
final class Subscribe {

	/**
	 * Static payload — never instantiated.
	 */
	private function __construct() {
	}

	/** Script AND style handle for the control (0.71.1). */
	public const HANDLE = 'gg-push-subscribe';

	/**
	 * The control, or '' when there is nothing to offer — exactly what
	 * {@see self::print_control()} prints. Prefer that: it is escaped at the
	 * echo, which a caller echoing this string is not.
	 *
	 * ⚠ Renders for a signed-in member on a host that can actually send
	 * ({@see Capability::can_offer()}) — **no subscribe UI at all rather than a
	 * button that fails**, because a member who turns notifications on and
	 * never receives one has been told a lie by the interface and will not try
	 * again.
	 */
	public static function control_html(): string {
		ob_start();
		self::print_control();
		$html = ob_get_clean();

		return (string) $html;
	}

	/**
	 * Print the control (0.71.1): markup through `wp_kses()`, then the
	 * `gg-push-subscribe` stylesheet and script through `wp_print_styles()` /
	 * `wp_print_scripts()`.
	 *
	 * 🚨 No hand-written `<script>` / `<style>` (wp.org Communities Round 1,
	 * "use wp_enqueue commands"). The behaviour is
	 * `assets/js/gg-push-subscribe.js`; the only thing that crosses from PHP
	 * is the key, the route and the nonce, as one `window.ggPush = {…};` line
	 * added before it with `wp_add_inline_script()`.
	 *
	 * Printed here rather than queued because the host is a standalone
	 * document that prints no queue (a conversation page).
	 */
	public static function print_control(): void {
		if ( ! is_user_logged_in() || ! Capability::can_offer() ) {
			return;
		}

		echo wp_kses( self::markup(), self::CONTROL_HTML );

		self::register_assets();
		wp_print_styles( array( self::HANDLE ) );
		wp_print_scripts( array( self::HANDLE ) );
	}

	/** What {@see self::print_control()} lets through `wp_kses()`. */
	private const CONTROL_HTML = array(
		'div'    => array(
			'class'        => true,
			'data-gg-push' => true,
			'hidden'       => true,
		),
		'button' => array(
			'type'            => true,
			'class'           => true,
			'data-gg-push-go' => true,
		),
		'span'   => array(
			'class'             => true,
			'data-gg-push-done' => true,
			'hidden'            => true,
		),
	);

	private static function markup(): string {
		return '<div class="gg-push" data-gg-push hidden>'
			. '<button type="button" class="gg-push__go" data-gg-push-go>'
			. esc_html__( 'Get a nudge when someone writes to you', 'gather-grove-core' )
			. '</button>'
			. '<span class="gg-push__done" data-gg-push-done hidden>'
			. esc_html__( 'Notifications are on for this device.', 'gather-grove-core' )
			. '</span>'
			. '</div>';
	}

	private static function register_assets(): void {
		if ( ! wp_style_is( self::HANDLE, 'registered' ) ) {
			wp_register_style(
				self::HANDLE,
				Core::asset_url( 'assets/css/gg-push-subscribe.css' ),
				array(),
				Core::VERSION
			);
		}

		if ( wp_script_is( self::HANDLE, 'registered' ) ) {
			return;
		}

		wp_register_script(
			self::HANDLE,
			Core::asset_url( 'assets/js/gg-push-subscribe.js' ),
			array(),
			Core::VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		$config = array(
			'key'   => Keys::public_key(),
			'url'   => esc_url_raw( rest_url( 'gather-grove/core/v1/push/subscription' ) ),
			'nonce' => Nonce::for_output(),
		);

		wp_add_inline_script( self::HANDLE, 'window.ggPush = ' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}
}
