<?php
/**
 * Supplies the course instructor dropdown's options.
 *
 * @package GatherGrove\Courses\Bridge
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Bridge;

defined( 'ABSPATH' ) || exit;

/**
 * Fills the `gather_grove/courses/instructor_options` filter that
 * {@see \GatherGrove\Courses\Admin\CourseSettingsMetaBox} has always consulted
 * and **nothing ever implemented** — not Courses, not Booking, not core. Until
 * this class, the instructor field fell back to a bare number box asking studios
 * to type an id from `wp_gg_booking_instructors`, a table that does not exist.
 *
 * Options are keyed by **WordPress user id**. That is the contract for
 * standalone, so a Booking-only id space would leave a Courses-only studio unable
 * to name an instructor at all, and the certificate issuer — the field's only
 * consumer — needs a person it can resolve to a display name.
 *
 * This lives in `Bridge/` because knowing about Booking's `ggrove_instructor` CPT
 * is exactly what this directory is for. Everything Booking-shaped is behind a
 * `post_type_exists()` check, so the class is inert and harmless on a site
 * without Booking.
 */
final class InstructorOptions {

	/**
	 * Booking's instructor CPT.
	 */
	private const BOOKING_INSTRUCTOR_CPT = 'ggrove_instructor';

	/**
	 * Booking's CPT → WP user link.
	 */
	private const BOOKING_USER_LINK_META = 'gg_instructor_user_id';

	/**
	 * Roles treated as teaching staff when Booking is not supplying the list.
	 * `gg_instructor` is Booking's own role and survives Booking being
	 * deactivated, so it still works on a site that once had Booking.
	 */
	private const FALLBACK_ROLES = array( 'gg_instructor', 'administrator', 'editor', 'author' );

	/**
	 * Filter carrying a human note under the instructor field. Kept separate
	 * from the options filter so that one keeps its simple `id => label`
	 * contract.
	 */
	public const NOTICE_FILTER = 'gather_grove/courses/instructor_field_notice';

	public function register_hooks(): void {
		add_filter( 'gather_grove/courses/instructor_options', array( $this, 'provide_options' ) );
		add_filter( self::NOTICE_FILTER, array( $this, 'provide_notice' ) );
	}

	/**
	 * @param array<int, string> $options Existing options; a non-empty array
	 *                                    means someone else already answered and
	 *                                    is left alone.
	 * @return array<int, string>
	 */
	public function provide_options( array $options ): array {
		if ( array() !== $options ) {
			return $options;
		}

		$from_booking = $this->booking_instructor_options();

		return array() !== $from_booking ? $from_booking : $this->staff_user_options();
	}

	/**
	 * Booking's instructors, labelled by their CPT title but VALUED by their
	 * linked user id.
	 *
	 * An instructor with no linked user is omitted — there is no user id to
	 * store for them. {@see provide_notice()} explains that rather than letting
	 * them silently vanish from the list.
	 *
	 * @return array<int, string>
	 */
	private function booking_instructor_options(): array {
		if ( ! post_type_exists( self::BOOKING_INSTRUCTOR_CPT ) ) {
			return array();
		}

		$options = array();

		foreach ( $this->booking_instructors() as $instructor ) {
			$user_id = (int) get_post_meta( $instructor->ID, self::BOOKING_USER_LINK_META, true );
			if ( $user_id <= 0 || false === get_userdata( $user_id ) ) {
				continue;
			}

			$options[ $user_id ] = (string) get_the_title( $instructor );
		}

		return $options;
	}

	/**
	 * Published Booking instructors, title-ordered.
	 *
	 * @return \WP_Post[]
	 */
	private function booking_instructors(): array {
		return (array) get_posts(
			array(
				'post_type'              => self::BOOKING_INSTRUCTOR_CPT,
				'post_status'            => 'publish',
				'numberposts'            => 200,
				'orderby'                => 'title',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
			)
		);
	}

	/**
	 * Teaching staff by role, for a site with no Booking instructors.
	 *
	 * @return array<int, string>
	 */
	private function staff_user_options(): array {
		$users = get_users(
			array(
				'role__in' => self::FALLBACK_ROLES,
				'orderby'  => 'display_name',
				'order'    => 'ASC',
				'number'   => 200,
				'fields'   => array( 'ID', 'display_name' ),
			)
		);

		$options = array();
		foreach ( $users as $user ) {
			$options[ (int) $user->ID ] = (string) $user->display_name;
		}

		return $options;
	}

	/**
	 * Explains Booking instructors that could not be offered because they have
	 * no login account — otherwise a studio sees a colleague missing from the
	 * dropdown with no way to find out why.
	 */
	public function provide_notice( string $notice ): string {
		if ( '' !== $notice || ! post_type_exists( self::BOOKING_INSTRUCTOR_CPT ) ) {
			return $notice;
		}

		$unlinked = array();
		foreach ( $this->booking_instructors() as $instructor ) {
			$user_id = (int) get_post_meta( $instructor->ID, self::BOOKING_USER_LINK_META, true );
			if ( $user_id <= 0 || false === get_userdata( $user_id ) ) {
				$unlinked[] = (string) get_the_title( $instructor );
			}
		}

		if ( array() === $unlinked ) {
			return '';
		}

		return sprintf(
			/* translators: %s: comma-separated instructor names. */
			_n(
				'%s has no login account yet, so they cannot be selected here. Add one from their instructor profile in Gather Grove Booking.',
				'%s have no login account yet, so they cannot be selected here. Add one from their instructor profile in Gather Grove Booking.',
				count( $unlinked ),
				'gather-grove-courses'
			),
			implode( ', ', $unlinked )
		);
	}
}
