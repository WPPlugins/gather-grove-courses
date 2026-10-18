<?php
/**
 * One answer to "is this account staff?" for the whole suite.
 *
 * Before 0.80.0 four rules answered it and disagreed (suite data-sync audit
 * ID-9): Booking's `DeskClientEdit::is_staff_account()` (a staff-cap list and
 * the non-client Gather Grove roles), Booking's `PluginAccounts`, Pulse's
 * `ContactEditor::is_plain_member()` (a hand-kept member-cap allow-list) and
 * this package's own `WpAccountDirectory::is_staff()`. A member held a staff
 * account in one plugin and a plain member in another. Pulse's list broke
 * editing every member at Inspire Roots on 2026-10-13, because Communities and
 * Courses had granted member caps it did not know.
 *
 * This keeps all three rules, in one place:
 *
 *   1. `manage_options` (or a multisite super admin)       → site_admin
 *   2. any staff capability (STAFF_CAPS), however granted  → staff
 *   3. any staff role — WordPress's editorial roles, and every
 *      Gather Grove role except Client (STAFF_ROLES)       → staff
 *   4. any capability that is not a member capability      → staff
 *      (fail-closed: an unknown capability is staff)
 *   5. `gather_grove/member/is_staff_account` says so      → staff
 *   6. otherwise                                           → member
 *
 * Rule 4 is where Pulse's list broke, so the member capabilities are not a
 * hand-kept list any more: core seeds the ones the suite grants today, and
 * each plugin that gives members a capability registers it through
 * `gather_grove/member/member_capabilities` in the same release.
 *
 * `classify()` is pure (no WordPress) so the table is unit-tested; `of()`
 * reads the account. Member lifecycle spec §3.6.
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Identity;

defined( 'ABSPATH' ) || exit;

final class AccountKind {

	public const MEMBER     = 'member';
	public const STAFF      = 'staff';
	public const SITE_ADMIN = 'site_admin';

	/** No such account. */
	public const NONE = '';

	/**
	 * Capabilities that always make an account staff, however they were
	 * granted. The union of the three rules this class replaces.
	 */
	public const STAFF_CAPS = array(
		'manage_options',
		'edit_users',
		'promote_users',
		'create_users',
		'delete_users',
		'list_users',
		'remove_users',
		'edit_posts',
		'upload_files',
		'unfiltered_html',
		'gg_manage_bookings',
		'gg_manage_clients',
		'gg_manage_sessions',
		'gg_checkin_attendance',
		'gg_work_front_desk',
		'gg_manage_pulse',
	);

	/** Roles that are staff whatever capabilities they carry. */
	public const STAFF_ROLES = array(
		'administrator',
		'editor',
		'author',
		'contributor',
		'gg_admin',
		'gg_manager',
		'gg_studio_director',
		'gg_front_desk',
		'gg_instructor',
	);

	/**
	 * Capabilities a plain member may hold. Seeded with the ones the suite
	 * grants members today; plugins add theirs through the
	 * `gather_grove/member/member_capabilities` filter.
	 */
	public const MEMBER_CAPS = array(
		'read',
		'level_0',
		'gg_view_own_profile',
		'gg_view_own_progress',
		'gg_view_member_directory',
		'gg_post_in_spaces',
	);

	/**
	 * The kind of account this is: member, staff, site_admin — or NONE when
	 * there is no such user.
	 */
	public static function of( int $user_id ): string {
		$user = $user_id > 0 ? get_userdata( $user_id ) : false;
		if ( ! $user instanceof \WP_User ) {
			return self::NONE;
		}

		// `allcaps` carries each role's slug as a key too; those are roles,
		// not capabilities, so they are set aside before the comparison.
		$roles = array_values( (array) $user->roles );
		$caps  = array_values( array_diff( array_keys( array_filter( (array) $user->allcaps ) ), $roles ) );

		$kind = self::classify(
			$roles,
			$caps,
			is_multisite() && is_super_admin( $user_id ),
			self::member_capabilities()
		);

		/**
		 * Whether an account counts as staff. A plugin with its own staff
		 * roles or rules answers true; it can never turn staff into a member.
		 *
		 * @param bool $is_staff
		 * @param int  $user_id
		 */
		if ( self::MEMBER === $kind && (bool) apply_filters( 'gather_grove/member/is_staff_account', false, $user_id ) ) {
			return self::STAFF;
		}

		return $kind;
	}

	/** Staff or site admin — anything a member or the desk must never edit. */
	public static function is_staff( int $user_id ): bool {
		$kind = self::of( $user_id );
		return self::STAFF === $kind || self::SITE_ADMIN === $kind;
	}

	/** A plain member (false for staff, site admins and missing accounts). */
	public static function is_member( int $user_id ): bool {
		return self::MEMBER === self::of( $user_id );
	}

	/**
	 * The rules, without WordPress.
	 *
	 * @param string[] $roles       The account's role slugs.
	 * @param string[] $caps        Capabilities it holds (role slugs removed).
	 * @param bool     $super_admin Multisite super admin.
	 * @param string[] $member_caps Capabilities a plain member may hold.
	 */
	public static function classify( array $roles, array $caps, bool $super_admin, array $member_caps ): string {
		if ( $super_admin || in_array( 'manage_options', $caps, true ) ) {
			return self::SITE_ADMIN;
		}
		if ( array() !== array_intersect( $caps, self::STAFF_CAPS ) ) {
			return self::STAFF;
		}
		if ( array() !== array_intersect( $roles, self::STAFF_ROLES ) ) {
			return self::STAFF;
		}
		if ( array() !== array_diff( $caps, $member_caps ) ) {
			return self::STAFF;
		}
		return self::MEMBER;
	}

	/**
	 * Capabilities a plain member may hold: the seeded ones plus every
	 * plugin's.
	 *
	 * @return string[]
	 */
	public static function member_capabilities(): array {
		/**
		 * Capabilities a plugin grants to plain members. A plugin that gives
		 * members a capability adds it here in the same release, or every
		 * member who holds it reads as staff (refused, never edited).
		 *
		 * @param string[] $caps
		 */
		$caps = (array) apply_filters( 'gather_grove/member/member_capabilities', self::MEMBER_CAPS );

		return array_values( array_unique( array_map( 'strval', $caps ) ) );
	}
}
