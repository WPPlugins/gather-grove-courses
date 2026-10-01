<?php
/**
 * LastActivity — "when did this Member last do anything, anywhere in the suite?"
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Activity;

defined( 'ABSPATH' ) || exit;

/**
 * Materializes the most recent `gather_grove/activity` event per Member so
 * lifecycle and segment queries do not have to scan the stream.
 *
 * `data-model.md` §2.1 reserves this as `wp_gg_members.last_activity_at`, and
 * describes it as *"a denormalized convenience column, not a source of truth —
 * the `gather_grove/activity` stream is."* Both halves of that sentence drive
 * the design here.
 *
 * 🚨 **`wp_gg_members` does not exist.** It is reserved in `data-model.md` and
 * referenced across the suite as "when `wp_gg_members` lands", but no plugin
 * creates it — the de facto Member is a WP user, and Booking's `gg_clients` row
 * hangs off that. So the column has nowhere to live yet, and minting the whole
 * Member table to hold one nullable DATETIME would front-run an extraction
 * `data-model.md` §6.1 explicitly defers to post-2.0.
 *
 * Storage is therefore **user meta**, behind the reader below. Every property
 * the lifecycle layer needs survives that choice: it is per-Member, it is
 * materialized continuously, and it is queryable in one `meta_query` for the
 * "nobody has seen this person in N days" segment. When the table lands, the
 * storage moves behind {@see get()} and {@see record()} and no caller changes —
 * which is the point of there being a reader at all.
 *
 * 🔑 **Core owns this, not Booking**, even though `data-model.md` says "written
 * by the same emitter that fires activity events". Booking's emitter only sees
 * Booking's events. A member who stopped booking classes but is completing
 * course lessons and posting in the community every day has *not* lapsed, and a
 * Booking-maintained column would say they had — the exact false positive the
 * lapsing-member automation must not produce. Listening to the shared bus is
 * the only place that sees the whole person.
 *
 * ⚠ Advances **monotonically**. A backfill or an import replaying old events
 * must never rewind a Member's recency, so an older timestamp is dropped.
 */
final class LastActivity {

	/**
	 * User-meta key. Underscore-prefixed so it stays out of the profile
	 * screen's custom-fields UI: this is derived data, not something anyone
	 * should hand-edit.
	 */
	public const META_KEY = '_gg_last_activity_at';

	/**
	 * Priority 100 — deliberately behind the feed denormalizers. Nothing reads
	 * this synchronously during the request that writes it, so it yields to
	 * consumers that do.
	 */
	private const PRIORITY = 100;

	/**
	 * Whether hooks are attached. Guards the double-boot that vendored,
	 * arbitrated copies make easy to cause.
	 *
	 * @var bool
	 */
	private static $hooked = false;

	/**
	 * Idempotent.
	 */
	public static function register_hooks(): void {
		if ( self::$hooked || ! function_exists( 'add_action' ) ) {
			return;
		}
		self::$hooked = true;

		add_action( 'gather_grove/activity', array( self::class, 'record' ), self::PRIORITY, 1 );
	}

	/**
	 * Stamps a Member's recency from an activity payload.
	 *
	 * Fire-and-forget, per `activity-events.md` §1: a malformed payload is
	 * dropped silently rather than thrown, because the originating booking or
	 * enrolment must never roll back over a denormalization write.
	 *
	 * @param mixed $payload The `gather_grove/activity` payload.
	 */
	public static function record( $payload ): void {
		if ( ! is_array( $payload ) ) {
			return;
		}

		$member_id = isset( $payload['member_id'] ) ? (int) $payload['member_id'] : 0;
		if ( $member_id <= 0 ) {
			return;
		}

		if ( ! self::stamps_recency( $payload ) ) {
			return;
		}

		$stamp = self::to_utc_datetime( $payload['occurred_at'] ?? null );
		if ( '' === $stamp ) {
			return;
		}

		// Monotonic: string comparison is correct here precisely because the
		// stored shape is zero-padded `Y-m-d H:i:s`, where lexical order IS
		// chronological order. That is a reason to keep the shape, not an
		// accident of it.
		$current = self::get( $member_id );
		if ( null !== $current && $stamp <= $current ) {
			return;
		}

		update_user_meta( $member_id, self::META_KEY, $stamp );
	}

	/**
	 * Whether this event is something the Member DID, rather than something
	 * that happened to their address.
	 *
	 * ## 🚨 Not every event on the stream is a sign of life
	 *
	 * Pulse 0.60.0 put email engagement on the bus — `pulse.email_opened`,
	 * `pulse.email_bounced`, `pulse.email_unsubscribed` — so that a member's
	 * timeline can say *"opened the September newsletter"* and an automation
	 * can wait for a click. An **open** is fired by Apple Mail Privacy
	 * Protection prefetching a pixel on a phone in a drawer; a **bounce** is a
	 * mailbox that no longer exists. Stamping recency on either would mark a
	 * lapsed member active and hide them from the exact win-back the stamp
	 * exists to feed.
	 *
	 * 🔑 The emitter says so in the payload — `context.passive = true` — so no
	 * consumer has to keep a list of which kinds are inert, and a kind added
	 * tomorrow is handled the day it is added. A **click** is a human act on a
	 * link and does count, so the emitter leaves it off.
	 *
	 * The filter is the override for a site that disagrees in either
	 * direction. Default `true` for anything that does not declare itself.
	 *
	 * @param array<string, mixed> $payload The `gather_grove/activity` payload.
	 */
	private static function stamps_recency( array $payload ): bool {
		$passive = isset( $payload['context'] ) && is_array( $payload['context'] ) && ! empty( $payload['context']['passive'] );

		if ( ! function_exists( 'apply_filters' ) ) {
			return ! $passive;
		}

		/**
		 * Filters whether an activity event advances the Member's recency.
		 *
		 * @since 0.61.0
		 *
		 * @param bool  $stamps  Whether to stamp. False when the payload
		 *                       carries `context.passive`.
		 * @param array $payload The activity payload.
		 */
		return (bool) apply_filters( 'gather_grove/activity/stamps_recency', ! $passive, $payload );
	}

	/**
	 * The Member's most recent activity as a UTC `Y-m-d H:i:s` string, or null
	 * when nothing has ever been recorded.
	 *
	 * ⚠ null means **"no recorded activity yet", never "unknown"** — the
	 * distinction `data-model.md` §2.1 is explicit about. A caller building a
	 * lapsed-member segment must decide deliberately whether a Member who has
	 * never done anything belongs in it; they are not simply "old".
	 */
	public static function get( int $member_id ): ?string {
		if ( $member_id <= 0 || ! function_exists( 'get_user_meta' ) ) {
			return null;
		}

		$value = get_user_meta( $member_id, self::META_KEY, true );

		return is_string( $value ) && '' !== $value ? $value : null;
	}

	/**
	 * Normalizes an activity `occurred_at` to a UTC `Y-m-d H:i:s` string.
	 *
	 * The stream carries ISO 8601 with an offset (`gmdate('c')`), while
	 * `data-model.md` types the destination as DATETIME. Converting at the
	 * boundary means the value is already the column's shape on the day the
	 * column exists, so that migration is a copy and not a reformat.
	 *
	 * @param mixed $occurred_at Raw payload value.
	 * @return string Empty string when unparseable.
	 */
	private static function to_utc_datetime( $occurred_at ): string {
		if ( ! is_string( $occurred_at ) || '' === $occurred_at ) {
			return '';
		}

		try {
			$dt = new \DateTimeImmutable( $occurred_at );
		} catch ( \Exception $e ) {
			return '';
		}

		return $dt->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Test seam — forget that hooks were attached.
	 */
	public static function reset(): void {
		self::$hooked = false;
	}
}
