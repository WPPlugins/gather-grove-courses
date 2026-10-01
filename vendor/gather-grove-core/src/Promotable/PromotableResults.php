<?php
/**
 * PromotableResults — the owner's registrations for an item, for measuring a promotion.
 *
 * @package GatherGrove\Core\Promotable
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Promotable;

defined( 'ABSPATH' ) || exit;

/**
 * An OPTIONAL second interface a {@see Promotable} provider may implement
 * (core 0.68.0) so a promoter can say what a promotion achieved: who signed
 * up, how many seats, how much money. The owner lists its own registration
 * rows; it never computes attribution — the promoter does, against its own
 * send log.
 *
 * Detected with `instanceof` through {@see PromotableRegistry::results()}.
 * It is a separate interface, never a method added to {@see Promotable}:
 * core loads newest-wins, so a provider written against 0.67.0 keeps
 * satisfying `Promotable` unchanged.
 *
 * All datetimes are UTC `Y-m-d H:i:s`.
 */
interface PromotableResults {

	/** A registration that is confirmed and settled. */
	public const STATUS_LIVE = 'live';

	/** A registration that was cancelled (late or not). */
	public const STATUS_CANCELLED = 'cancelled';

	/** Paid in money (`amount_cents` is the net cash). */
	public const PAID_MONEY = 'money';

	/** Paid with a pass, pack or credit (`amount_cents` = 0). */
	public const PAID_PASS = 'pass';

	/** Free item (`amount_cents` = 0). */
	public const PAID_FREE = 'free';

	/** Complimentary (`amount_cents` = 0). */
	public const PAID_COMP = 'comp';

	/**
	 * Registrations for the item — for a `recurring` item, for the one
	 * occurrence — CREATED at or after `$since`, INCLUDING ones since
	 * cancelled (status `cancelled`). A registration moved to another
	 * occurrence is no longer returned for this one. A registration that is
	 * still pending (approval, payment) is not returned until it settles;
	 * it then appears with its original `registered_at`, so a caller always
	 * re-reads from launch rather than from a cursor.
	 *
	 * Ordered by (`registered_at`, `ref`) and keyset-paged: pass the last
	 * row's `ref` as `$after_ref` to read the next page (`''` = first page).
	 *
	 * @param int         $id         Item id.
	 * @param string|null $occurrence Occurrence key (recurring items; ignored otherwise).
	 * @param string      $since      UTC `Y-m-d H:i:s`; rows created before it are not returned.
	 * @param int         $limit      Page size.
	 * @param string      $after_ref  Keyset cursor: the last `ref` of the previous page.
	 * @return list<array{
	 *     ref:string,
	 *     registered_at:string,
	 *     status:string,
	 *     seats:int,
	 *     user_ids:list<int>,
	 *     email:string,
	 *     name:string,
	 *     amount_cents:int,
	 *     currency:string,
	 *     paid_with:string,
	 *     discount_id:?int
	 * }>
	 *   - `ref` — owner-unique and stable across calls: `'booking:123'`, `'enrollment:45'`.
	 *   - `status` — {@see STATUS_LIVE} | {@see STATUS_CANCELLED}.
	 *   - `seats` — people on this registration (guest seats folded in).
	 *   - `user_ids` — the registrant's user, the booker, household parent / payer / managers; deduped.
	 *   - `email`, `name` — for display, e.g. "Mia R. (booked by Dana R.)".
	 *   - `amount_cents` — NET money after refunds; 0 for free / pass / comp.
	 *   - `paid_with` — {@see PAID_MONEY} | {@see PAID_PASS} | {@see PAID_FREE} | {@see PAID_COMP}.
	 *   - `discount_id` — the {@see PromotableDiscounts} code used, or null.
	 */
	public function registrations( int $id, ?string $occurrence, string $since, int $limit = 500, string $after_ref = '' ): array;
}
