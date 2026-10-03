<?php
/**
 * Posting a push, and knowing when a device has gone.
 *
 * @package GatherGrove\Core\Pwa\Push
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Pwa\Push;

use GatherGrove\Core\Async\JobRunner;

defined( 'ABSPATH' ) || exit;

/**
 * `pwa-tier-spec.md` §7 — the send path.
 *
 * ## 🔑 Queued, never sent inline
 *
 * A member with four devices means four HTTPS round trips to Google, and
 * doing that inside the request that stores a message makes sending it as slow
 * as the slowest push service. The domain hook enqueues; Action Scheduler
 * sends. ⚠ It also means a push failure can never fail the message — the
 * message is already stored by the time anything here runs.
 *
 * ## 🚨 The payload carries a NAME, never a message
 *
 * *"Ada sent you a message"* and a URL. Not the body — the same rule the
 * hooks that announce a message follow, and it matters more here: a
 * notification renders on a lock screen, which is the least private surface a
 * member owns.
 */
final class Sender {

	public const HOOK_SEND = 'gg_core_push_send';

	/** Action Scheduler group. Shared with the suite's other jobs. */
	public const GROUP = 'gg_communities';

	/** How long a push service should hold an undelivered message. */
	private const TTL = 12 * HOUR_IN_SECONDS;

	/**
	 * Static payload — never instantiated.
	 */
	private function __construct() {
	}

	public static function register_hooks(): void {
		add_action( self::HOOK_SEND, array( __CLASS__, 'run' ), 10, 2 );
	}

	/**
	 * Queue a notification for one member.
	 *
	 * @param array{title: string, body?: string, url?: string, tag?: string} $notification
	 */
	public static function queue( int $user_id, array $notification ): void {
		if ( $user_id <= 0 || ! Capability::can_send() || ! Subscriptions::has_any( $user_id ) ) {
			return;
		}

		// 🚨 Branch on the SCHEDULER, not on JobRunner: the facade is always
		// loadable (it is vendored with this file) and enqueue() silently
		// no-ops without Action Scheduler, so the old class_exists() guard
		// could never reach the fallback and a push on a site without AS was
		// simply dropped.
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			JobRunner::enqueue( self::HOOK_SEND, array( $user_id, $notification ), self::GROUP );
			return;
		}

		// No scheduler (an unusual install, or a CLI context): send now rather
		// than drop it. Slower, still correct.
		self::run( $user_id, $notification );
	}

	/**
	 * @param mixed $user_id
	 * @param mixed $notification
	 */
	public static function run( $user_id, $notification = array() ): void {
		$user_id      = (int) $user_id;
		$notification = is_array( $notification ) ? $notification : array();

		if ( $user_id <= 0 || ! Capability::can_send() ) {
			return;
		}

		$body = (string) wp_json_encode(
			array(
				'title' => (string) ( $notification['title'] ?? '' ),
				// ⚠ A short line of CONTEXT, never the message. See the class
				// docblock — this renders on a lock screen.
				'body'  => (string) ( $notification['body'] ?? '' ),
				'url'   => (string) ( $notification['url'] ?? '' ),
				// The tag collapses repeats: five messages from one person is
				// one notification, not five buzzes.
				'tag'   => (string) ( $notification['tag'] ?? 'gg-message' ),
			)
		);

		$subject = self::subject();

		foreach ( Subscriptions::for_member( $user_id ) as $subscription ) {
			self::deliver( $user_id, $subscription, $body, $subject );
		}
	}

	/**
	 * @param array{endpoint: string, p256dh: string, auth: string} $subscription
	 */
	private static function deliver( int $user_id, array $subscription, string $body, string $subject ): void {
		$endpoint = (string) $subscription['endpoint'];

		// 🚨 Re-checked at delivery, not only at subscribe: this is the site
		// making an outbound request carrying a JWT for that origin, and a row
		// stored before the allowlist existed must not get to use it.
		if ( ! Subscriptions::endpoint_allowed( $endpoint ) ) {
			Subscriptions::forget( $user_id, $endpoint );
			return;
		}

		$encrypted = Payload::encrypt( $body, (string) $subscription['p256dh'], (string) $subscription['auth'] );
		if ( '' === $encrypted ) {
			return;
		}

		$authorization = Keys::authorization( $endpoint, $subject );
		if ( '' === $authorization ) {
			return;
		}

		// wp_safe_remote_post: a redirect from the push service may not land
		// on a private or loopback address either.
		$response = wp_safe_remote_post(
			$endpoint,
			array(
				'timeout'  => 10,
				'blocking' => true,
				'headers'  => array(
					'Content-Type'     => 'application/octet-stream',
					'Content-Encoding' => 'aes128gcm',
					'TTL'              => (string) self::TTL,
					// `normal` rather than `high`: a message is worth waking a
					// screen for, not worth overriding a member's battery saver.
					'Urgency'          => 'normal',
					'Authorization'    => $authorization,
				),
				'body'     => $encrypted,
			)
		);

		if ( is_wp_error( $response ) ) {
			return;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		// 🔑 404/410 is the ONLY way a dead subscription is ever discovered —
		// browsers do not tell a site when somebody clears their data or
		// uninstalls the app. Pruning here is what stops a studio's meta filling
		// with endpoints that will never answer again.
		if ( 404 === $code || 410 === $code ) {
			Subscriptions::forget( $user_id, $endpoint );
		}
	}

	/**
	 * The `sub` claim: who to contact about this site's pushes.
	 *
	 * RFC 8292 wants a `mailto:` or `https:` a push service operator could use
	 * if a site started misbehaving. The admin email is the honest answer.
	 */
	private static function subject(): string {
		$email = (string) get_option( 'admin_email', '' );

		return '' !== $email && is_email( $email ) ? 'mailto:' . $email : home_url( '/' );
	}
}
