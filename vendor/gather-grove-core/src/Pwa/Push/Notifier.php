<?php
/**
 * What is actually worth waking a phone for.
 *
 * @package GatherGrove\Core\Pwa\Push
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Pwa\Push;

defined( 'ABSPATH' ) || exit;

/**
 * `pwa-tier-spec.md` §7.3 — the one category push starts with, and the rule
 * about every other one.
 *
 * ## 🔑 Push is a delivery arm of the envelope, not a fourth unread model
 *
 * DM slice M2a settled *"one category, one surface, never both"* when the
 * message pings moved from the bell to the envelope. Push does not reopen
 * that: it delivers **the notification the envelope already owns** to a device
 * that is not currently looking at the site. The envelope remains the source
 * of truth; this is a tap on the shoulder about it.
 *
 * So the trigger is Communities' own domain hook, and the shape of what it
 * carries is fixed here rather than at each call site:
 *
 * 🚨 **A name and a link. Never a message body.** A notification renders on a
 * lock screen — the least private surface a member owns, visible to anybody
 * holding the phone. `HOOK_DM_SENT` has carried ids and never the body since
 * M1 for exactly this reason, and push must not be the thing that undoes it.
 *
 * ## 🚨 Marketing never pushes
 *
 * Not as a setting, not behind a plan, not "just for announcements". A studio
 * that pushes a promotion to a member's lock screen at 9pm has spent trust
 * that belongs to that member's relationship with their teacher. This is
 * declined the way `A.3` declines leaderboards — there is no filter here that
 * would let a plugin add a category, and adding one is a product decision
 * rather than a code change.
 */
final class Notifier {

	/** Communities' member-DM hook (ids only — the body never travels). */
	private const HOOK_MEMBER_DM = 'gather_grove/communities/member_dm_message';

	/** Communities' instructor-thread hook. */
	private const HOOK_INSTRUCTOR = 'gather_grove/communities/instructor_thread_message';

	/** Booking's bell, announcing that it recorded something (P4). */
	private const HOOK_NOTIFIED = 'gather_grove/booking/notified';

	/**
	 * The bell kinds that earn a lock screen. **Everything else is bell-only.**
	 *
	 * 🚨 **A closed list, and it must stay closed.** There is no filter here,
	 * because the moment a plugin can add a kind, a studio can be sold a
	 * "notify your members about…" feature and the lock screen becomes
	 * inventory. Adding a kind is a product decision made in a diff somebody
	 * reads, which is exactly the friction this list is for.
	 *
	 * ✅ **`session.reminder` joined the list once it existed.** When P4 shipped
	 * it was named in the spec and sent by nothing, so it was left out rather
	 * than pretended at — a kind nobody sends is a feature that quietly does
	 * nothing. Booking 1.126.0 built it (a five-minutely sweep with a
	 * per-studio lead time), and it is exactly what this tier was for: the
	 * reason a member installs a studio's app is to be told their class is
	 * about to start.
	 *
	 * 🔑 It inherits exactly-once for free. Booking's sweep keeps no state,
	 * relying on the bell's dedupe key — and the bell announces only after a
	 * successful insert, so a cron that fires twice buzzes nobody twice.
	 *
	 * What is here:
	 *
	 * - `space.mentioned` — somebody said your name in a room. Person to
	 *   person, time-sensitive, and the same shape as a message.
	 * - `session.reminder` — the class you booked starts shortly. Not a person,
	 *   but the most time-sensitive thing a studio ever has to say, and useless
	 *   an hour late.
	 *
	 * What is deliberately NOT here, and why:
	 *
	 * - `client.birthday`, `client.milestone` — lovely, and not worth a buzz.
	 *   A celebration that interrupts is not a celebration.
	 * - `membership.payment_failed`, `grace_ending`, `grace_expired` — genuinely
	 *   actionable, and ⚠ **billing on a lock screen is somebody's finances in
	 *   front of whoever is holding the phone.** The bell and the email are the
	 *   right places. Revisit deliberately if a studio asks, never by default.
	 * - `membership.rate_changed`, `payment_cured` — informational.
	 *
	 * @var list<string>
	 */
	private const PUSHABLE = array( 'space.mentioned', 'session.reminder' );

	/**
	 * Static payload — never instantiated.
	 */
	private function __construct() {
	}

	public static function register_hooks(): void {
		add_action( self::HOOK_MEMBER_DM, array( __CLASS__, 'on_member_dm' ), 10, 3 );
		add_action( self::HOOK_INSTRUCTOR, array( __CLASS__, 'on_instructor_message' ), 10, 2 );
		add_action( self::HOOK_NOTIFIED, array( __CLASS__, 'on_bell' ), 10, 4 );
	}

	/**
	 * The bell recorded something (P4).
	 *
	 * 🔑 **The dedupe is inherited, not reimplemented.** Booking fires this
	 * only after a successful insert, and every dedupe path returns before it —
	 * so a retried job that produced no new bell row produces no second buzz
	 * here either. That property is the whole reason this rides the bell rather
	 * than the events that feed it.
	 *
	 * ⚠ **No message kind reaches this.** M2a removed `channel.message` from
	 * the bell entirely — messages push through the two hooks above — so there
	 * is no path by which a DM could arrive twice.
	 *
	 * @param mixed $recipient
	 * @param mixed $kind
	 * @param mixed $title
	 * @param mixed $args
	 */
	public static function on_bell( $recipient, $kind = '', $title = '', $args = array() ): void {
		$recipient = (int) $recipient;
		$kind      = (string) $kind;
		$args      = is_array( $args ) ? $args : array();

		if ( $recipient <= 0 || ! in_array( $kind, self::PUSHABLE, true ) ) {
			return;
		}

		Sender::queue(
			$recipient,
			array(
				'title' => (string) $title,
				// ⚠ Empty even here, where the bell HAS a body: the bell's body
				// is the thing somebody wrote, and a lock screen is not where
				// it belongs. The title already says what happened.
				'body'  => '',
				'url'   => (string) ( $args['url'] ?? home_url( '/' ) ),
				// One per kind, replaced rather than stacked.
				'tag'   => 'gg-' . str_replace( '.', '-', $kind ),
			)
		);
	}

	/**
	 * A member↔member DM was stored.
	 *
	 * ⚠ The hook carries ids only, so the recipient is resolved through a
	 * filter Communities answers — core does not read another plugin's tables
	 * (ADR 0012 Decision 2), and it does not need to: the plugin that stored
	 * the message knows who it was for.
	 *
	 * @param mixed $thread_id
	 * @param mixed $message_id
	 * @param mixed $sender_id
	 */
	public static function on_member_dm( $thread_id, $message_id = 0, $sender_id = 0 ): void {
		$recipient = (int) apply_filters( 'gather_grove/push/dm_recipient', 0, (int) $thread_id, (int) $sender_id );

		self::notify_about_message( $recipient, (int) $sender_id );
	}

	/**
	 * @param mixed $thread_id
	 * @param mixed $message_id
	 */
	public static function on_instructor_message( $thread_id, $message_id = 0 ): void {
		$recipient = (int) apply_filters( 'gather_grove/push/thread_recipient', 0, (int) $thread_id );
		$sender    = (int) apply_filters( 'gather_grove/push/thread_sender', 0, (int) $thread_id );

		self::notify_about_message( $recipient, $sender );
	}

	/**
	 * One shape for both, because a member does not experience them as two
	 * kinds of thing.
	 */
	private static function notify_about_message( int $recipient, int $sender ): void {
		if ( $recipient <= 0 || $recipient === $sender ) {
			return;
		}

		$user = $sender > 0 ? get_userdata( $sender ) : false;
		$name = false !== $user ? (string) $user->display_name : __( 'Someone', 'gather-grove-core' );

		Sender::queue(
			$recipient,
			array(
				/* translators: %s: the sender's display name. */
				'title' => sprintf( __( '%s sent you a message', 'gather-grove-core' ), $name ),
				// ⚠ Deliberately empty. The body would be the message, and a
				// message does not belong on a lock screen.
				'body'  => '',
				'url'   => (string) apply_filters( 'gather_grove/push/messages_url', home_url( '/' ) ),
				// One notification per sender, replaced rather than stacked:
				// five messages from one person is one thing to look at.
				'tag'   => 'gg-message-' . $sender,
			)
		);
	}
}
