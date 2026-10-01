<?php
/**
 * Passwordless sign-in token engine.
 *
 * @package GatherGrove\Core
 */

declare(strict_types=1);

namespace GatherGrove\Core\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * The shared magic-link token engine (ADR 0013, `docs/magic-link-login-spec.md`).
 * Promoted from the gathergrove.io entry point (`gg-io-glue.php`) after it
 * proved out in production; the token math is Booking `ApprovalService`
 * lineage — `wp_hash()`-signed, `hash_equals()`-verified.
 *
 * This class owns exactly the pure parts: mint / verify / consume / throttle.
 * It renders nothing, mails nothing, creates no users, and never logs — a
 * token is a bearer credential, so consumers log OUTCOMES (status + user id),
 * never inputs. Everything with a product voice or a domain (REST routes,
 * rate limiting, email copy, provisioning, redirects, widget UI) lives in the
 * consuming plugin.
 *
 * Tokens are partitioned by `$context` (e.g. 'booking', 'gg-io') so a token
 * minted by one surface can never be consumed by another. Expiry is a signed
 * timestamp (stateless — no table). One-time use is a **durable, atomic**
 * consumed-marker: `consume()` writes it with `add_option()`, whose INSERT is
 * guarded by the `option_name` UNIQUE index, so a concurrent second consume
 * loses the race and — unlike a transient — the marker can never be dropped
 * early by an object-cache eviction (which would reopen the replay window).
 * Expired markers carry the token's own expiry as their value and are swept by
 * {@see self::purge_expired()}, run opportunistically on each consume. The
 * scanner-safety discipline — a GET must verify() only, and the
 * human's POST is what consume()s — is the CONSUMER'S obligation; see the
 * 2026-07-12 incident note in Booking's `BookingApprovalController`.
 *
 * ⚠️ Sibling name: `GatherGrove\Core\REST\Auth` answers "who may call this
 * route" (permission callbacks). THIS class answers "prove mailbox ownership
 * and start a session". They are unrelated.
 */
final class MagicLink {

	/**
	 * Default link lifetime in seconds (24 hours). Filterable per context via
	 * `gather_grove/auth/magic_link_ttl`.
	 */
	public const DEFAULT_TTL = 86400;

	/**
	 * Default per-email send-throttle window in seconds.
	 */
	public const DEFAULT_THROTTLE = 60;

	/**
	 * Option-name prefix for consumed-token markers. Durable (survives an
	 * object-cache eviction) and autoloaded=no (never on the per-request path).
	 */
	private const USED_PREFIX = 'gather_grove_ml_used_';

	/**
	 * Mint a token for an email address in a consumer context.
	 *
	 * Pure: no transient is written at mint time — an unclicked link leaves
	 * no state behind (the .io no-ghost-state rule). Callers embed the
	 * returned pair in the link and re-derive everything at verify time.
	 *
	 * @param string $email   The address the link authenticates. Normalised
	 *                        (trim + lowercase) before signing, so the link
	 *                        survives case-inconsistent re-entry.
	 * @param string $context Consumer partition, e.g. 'booking'.
	 * @return array{ts: int, token: string}
	 */
	public static function mint( string $email, string $context ): array {
		$ts = time();

		return array(
			'ts'    => $ts,
			'token' => self::hash( $email, $ts, $context ),
		);
	}

	/**
	 * Stateless validity check — no side effects, safe on a scanner GET.
	 *
	 * String states, not bools (the house shape for flows that land on a
	 * branching HTML page): 'valid' | 'expired' | 'used' | 'invalid'.
	 * 'invalid' covers malformed input and signature mismatch and is
	 * deliberately indistinguishable between the two.
	 *
	 * @param string $email   Address from the link.
	 * @param int    $ts      Mint timestamp from the link.
	 * @param string $token   Signature from the link.
	 * @param string $context Consumer partition the link must belong to.
	 * @return string 'valid' | 'expired' | 'used' | 'invalid'
	 */
	public static function verify( string $email, int $ts, string $token, string $context ): string {
		$status = self::verify_stateless( $email, $ts, $token, $context );
		if ( 'valid' !== $status ) {
			return $status;
		}

		if ( false !== get_option( self::used_key( $token ), false ) ) {
			return 'used';
		}

		return 'valid';
	}

	/**
	 * The signature + expiry half of verify(), with NO consumed-marker read —
	 * so consume() can run these checks and then let the atomic add_option()
	 * below be the single source of truth for one-time use (no read-then-write
	 * TOCTOU between the two).
	 *
	 * @return string 'valid' | 'expired' | 'invalid'
	 */
	private static function verify_stateless( string $email, int $ts, string $token, string $context ): string {
		if ( '' === trim( $email ) || $ts <= 0 || '' === $token || '' === $context ) {
			return 'invalid';
		}

		if ( ! hash_equals( self::hash( $email, $ts, $context ), $token ) ) {
			return 'invalid';
		}

		if ( ( time() - $ts ) >= self::ttl( $context ) ) {
			return 'expired';
		}

		return 'valid';
	}

	/**
	 * verify() + burn the consumed marker. Call this from the human's POST,
	 * never from a GET. Returns the same vocabulary as verify(); 'valid'
	 * means "was valid, is now consumed".
	 *
	 * @param string $email   Address from the link.
	 * @param int    $ts      Mint timestamp from the link.
	 * @param string $token   Signature from the link.
	 * @param string $context Consumer partition the link must belong to.
	 * @return string 'valid' | 'expired' | 'used' | 'invalid'
	 */
	public static function consume( string $email, int $ts, string $token, string $context ): string {
		$status = self::verify_stateless( $email, $ts, $token, $context );
		if ( 'valid' !== $status ) {
			return $status;
		}

		// Atomic, durable one-time-use. add_option() performs an INSERT guarded
		// by the option_name UNIQUE index, so a concurrent second consume loses
		// the race (add_option returns false) and an evicted object cache cannot
		// resurrect a used token — the row lives in the DB, not only in cache.
		// The value is the token's MINT time, not its expiry. verify() reads
		// the TTL filter live, so an expiry frozen here at consume time would
		// come apart from the signature check the moment a studio raised the
		// TTL: purge_expired() would drop the marker while the signature still
		// verified, and a used token could be replayed. purge_expired() applies
		// its own horizon to the mint time instead.
		// autoload=no keeps these off the per-request options load.
		if ( ! add_option( self::used_key( $token ), (string) $ts, '', false ) ) {
			return 'used';
		}

		self::purge_expired();

		return 'valid';
	}

	/**
	 * Delete consumed-token markers whose window has closed. Best-effort
	 * housekeeping run on each consume; needs a live $wpdb, so it no-ops in a
	 * WordPress-less context. Returns the number of rows removed.
	 *
	 * A marker holds the token's mint time and is kept for {@see purge_horizon()}
	 * — at least the longest TTL any context could be running on — so no
	 * marker is ever dropped while its signature could still verify. Markers
	 * written before 0.46.0 hold `ts + ttl` instead, which only makes them
	 * live a little longer; they are never purged early.
	 */
	public static function purge_expired(): int {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'query' ) ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST( option_value AS UNSIGNED ) < %d",
				$wpdb->esc_like( self::USED_PREFIX ) . '%',
				time() - self::purge_horizon()
			)
		);

		return (int) $deleted;
	}

	/**
	 * How long after minting a consumed-marker must survive: the longest TTL
	 * a token could be verified under. Purge cannot know which context a
	 * marker belongs to (the key is a hash), so it keeps every marker for the
	 * ceiling. Never below {@see DEFAULT_TTL}.
	 *
	 * @return int Seconds.
	 */
	public static function purge_horizon(): int {
		/**
		 * Filters the longest magic-link TTL in use on this site, for the
		 * consumed-marker sweep. A studio raising a context's TTL past a day
		 * via `gather_grove/auth/magic_link_ttl` must raise this to match.
		 *
		 * @param int $seconds Default: the larger of DEFAULT_TTL and the
		 *                     unscoped TTL filter result.
		 */
		$ceiling = (int) apply_filters( 'gather_grove/auth/magic_link_max_ttl', max( self::DEFAULT_TTL, self::ttl( '' ) ) );

		return max( self::DEFAULT_TTL, $ceiling );
	}

	/**
	 * Per-email send throttle. True = still inside the window, the caller
	 * must NOT send. A false return OPENS a new window (check-and-mark in
	 * one call), so ask only when genuinely about to send.
	 *
	 * @param string $email   Address about to be mailed.
	 * @param string $context Consumer partition (windows are per-surface).
	 * @param int    $window  Window length in seconds.
	 * @return bool
	 */
	public static function throttled( string $email, string $context, int $window = self::DEFAULT_THROTTLE ): bool {
		$key = 'gather_grove_ml_throttle_' . md5( $context . '|' . self::normalize( $email ) );

		if ( false !== get_transient( $key ) ) {
			return true;
		}

		set_transient( $key, 1, max( 1, $window ) );

		return false;
	}

	/**
	 * The signature. Binds address + mint time + consumer partition under the
	 * site's auth salt (`wp_hash`), so tokens are site-specific and rotate
	 * with the salts.
	 *
	 * @param string $email   Address (normalised here).
	 * @param int    $ts      Mint timestamp.
	 * @param string $context Consumer partition.
	 * @return string
	 */
	private static function hash( string $email, int $ts, string $context ): string {
		return wp_hash( self::normalize( $email ) . '|' . $ts . '|' . $context . '|magic_link' );
	}

	/**
	 * Link lifetime for a context.
	 *
	 * @param string $context Consumer partition.
	 * @return int Seconds; floor of 60 so a broken filter can't mint dead links.
	 */
	private static function ttl( string $context ): int {
		/**
		 * Filters the magic-link lifetime.
		 *
		 * @param int    $ttl     Lifetime in seconds (default DAY_IN_SECONDS).
		 * @param string $context The consumer partition, e.g. 'booking'.
		 */
		$ttl = (int) apply_filters( 'gather_grove/auth/magic_link_ttl', self::DEFAULT_TTL, $context );

		return max( 60, $ttl );
	}

	/**
	 * Consumed-marker option name for a token.
	 *
	 * @param string $token The signature (already context-bound, so the
	 *                      marker needs no separate partition).
	 * @return string
	 */
	private static function used_key( string $token ): string {
		return self::USED_PREFIX . md5( $token );
	}

	/**
	 * Canonical form of an address for signing/throttling.
	 *
	 * @param string $email Raw address.
	 * @return string
	 */
	private static function normalize( string $email ): string {
		return strtolower( trim( $email ) );
	}
}
