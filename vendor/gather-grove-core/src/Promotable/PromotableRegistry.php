<?php
/**
 * The Promotable registry — "Promote this", suite-wide.
 *
 * @package GatherGrove\Core\Promotable
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Promotable;

use GatherGrove\Core\Messages\MessageRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * Where an OWNER of promotable things meets the PROMOTER that promotes them.
 *
 *   - **Owners** (Booking: classes) register a {@see Promotable} provider per
 *     item type inside the lazy {@see HOOK_REGISTER} action, and call
 *     {@see changed()} whenever an item's dates, price, status or seats move.
 *   - **The promoter** (Pulse) announces itself with {@see set_promoter()},
 *     reads facts through {@see item()} / {@see get()}, and ANSWERS the
 *     owner's questions through filters: may this person promote
 *     ({@see can_promote()}), where does "Promote this" go
 *     ({@see promote_url()}), what promotion is running on this item
 *     ({@see promotion_for()} / {@see promotions_for()}).
 *
 * Without a promoter every answer is the safe empty one (false / null / []),
 * so an owner renders nothing extra. Neither side reads the other's tables.
 *
 * **Registration timing.** {@see HOOK_REGISTER} fires ONCE, lazily, on the
 * first provider read ({@see get()} / {@see all()} / {@see item()}); the flag
 * is set before firing, so a read inside the hook does not re-enter it.
 * register() calls made directly or after the hook fired still append.
 *
 * **Ownership.** Types are `<plugin>.<noun>` ({@see MessageRegistry::KEY_PATTERN});
 * the first provider registered for a type owns it, a later one is ignored.
 * A malformed type is ignored with `_doing_it_wrong()`, never a fatal.
 *
 * See `docs/bundle-handshakes.md` §2.17.
 */
final class PromotableRegistry {

	/** Action: fired once, lazily, on the first provider read. Owners call register() inside it. */
	public const HOOK_REGISTER = 'gather_grove/promotable/register';

	/** Action: `( string $type, int $id )` — the owner says an item's dates/price/status/seats changed. */
	public const ACTION_CHANGED = 'gather_grove/promotable/changed';

	/** Filter: `( ?array $promotion, string $type, int $id )` — latest non-ended promotion of any occurrence. */
	public const FILTER_PROMOTION = 'gather_grove/promotable/promotion';

	/** Filter: `( array $map, string $type, int[] $ids )` — the batch form, id => promotion. */
	public const FILTER_PROMOTIONS = 'gather_grove/promotable/promotions';

	/** Filter: `( ?string $url, string $type, int $id )` — where "Promote this" goes. */
	public const FILTER_PROMOTE_URL = 'gather_grove/promotable/promote_url';

	/** Filter: `( bool $can, int $user_id )` — may this user promote? Default false. */
	public const FILTER_CAN_PROMOTE = 'gather_grove/promotable/can_promote';

	/** The shape a promoter slug must have. */
	private const PROMOTER_PATTERN = '/^[a-z0-9_-]+$/';

	/**
	 * Providers keyed by type, in registration order.
	 *
	 * @var array<string, Promotable>
	 */
	private static array $providers = array();

	/**
	 * Whether HOOK_REGISTER has fired (set BEFORE firing).
	 *
	 * @var bool
	 */
	private static bool $fired = false;

	/**
	 * The active promoter's plugin slug, or null.
	 *
	 * @var string|null
	 */
	private static ?string $promoter = null;

	private function __construct() {
	}

	/**
	 * Register the provider for its type. The first provider of a type owns
	 * it; a later one is ignored. A malformed type (or a provider whose
	 * `type()` throws) is ignored with a `_doing_it_wrong()` notice.
	 *
	 * @param Promotable $provider The owner's provider.
	 */
	public static function register( Promotable $provider ): void {
		try {
			$type = $provider->type();
		} catch ( \Throwable $e ) {
			self::wrong( __METHOD__, 'A Promotable provider\'s type() threw; it was not registered.' );
			return;
		}
		if ( 1 !== preg_match( MessageRegistry::KEY_PATTERN, $type ) ) {
			self::wrong( __METHOD__, sprintf( 'Promotable type "%s" must look like "<plugin>.<noun>" (lowercase).', $type ) );
			return;
		}
		if ( isset( self::$providers[ $type ] ) ) {
			return;
		}
		self::$providers[ $type ] = $provider;
	}

	/**
	 * The provider for `$type`, or null.
	 *
	 * @param string $type Item type, e.g. 'booking.class'.
	 */
	public static function get( string $type ): ?Promotable {
		self::maybe_fire();
		return self::$providers[ $type ] ?? null;
	}

	/**
	 * Every provider, keyed by type, in registration order.
	 *
	 * @return array<string, Promotable>
	 */
	public static function all(): array {
		self::maybe_fire();
		return self::$providers;
	}

	/**
	 * One item's facts via its provider. Null for an unknown type, an item
	 * the provider does not know (including a recurring item asked for
	 * without an occurrence — the provider's call), or a provider that throws.
	 *
	 * @param string      $type       Item type.
	 * @param int         $id         Item id.
	 * @param string|null $occurrence Occurrence key (recurring items).
	 */
	public static function item( string $type, int $id, ?string $occurrence = null ): ?PromotableItem {
		$provider = self::get( $type );
		if ( null === $provider ) {
			return null;
		}
		try {
			$item = $provider->get( $id, $occurrence );
		} catch ( \Throwable $e ) {
			return null;
		}
		return $item instanceof PromotableItem ? $item : null;
	}

	/**
	 * The provider's {@see PromotableResults} side, or null when the type is
	 * unknown, the provider does not implement it (an owner on core 0.67), or
	 * reading it throws. core 0.68.0.
	 *
	 * The returned object is the provider itself; a caller that reads
	 * registrations directly must guard its own call. {@see registrations()}
	 * does that and sanitises the rows.
	 *
	 * @param string $type Item type.
	 */
	public static function results( string $type ): ?PromotableResults {
		try {
			$provider = self::get( $type );
		} catch ( \Throwable $e ) {
			return null;
		}
		return $provider instanceof PromotableResults ? $provider : null;
	}

	/**
	 * One page of an item's registrations via {@see PromotableResults}, rows
	 * sanitised to the documented shape. Null — NOT `[]` — when the provider
	 * has no results side or throws, so a caller can tell "could not read"
	 * from "nobody registered" and never marks every earlier row gone on an
	 * error. core 0.68.0.
	 *
	 * Sanitising: a row without a non-empty string `ref` is dropped; an
	 * unknown `status` reads as `cancelled` (never counted); an unknown
	 * `paid_with` reads as `money`; `seats` and `amount_cents` are ints ≥ 0;
	 * `user_ids` positive, deduped ints; `discount_id` a positive int or null.
	 *
	 * @param string      $type       Item type.
	 * @param int         $id         Item id.
	 * @param string|null $occurrence Occurrence key (recurring items).
	 * @param string      $since      UTC `Y-m-d H:i:s`.
	 * @param int         $limit      Page size (1..5000).
	 * @param string      $after_ref  Keyset cursor: the last `ref` of the previous page.
	 * @return list<array{ref:string, registered_at:string, status:string, seats:int, user_ids:list<int>, email:string, name:string, amount_cents:int, currency:string, paid_with:string, discount_id:?int}>|null
	 */
	public static function registrations( string $type, int $id, ?string $occurrence, string $since, int $limit = 500, string $after_ref = '' ): ?array {
		$results = self::results( $type );
		if ( null === $results ) {
			return null;
		}
		$limit = max( 1, min( 5000, $limit ) );
		try {
			$rows = $results->registrations( $id, $occurrence, $since, $limit, $after_ref );
		} catch ( \Throwable $e ) {
			return null;
		}
		$out = array();
		foreach ( $rows as $row ) {
			$clean = is_array( $row ) ? self::sanitize_registration( $row ) : null;
			if ( null !== $clean ) {
				$out[] = $clean;
			}
		}
		return $out;
	}

	/**
	 * The provider's {@see PromotableDiscountUpdates} side (the object its
	 * `discounts()` returns), or null when the type is unknown, it has no
	 * discount system, that object does not implement updates (an owner on
	 * core 0.67), or reading it throws. core 0.68.0.
	 *
	 * @param string $type Item type.
	 */
	public static function discount_updates( string $type ): ?PromotableDiscountUpdates {
		try {
			$provider = self::get( $type );
			if ( null === $provider ) {
				return null;
			}
			$discounts = $provider->discounts();
		} catch ( \Throwable $e ) {
			return null;
		}
		return $discounts instanceof PromotableDiscountUpdates ? $discounts : null;
	}

	/**
	 * The promoter announces itself (Pulse calls `set_promoter( 'pulse' )`
	 * once its promotion page exists). The last call wins; a malformed slug
	 * is ignored with `_doing_it_wrong()`.
	 *
	 * @param string $plugin Promoter's plugin slug.
	 */
	public static function set_promoter( string $plugin ): void {
		$plugin = trim( $plugin );
		if ( 1 !== preg_match( self::PROMOTER_PATTERN, $plugin ) ) {
			self::wrong( __METHOD__, sprintf( 'Promoter slug "%s" must be a lowercase plugin slug.', $plugin ) );
			return;
		}
		self::$promoter = $plugin;
	}

	/**
	 * The active promoter's slug, or null when no plugin promotes.
	 */
	public static function promoter(): ?string {
		return self::$promoter;
	}

	/**
	 * May `$user_id` promote? Answered by the promoter over
	 * {@see FILTER_CAN_PROMOTE}; false without one.
	 *
	 * @param int $user_id WP user id; 0 = the current user.
	 */
	public static function can_promote( int $user_id = 0 ): bool {
		$uid = $user_id > 0 ? $user_id : (int) get_current_user_id();
		return (bool) apply_filters( self::FILTER_CAN_PROMOTE, false, $uid );
	}

	/**
	 * Where "Promote this" goes for an item, or null (no promoter).
	 *
	 * @param string $type Item type.
	 * @param int    $id   Item id.
	 */
	public static function promote_url( string $type, int $id ): ?string {
		$url = apply_filters( self::FILTER_PROMOTE_URL, null, $type, $id );
		return is_string( $url ) && '' !== trim( $url ) ? $url : null;
	}

	/**
	 * The latest non-ended promotion of the item (any occurrence), or null.
	 * Shape: `{id, status, status_label, occurrence_label:?string,
	 * next_send_at:?string, next_send_label, emails_sent:int, signups:int,
	 * manage_url}`. Since core 0.68.0 a promoter with results adds these keys
	 * (each optional — an owner falls back to `signups` when they are absent):
	 * `reached:int` (distinct people emailed); `signups:int` then counts SEATS
	 * "from this promotion" (exact code use + clicked an email and booked);
	 * `signups_reached:int` (the softer "+N": emailed and booked without a
	 * click); `revenue_label:string` (formatted net cash of `signups`, e.g.
	 * '$427.50'; pass/credit bookings count $0); `code_uses:int` (uses of the
	 * promotion's code).
	 *
	 * @param string $type Item type.
	 * @param int    $id   Item id.
	 * @return array<string, mixed>|null
	 */
	public static function promotion_for( string $type, int $id ): ?array {
		$promotion = apply_filters( self::FILTER_PROMOTION, null, $type, $id );
		return is_array( $promotion ) ? $promotion : null;
	}

	/**
	 * {@see promotion_for()} for many items in one call (one query on the
	 * promoter's side) — for list screens. Returns id => promotion for the
	 * items that have one; anything else the filter returns is dropped.
	 *
	 * @param string            $type Item type.
	 * @param array<int, mixed> $ids  Item ids.
	 * @return array<int, array<string, mixed>>
	 */
	public static function promotions_for( string $type, array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$map = apply_filters( self::FILTER_PROMOTIONS, array(), $type, $ids );
		if ( ! is_array( $map ) ) {
			return array();
		}
		$out = array();
		foreach ( $map as $id => $promotion ) {
			if ( is_int( $id ) && in_array( $id, $ids, true ) && is_array( $promotion ) ) {
				$out[ $id ] = $promotion;
			}
		}
		return $out;
	}

	/**
	 * The owner says an item's facts changed (dates, price, status, seats).
	 *
	 * @param string $type Item type.
	 * @param int    $id   Item id.
	 */
	public static function changed( string $type, int $id ): void {
		do_action( self::ACTION_CHANGED, $type, $id );
	}

	/**
	 * Tests only — the registry is process-static. Clears providers, the
	 * fired flag and the promoter.
	 */
	public static function reset(): void {
		self::$providers = array();
		self::$fired     = false;
		self::$promoter  = null;
	}

	/**
	 * Fire HOOK_REGISTER once; the flag is set first so a read inside the
	 * hook sees what is registered so far rather than re-entering it.
	 */
	private static function maybe_fire(): void {
		if ( self::$fired ) {
			return;
		}
		self::$fired = true;
		do_action( self::HOOK_REGISTER );
	}

	/**
	 * One registration row in the documented shape, or null when it has no ref.
	 *
	 * @param array<mixed> $row Raw row from a provider.
	 * @return array{ref:string, registered_at:string, status:string, seats:int, user_ids:list<int>, email:string, name:string, amount_cents:int, currency:string, paid_with:string, discount_id:?int}|null
	 */
	private static function sanitize_registration( array $row ): ?array {
		$ref = is_scalar( $row['ref'] ?? null ) ? trim( (string) $row['ref'] ) : '';
		if ( '' === $ref ) {
			return null;
		}
		$status    = $row['status'] ?? '';
		$paid_with = $row['paid_with'] ?? '';
		$paid      = array( PromotableResults::PAID_MONEY, PromotableResults::PAID_PASS, PromotableResults::PAID_FREE, PromotableResults::PAID_COMP );
		$user_ids  = array();
		foreach ( is_array( $row['user_ids'] ?? null ) ? $row['user_ids'] : array() as $uid ) {
			$uid = is_numeric( $uid ) ? (int) $uid : 0;
			if ( $uid > 0 && ! in_array( $uid, $user_ids, true ) ) {
				$user_ids[] = $uid;
			}
		}
		$discount_id = is_numeric( $row['discount_id'] ?? null ) ? (int) $row['discount_id'] : 0;

		return array(
			'ref'           => $ref,
			'registered_at' => is_string( $row['registered_at'] ?? null ) ? $row['registered_at'] : '',
			'status'        => PromotableResults::STATUS_LIVE === $status ? PromotableResults::STATUS_LIVE : PromotableResults::STATUS_CANCELLED,
			'seats'         => max( 0, is_numeric( $row['seats'] ?? null ) ? (int) $row['seats'] : 1 ),
			'user_ids'      => $user_ids,
			'email'         => is_string( $row['email'] ?? null ) ? strtolower( trim( $row['email'] ) ) : '',
			'name'          => is_string( $row['name'] ?? null ) ? trim( $row['name'] ) : '',
			'amount_cents'  => max( 0, is_numeric( $row['amount_cents'] ?? null ) ? (int) $row['amount_cents'] : 0 ),
			'currency'      => is_string( $row['currency'] ?? null ) ? strtoupper( trim( $row['currency'] ) ) : '',
			'paid_with'     => in_array( $paid_with, $paid, true ) ? $paid_with : PromotableResults::PAID_MONEY,
			'discount_id'   => $discount_id > 0 ? $discount_id : null,
		);
	}

	private static function wrong( string $method, string $message ): void {
		if ( function_exists( '_doing_it_wrong' ) ) {
			_doing_it_wrong( esc_html( $method ), esc_html( $message ), '0.67.0' );
		}
	}
}
