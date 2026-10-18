<?php
/**
 * `gg_view_reports` as a core capability (ADR 0018 point 6).
 *
 * @package GatherGrove\Core\Reports
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Reports;

defined( 'ABSPATH' ) || exit;

/**
 * Booking's roles have granted `gg_view_reports` since before the hub. The hub
 * belongs to every plugin now, so a Forms-plus-Courses site with no Booking
 * still needs someone who can open it: core grants the capability to anyone
 * who can `manage_options`, at check time, through `user_has_cap`. Nothing is
 * written to a role, so there is nothing to clean up, and Booking's own grants
 * are unchanged.
 */
final class Capability {

	/** The hub's capability. A section may require a stricter one. */
	public const NAME = 'gg_view_reports';

	/** The capability that implies it. */
	public const IMPLIED_BY = 'manage_options';

	/**
	 * Whether hooks were registered this request.
	 *
	 * @var bool
	 */
	private static bool $hooked = false;

	private function __construct() {
	}

	/**
	 * Wire the grant. Idempotent.
	 */
	public static function register_hooks(): void {
		if ( self::$hooked ) {
			return;
		}
		self::$hooked = true;

		add_filter( 'user_has_cap', array( self::class, 'grant' ), 10, 4 );
	}

	/**
	 * `user_has_cap`: add `gg_view_reports` for a user who has `manage_options`.
	 *
	 * @param mixed $allcaps The user's capabilities, name => bool.
	 * @param mixed $caps    The primitive capabilities being checked.
	 * @param mixed $args    The original check's arguments.
	 * @param mixed $user    The WP_User.
	 * @return mixed
	 */
	public static function grant( $allcaps, $caps = array(), $args = array(), $user = null ) {
		unset( $args, $user );

		if ( ! is_array( $allcaps ) || ! is_array( $caps ) || ! in_array( self::NAME, $caps, true ) ) {
			return $allcaps;
		}

		if ( ! empty( $allcaps[ self::IMPLIED_BY ] ) ) {
			$allcaps[ self::NAME ] = true;
		}

		return $allcaps;
	}
}
