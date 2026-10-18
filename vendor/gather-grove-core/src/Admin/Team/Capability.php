<?php
/**
 * `gg_manage_team` — "may see and change who can do what" (team-and-roles
 * spec §7). Core-owned, deliberately not Booking's gg_manage_settings.
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Admin\Team;

defined( 'ABSPATH' ) || exit;

/**
 * Grants the capability to `administrator` and `gg_admin`.
 *
 * 🔑 Keyed on WHICH roles have been granted, not on a schema version (spec §9):
 * `gg_admin` is created by a sibling (Booking) that may activate after core
 * first runs, so a one-shot stamp would miss it forever. Each target role is
 * granted once, the first time it exists, and remembered — a site that later
 * removes the cap from a role on purpose keeps it removed.
 */
final class Capability {

	public const CAP = 'gg_manage_team';

	/** Roles that hold it (spec §7). Never gg_manager: the desk runs the studio, not its permissions. */
	public const ROLES = [ 'administrator', 'gg_admin' ];

	public const OPTION = 'gather_grove_core_team_cap_granted';

	public static function register_hooks(): void {
		// A closure, not [ self::class, 'refresh' ]: WordPress hands every
		// `init` callback an empty string, and refresh()'s first parameter is
		// the test seam (a ?callable) — '' there is a fatal on every request.
		add_action(
			'init',
			static function (): void {
				self::refresh();
			},
			30
		);
	}

	/**
	 * @param callable|null $get_role Seam: fn( string $slug ): ?object with add_cap().
	 */
	public static function refresh( ?callable $get_role = null ): void {
		$get_role = $get_role ?? 'get_role';
		$granted  = (array) get_option( self::OPTION, [] );
		$changed  = false;

		foreach ( self::ROLES as $slug ) {
			if ( in_array( $slug, $granted, true ) ) {
				continue;
			}
			$role = $get_role( $slug );
			if ( ! $role ) {
				continue;
			}
			$role->add_cap( self::CAP );
			$granted[] = $slug;
			$changed   = true;
		}

		if ( $changed ) {
			update_option( self::OPTION, array_values( array_unique( $granted ) ), false );
		}
	}
}
