<?php
/**
 * Current-Member resolution seam.
 *
 * @package GatherGrove\Courses\Support
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Support;

/**
 * Resolves the **current request's Member** (`wp_gg_members.id`) for the lesson
 * player and the member-scoped REST routes.
 *
 * The Member entity is core-owned and FK-by-convention across the ecosystem
 * (CLAUDE.md "Cross-plugin contracts"; data-model.md §2.1, §6.1). Courses must
 * **never** call Booking's member/client service to map the logged-in WP user to
 * a Member — that decoupling is what makes the eventual Member extraction
 * transparent. So this class owns exactly one indirection: a filter the
 * ecosystem wires once the `wp_gg_members` table / `gather_grove/member_created`
 * contract is live.
 *
 *   add_filter( 'gather_grove/courses/resolve_member_id', $fn, 10, 2 );
 *     // ( int $member_id, int $wp_user_id ): int
 *
 * Until that table lands, `member_id` and the WP user id are 1:1 across the
 * ecosystem (Booking maps `member_id` directly at its own boundary today), so
 * the default resolution is `get_current_user_id()`. When the canonical resolver
 * is registered it takes over with **no change to any call site** — every
 * consumer reads through this seam.
 *
 * Returns 0 for an anonymous request (no logged-in user); callers treat 0 as
 * "no Member" and gate accordingly.
 */
final class MemberContext {

	/**
	 * The filter consumers hook to map a WP user id → Member id.
	 */
	public const RESOLVE_FILTER = 'gather_grove/courses/resolve_member_id';

	/**
	 * The filter consumers hook to map a Member id → WP user id.
	 */
	public const RESOLVE_USER_FILTER = 'gather_grove/courses/resolve_wp_user_id';

	/**
	 * The current request's Member id, or 0 when there is no logged-in user
	 * (or the resolver maps the user to no Member).
	 */
	public function current_member_id(): int {
		$wp_user_id = get_current_user_id();
		if ( $wp_user_id <= 0 ) {
			return 0;
		}

		return $this->member_id_for_user( $wp_user_id );
	}

	/**
	 * Resolve a Gather Grove Member id back to a WP user id — the inverse of
	 * {@see member_id_for_user()}.
	 *
	 * 🚨 **This exists because three call sites were doing it by assumption.**
	 * `DiscussionPresenter::note_html()`, `GradingQueuePage::member_name()`
	 * and `ApplicationApprovalListener::on_enrollment_created()` each passed a
	 * `wp_gg_members.id` straight to `get_userdata()`. That works today only
	 * because the two id spaces are identity, which is exactly the coupling
	 * this class exists to keep out of call sites (CLAUDE.md, ADR 0004): the
	 * moment the Member-extraction owner registers the real resolver, the
	 * instructor's view of members' private reflections would print **the
	 * wrong person's name** above someone's journal entry — a PII
	 * mis-attribution on the most sensitive surface in the plugin.
	 *
	 * ⚠ A separate filter from `RESOLVE_FILTER`, not the same one read
	 * backwards. The mapping is not guaranteed to be invertible — a Member may
	 * exist with no WordPress account at all, which is the whole point of the
	 * Member entity — so the owner of that table has to answer this question
	 * on its own terms. Returns 0 when the Member has no WP user.
	 */
	public function wp_user_id_for_member( int $member_id ): int {
		if ( $member_id <= 0 ) {
			return 0;
		}

		/**
		 * Resolve a Gather Grove Member id (`wp_gg_members.id`) to a WP user id.
		 *
		 * Default: identity, the ecosystem-wide pre-`wp_gg_members` reality.
		 * 0 means the Member has no WordPress account.
		 *
		 * @param int $wp_user_id Resolved WP user id (defaults to the Member id).
		 * @param int $member_id  The Member id being resolved.
		 */
		$wp_user_id = (int) apply_filters( self::RESOLVE_USER_FILTER, $member_id, $member_id );

		return max( 0, $wp_user_id );
	}

	/**
	 * A Member's display name, or '' when the Member has no WordPress account
	 * or none with a name. One place, so the three surfaces that show a
	 * member's name agree about how it is found.
	 */
	public function display_name_for_member( int $member_id ): string {
		$wp_user_id = $this->wp_user_id_for_member( $member_id );
		if ( $wp_user_id <= 0 ) {
			return '';
		}

		$user = get_userdata( $wp_user_id );

		return false !== $user ? (string) $user->display_name : '';
	}

	/**
	 * Resolve an **arbitrary** WP user id to a Gather Grove Member id through the
	 * same seam {@see current_member_id()} uses — for batch paths that map users
	 * other than the current request's (e.g. the LearnDash migrator backfilling a
	 * course's whole roster). Returns 0 for a non-positive user id or when the
	 * resolver maps the user to no Member.
	 */
	public function member_id_for_user( int $wp_user_id ): int {
		if ( $wp_user_id <= 0 ) {
			return 0;
		}

		/**
		 * Resolve a WP user id to a Gather Grove Member id (`wp_gg_members.id`).
		 *
		 * Default: identity (`member_id === wp_user_id`), the ecosystem-wide
		 * pre-`wp_gg_members` reality. The owner of the Member table registers the
		 * canonical resolver here.
		 *
		 * @param int $member_id  Resolved Member id (defaults to the WP user id).
		 * @param int $wp_user_id The WP user id being resolved.
		 */
		$member_id = (int) apply_filters( self::RESOLVE_FILTER, $wp_user_id, $wp_user_id );

		return max( 0, $member_id );
	}
}
