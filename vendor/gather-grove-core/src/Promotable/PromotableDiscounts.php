<?php
/**
 * PromotableDiscounts — the owner's discount codes, for a promotion.
 *
 * @package GatherGrove\Core\Promotable
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Promotable;

defined( 'ABSPATH' ) || exit;

/**
 * Codes are created, ended and counted by the plugin that owns checkout
 * (Booking's promo codes). A promoter only asks; it never writes the owner's
 * discount tables. Returned from {@see Promotable::discounts()}.
 */
interface PromotableDiscounts {

	/**
	 * Create a code restricted to one item.
	 *
	 * @param int                  $item_id The item the code applies to.
	 * @param array<string, mixed> $args    array{kind:'percent'|'fixed', amount:float, expires_at:string,
	 *                                      label:string, prefix?:string, per_person?:int, uses_limit?:?int}
	 *                                      (`expires_at` UTC Y-m-d H:i:s).
	 * @return array{id:int, code:string, expires_at:string, admin_url:string}|null Null when it could not be made.
	 */
	public function create( int $item_id, array $args ): ?array;

	/**
	 * Switch a code off (it stops validating). True on success.
	 *
	 * @param int $discount_id Id from {@see create()}.
	 */
	public function end( int $discount_id ): bool;

	/**
	 * How many times the code has been used.
	 *
	 * @param int $discount_id Id from {@see create()}.
	 */
	public function uses( int $discount_id ): int;
}
