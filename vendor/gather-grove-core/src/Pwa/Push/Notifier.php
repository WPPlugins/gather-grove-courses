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
 * `pwa-tier-spec.md` §7.3 — the two kinds of push, and the rule about every
 * other one.
 *
 * ## 🔑 Push is a delivery arm of a surface that already exists
 *
 * Push does not invent notifications. It delivers one that a plugin has
 * already recorded somewhere a member can see it, to a device that is not
 * currently looking at the site. The plugin's own surface remains the source
 * of truth; this is a tap on the shoulder about it.
 *
 * Two things reach a lock screen:
 *
 * 1. **A person wrote to you.** A plugin that stores conversations registers
 *    the hook it fires through `register_conversation_source()` and answers,
 *    from the hook's arguments, who the message was for, who sent it and
 *    where tapping lands. Core composes the notification — the caller never
 *    supplies a title or a body.
 * 2. **The bell recorded one of `PUSHABLE`'s kinds** (P4).
 *
 * 🚨 **A name and a link. Never a message body.** A notification renders on a
 * lock screen — the least private surface a member owns, visible to anybody
 * holding the phone. The hooks that announce a stored message carry ids and
 * never the body, and push must not be the thing that undoes it. This is why
 * a conversation source answers *who* and *where*, never *what*.
 *
 * ## 🚨 Marketing never pushes
 *
 * Not as a setting, not behind a plan, not "just for announcements". A studio
 * that pushes a promotion to a member's lock screen at 9pm has spent trust
 * that belongs to that member's relationship with their teacher. This is
 * declined the way `A.3` declines leaderboards — there is no filter here that
 * would let a plugin add a category, and adding one is a product decision
 * rather than a code change. A conversation source adds a SOURCE of the one
 * existing category (somebody wrote to you), not a category.
 */
final class Notifier {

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
		add_action( self::HOOK_NOTIFIED, array( __CLASS__, 'on_bell' ), 10, 4 );
	}

	/**
	 * Register a hook that announces "one person wrote to another".
	 *
	 * ⚠ The hook carries ids only, so `$resolve` is the plugin answering what
	 * core cannot: core does not read another plugin's tables (ADR 0012
	 * Decision 2), and it does not need to — the plugin that stored the message
	 * knows who it was for.
	 *
	 * `$resolve` receives the hook's arguments and returns
	 * `array{recipient: int, sender: int, url?: string}`, or anything else to
	 * stay silent. 🔑 **Only those three keys are read.** A resolver that
	 * returns a `title` or a `body` is ignored on both: what a conversation
	 * push says is fixed below, so no caller can put a message — or a
	 * promotion — on a lock screen through this door.
	 *
	 * @param string   $hook          The action the plugin fires after storing a message.
	 * @param callable $resolve       Maps the hook's arguments to recipient / sender / url.
	 * @param int      $accepted_args How many of the hook's arguments `$resolve` takes.
	 */
	public static function register_conversation_source( string $hook, callable $resolve, int $accepted_args = 1 ): void {
		add_action(
			$hook,
			static function ( ...$args ) use ( $resolve ): void {
				$who = $resolve( ...$args );
				if ( ! is_array( $who ) ) {
					return;
				}

				self::conversation_message(
					(int) ( $who['recipient'] ?? 0 ),
					(int) ( $who['sender'] ?? 0 ),
					isset( $who['url'] ) ? (string) $who['url'] : null
				);
			},
			10,
			max( 1, $accepted_args )
		);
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
	 * ⚠ **No message kind reaches this.** Messages left the bell entirely —
	 * they push through `register_conversation_source()` — so there is no path
	 * by which one message could arrive twice.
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
	 * Somebody wrote to a member. One shape for every conversation source,
	 * because a member does not experience them as different kinds of thing.
	 *
	 * @param int         $recipient Who the message was for.
	 * @param int         $sender    Who wrote it.
	 * @param string|null $url       Where tapping lands; null = the home page.
	 */
	public static function conversation_message( int $recipient, int $sender, ?string $url = null ): void {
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
				'url'   => null !== $url ? $url : home_url( '/' ),
				// One notification per sender, replaced rather than stacked:
				// five messages from one person is one thing to look at.
				'tag'   => 'gg-message-' . $sender,
			)
		);
	}
}
