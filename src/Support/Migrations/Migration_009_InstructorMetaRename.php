<?php
/**
 * Migration 009 — `gg_course_instructor_id` → `gg_course_instructor_user_id`.
 *
 * @package GatherGrove\Courses\Support\Migrations
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Support\Migrations;

use GatherGrove\Courses\Support\MigrationInterface;
use GatherGrove\Courses\PostTypes\CoursePostType;

defined( 'ABSPATH' ) || exit;

/**
 * Renames the course instructor meta key AND repairs its value.
 *
 * **Why both.** `gg_course_instructor_id` was described three different ways and
 * implemented none of them:
 *   - `CoursePostType` registered it as a `wp_gg_booking_instructors.id` — a
 *     table that does not exist anywhere in the ecosystem and never did.
 *   - `CourseSettingsMetaBox` rendered a bare number box labelled "Booking
 *     instructor ID", because the `gather_grove/courses/instructor_options`
 *     filter that was meant to populate a dropdown was never implemented by
 *     Courses, Booking, or core.
 *   - `CertificateIssuer`, the only reader, resolved it with `get_userdata()` —
 *     i.e. as a WordPress user id.
 *
 * The field is now defined as a **WordPress user id**, because that is the one
 * a Booking-only id space would leave a Courses-only studio unable to name an
 * instructor at all). This migration makes existing installs match.
 *
 * **A blind rename would have been wrong.** Whatever a studio typed into that
 * number box was one of three things, so the value is re-interpreted rather
 * than carried across verbatim:
 *   1. A `ggrove_instructor` post id (Booking's real instructor model) →
 *      translated to that instructor's linked `gg_instructor_user_id`.
 *   2. An existing WP user id → kept as-is.
 *   3. Anything else (including an id from the table that never existed) →
 *      dropped to 0, i.e. "no instructor". Naming the WRONG person on a
 *      certificate is worse than naming nobody: the signatory line already
 *      falls back to the studio-wide signatory name, so 0 degrades cleanly.
 *
 * Idempotent: the second run finds no rows under the old key, and the runner
 * skips any migration at or below the stored `gather_grove_courses_db_version`. On a fresh
 * install it moves zero rows, which is the correct no-op.
 */
// phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps -- Migration filenames follow Migration_NNN_*.
final class Migration_009_InstructorMetaRename implements MigrationInterface {

	private const OLD_KEY = 'gg_course_instructor_id';

	private const NEW_KEY = 'gg_course_instructor_user_id';

	/**
	 * Booking's instructor CPT. Named as a literal rather than imported —
	 * Courses must migrate correctly whether or not Booking is active, and a
	 * migration that silently skipped translation on a Booking-inactive request
	 * would leave the value wrong forever.
	 */
	private const BOOKING_INSTRUCTOR_CPT = 'ggrove_instructor';

	/**
	 * Booking's CPT → WP user link.
	 */
	private const BOOKING_USER_LINK_META = 'gg_instructor_user_id';

	public function version(): int {
		return 9;
	}

	public function description(): string {
		return 'Rename gg_course_instructor_id to gg_course_instructor_user_id and resolve its value to a WP user id.';
	}

	public function up(): void {
		global $wpdb;

		// Only course posts — the key is course-scoped, and a same-named meta on
		// another post type is not ours to touch.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.meta_id, pm.post_id, pm.meta_value
				   FROM {$wpdb->postmeta} pm
				   JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				  WHERE pm.meta_key = %s
				    AND p.post_type = %s",
				self::OLD_KEY,
				CoursePostType::POST_TYPE
			)
		);

		foreach ( (array) $rows as $row ) {
			$resolved = $this->resolve_to_user_id( (int) $row->meta_value );

			// Write the new key through the meta API so caches invalidate, then
			// drop the old row. Deliberately not a bare meta_key UPDATE: that
			// would leave stale object-cache entries under both keys.
			update_post_meta( (int) $row->post_id, self::NEW_KEY, $resolved );
			delete_post_meta( (int) $row->post_id, self::OLD_KEY );
		}
	}

	/**
	 * Re-interprets a stored value under the new "WP user id" contract.
	 * Returns 0 when it cannot be resolved to a real user.
	 */
	private function resolve_to_user_id( int $stored ): int {
		if ( $stored <= 0 ) {
			return 0;
		}

		// (1) A Booking instructor post → its linked user.
		$post = get_post( $stored );
		if ( $post instanceof \WP_Post && self::BOOKING_INSTRUCTOR_CPT === $post->post_type ) {
			$linked = (int) get_post_meta( $stored, self::BOOKING_USER_LINK_META, true );

			return ( $linked > 0 && false !== get_userdata( $linked ) ) ? $linked : 0;
		}

		// (2) Already a real user.
		if ( false !== get_userdata( $stored ) ) {
			return $stored;
		}

		// (3) Unresolvable — drop rather than mis-name someone.
		return 0;
	}

	/**
	 * Reverses the key rename for test teardown. The VALUE is not un-resolved:
	 * the original was ambiguous by construction, so there is nothing coherent
	 * to restore it to.
	 */
	public function down(): void {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->postmeta} pm
				   JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				    SET pm.meta_key = %s
				  WHERE pm.meta_key = %s
				    AND p.post_type = %s",
				self::OLD_KEY,
				self::NEW_KEY,
				CoursePostType::POST_TYPE
			)
		);
	}
}
