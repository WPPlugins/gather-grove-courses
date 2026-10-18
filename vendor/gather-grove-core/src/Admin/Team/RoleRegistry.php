<?php
/**
 * The Gather Grove roles Team may assign (team-and-roles spec §6.1, §6.3).
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Admin\Team;

defined( 'ABSPATH' ) || exit;

/**
 * Discovered, never hardcoded: each sibling declares its roles on
 * `gather_grove/team/assignable_roles`, so a new plugin's role appears
 * without a core release and an unrelated role (subscriber, a membership
 * tier) is absent by construction rather than by blocklist.
 *
 *   add_filter( 'gather_grove/team/assignable_roles', fn( $roles ) => $roles + [
 *       'gg_front_desk' => [
 *           'label'     => 'Front Desk',
 *           'staff'     => true,            // listed on the Team roster
 *           'describes' => 'Front Desk: book, check in, take payment',
 *       ],
 *   ] );
 *
 * 🚨 §6.1: a role that can administer the site is NEVER assignable here,
 * whatever a filter says — `administrator` by name, and any role holding
 * `manage_options`, `promote_users`, `edit_users` or `create_users`.
 */
final class RoleRegistry {

	public const FILTER = 'gather_grove/team/assignable_roles';

	/** Never assignable from Team, by name. */
	private const FORBIDDEN = [ 'administrator', 'editor', 'author', 'contributor', 'shop_manager' ];

	/** A role holding any of these could escalate itself; never offered. */
	private const POWER_CAPS = [ 'manage_options', 'promote_users', 'edit_users', 'create_users', 'delete_users' ];

	/**
	 * @param callable|null $get_role Seam: fn( string $slug ): ?object with has_cap().
	 * @return array<string, array{label: string, staff: bool, describes: string}>
	 */
	public static function assignable( ?callable $get_role = null ): array {
		$get_role = $get_role ?? 'get_role';
		$declared = apply_filters( self::FILTER, [] );
		$out      = [];

		foreach ( is_array( $declared ) ? $declared : [] as $slug => $meta ) {
			$slug = (string) $slug;
			if ( '' === $slug || in_array( $slug, self::FORBIDDEN, true ) || ! is_array( $meta ) ) {
				continue;
			}
			$role = $get_role( $slug );
			if ( ! $role ) {
				continue;
			}
			foreach ( self::POWER_CAPS as $cap ) {
				if ( $role->has_cap( $cap ) ) {
					continue 2;
				}
			}
			$out[ $slug ] = [
				'label'     => (string) ( $meta['label'] ?? $slug ),
				'staff'     => ! empty( $meta['staff'] ),
				'describes' => (string) ( $meta['describes'] ?? '' ),
			];
		}

		return $out;
	}

	/**
	 * The roles that put someone on the Team roster.
	 *
	 * @param array<string, array{staff: bool}> $assignable
	 * @return string[]
	 */
	public static function staff_slugs( array $assignable ): array {
		return array_keys( array_filter( $assignable, static fn( array $m ): bool => ! empty( $m['staff'] ) ) );
	}
}
