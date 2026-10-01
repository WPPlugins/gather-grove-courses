<?php
/**
 * PromotableDiscountUpdates — change a promotion's discount code after it was made.
 *
 * @package GatherGrove\Core\Promotable
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Promotable;

defined( 'ABSPATH' ) || exit;

/**
 * An OPTIONAL second interface the object returned by
 * {@see Promotable::discounts()} may implement (core 0.68.0), so a promoter
 * can move an early-bird code's expiry when the item's dates move.
 *
 * Detected with `instanceof` through {@see PromotableRegistry::discount_updates()}.
 * It is a separate interface, never a method added to
 * {@see PromotableDiscounts}: core loads newest-wins, so a discounts object
 * written against 0.67.0 keeps satisfying `PromotableDiscounts` unchanged.
 */
interface PromotableDiscountUpdates {

	/**
	 * Update a code made by {@see PromotableDiscounts::create()}. Only the
	 * keys given change; today only `expires_at` is supported.
	 *
	 * @param int                  $discount_id Id from {@see PromotableDiscounts::create()}.
	 * @param array<string, mixed> $args        array{expires_at?:string} (UTC `Y-m-d H:i:s`).
	 * @return array{id:int, code:string, expires_at:string, admin_url:string}|null The code after the
	 *         update, or null when it could not be updated (unknown code, not a promotion's code).
	 */
	public function update( int $discount_id, array $args ): ?array;
}
