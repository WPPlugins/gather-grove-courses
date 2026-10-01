<?php
/**
 * The one time a member is asked about notifications.
 *
 * @package GatherGrove\Core\Pwa\Push
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Pwa\Push;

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

	/**
	 * The control, or '' when there is nothing to offer.
	 *
	 * ⚠ Renders for a signed-in member on a host that can actually send
	 * ({@see Capability::can_offer()}) — **no subscribe UI at all rather than a
	 * button that fails**, because a member who turns notifications on and
	 * never receives one has been told a lie by the interface and will not try
	 * again.
	 */
	public static function control_html(): string {
		if ( ! is_user_logged_in() || ! Capability::can_offer() ) {
			return '';
		}

		$config = array(
			'key'   => Keys::public_key(),
			'url'   => rest_url( 'gather-grove/core/v1/push/subscription' ),
			'nonce' => Nonce::for_output(),
		);

		return '<div class="gg-push" data-gg-push hidden>'
			. '<button type="button" class="gg-push__go" data-gg-push-go>'
			. esc_html__( 'Get a nudge when someone writes to you', 'gather-grove-core' )
			. '</button>'
			. '<span class="gg-push__done" data-gg-push-done hidden>'
			. esc_html__( 'Notifications are on for this device.', 'gather-grove-core' )
			. '</span>'
			. '</div>'
			. '<script>window.ggPush = ' . wp_json_encode( $config ) . ';</script>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_json_encode output for a script context.
			. self::script()
			. self::styles();
	}

	/**
	 * ⚠ Inline for the same reason the rest of the shell's behaviour is: this
	 * renders on standalone documents that load no enqueued assets.
	 */
	private static function script(): string {
		return '<script>(function(){'
			. 'var box=document.querySelector("[data-gg-push]");'
			. 'if(!box||!window.ggPush)return;'
			// No service worker, no push. And on iOS in a browser tab
			// `Notification` does not exist at all — the app must be installed
			// first, which is what P1's prompt is for.
			. 'if(!("serviceWorker" in navigator)||!("PushManager" in window)||!("Notification" in window))return;'
			// 🚨 A refusal is permanent. Nothing renders, ever again.
			. 'if("denied"===Notification.permission)return;'
			. 'var go=box.querySelector("[data-gg-push-go]"),done=box.querySelector("[data-gg-push-done]");'
			. 'var b64=function(s){var p="=".repeat((4-s.length%4)%4);var r=(s+p).replace(/-/g,"+").replace(/_/g,"/");'
			. 'var raw=window.atob(r);var out=new Uint8Array(raw.length);'
			. 'for(var i=0;i<raw.length;i++){out[i]=raw.charCodeAt(i);}return out;};'
			. 'var show=function(subscribed){box.hidden=false;if(go)go.hidden=subscribed;if(done)done.hidden=!subscribed;};'
			. 'navigator.serviceWorker.ready.then(function(reg){'
			. 'return reg.pushManager.getSubscription().then(function(existing){'
			. 'show(!!existing);'
			. 'if(!go)return;'
			. 'go.addEventListener("click",function(){'
			// The permission prompt MUST come from a gesture — this click.
			. 'go.disabled=true;'
			. 'reg.pushManager.subscribe({userVisibleOnly:true,applicationServerKey:b64(window.ggPush.key)})'
			. '.then(function(sub){var j=sub.toJSON();'
			. 'return fetch(window.ggPush.url,{method:"POST",credentials:"same-origin",'
			. 'headers:{"Content-Type":"application/json","X-WP-Nonce":window.ggPush.nonce},'
			. 'body:JSON.stringify({endpoint:sub.endpoint,p256dh:j.keys.p256dh,auth:j.keys.auth})});})'
			. '.then(function(){show(true);})'
			. '.catch(function(){go.disabled=false;});'
			. '});});})' 
			. '.catch(function(){});'
			. '})();</script>';
	}

	private static function styles(): string {
		return '<style>'
			. '.gg-push{margin:.75rem 0;font-size:.9rem;}'
			. '.gg-push[hidden]{display:none;}'
			. '.gg-push__go{border:0;border-radius:999px;padding:.45rem 1rem;font:inherit;font-weight:600;cursor:pointer;'
			. 'background:var(--gg-color-primary-soft,#EEF4EC);color:var(--gg-color-primary,#254032);}'
			. '.gg-push__go[disabled]{opacity:.6;cursor:default;}'
			. '.gg-push__done{color:var(--gg-color-text-muted,#6b675f);}'
			. '</style>';
	}
}
