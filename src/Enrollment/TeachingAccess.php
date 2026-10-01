<?php
/**
 * Who teaches which course — the instructor of record, as an access fact.
 *
 * @package GatherGrove\Courses\Enrollment
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Enrollment;

use GatherGrove\Courses\Gating\LessonGate;
use GatherGrove\Courses\PostTypes\CoursePostType;
use GatherGrove\Courses\Support\MemberContext;

/**
 * A facilitator who teaches a course but is not enrolled in it used to open
 * My Courses onto "You're not enrolled in any courses yet" and hit the locked
 * view on their own course. This makes teaching a first-class way in — **with
 * no enrollment row**, so nothing that counts students (rosters, progress
 * reports, cohort counts, Communities space sync) ever sees them.
 *
 * **One rule, one field.** A member teaches a course when their WordPress
 * user is the course's instructor of record, `gg_course_instructor_user_id`
 * (a WP user id since Migration 009 — the only instructor field Courses has;
 * cohorts and lessons carry none). It is the same rule
 * {@see \GatherGrove\Courses\Discussion\DiscussionSettings::can_review()} uses
 * for reading members' private notes. The Member → WP user step goes through
 * {@see MemberContext} — never by assuming the two ids are the same.
 *
 * What teaching grants, and what it deliberately does not:
 *
 *   - **View** — {@see AccessPolicy::can_view_course()} (the full player, every
 *     widget that asks "can this member see it").
 *   - **Every lesson unlocked** — drip and prerequisites are bypassed on the
 *     course they teach, as for `gg_manage_courses` (via
 *     {@see LessonGate::BYPASS_FILTER} at priority 5, so the author preview's
 *     "member view" and the drip preview, which force the bypass OFF at 10,
 *     still win).
 *   - **Not completion.** {@see AccessPolicy::can_complete()} keeps asking only
 *     for learner access, so a teacher writes no Progress row, no watch state,
 *     no quiz completion and no certificate — the same bargain the author
 *     preview makes. A teacher who is ALSO enrolled is a learner too, and
 *     completes as one.
 */
final class TeachingAccess {

	/** The course's instructor of record (WP user id; 0 = none). */
	public const META_KEY = 'gg_course_instructor_user_id';

	public function __construct( private readonly MemberContext $members ) {}

	public function register_hooks(): void {
		add_filter( LessonGate::BYPASS_FILTER, array( $this, 'filter_gate_bypass' ), 5, 3 );
	}

	/**
	 * Does this Member teach this course?
	 */
	public function teaches( int $member_id, int $course_id ): bool {
		if ( $member_id <= 0 || $course_id <= 0 ) {
			return false;
		}

		$user_id = $this->members->wp_user_id_for_member( $member_id );
		if ( $user_id <= 0 ) {
			return false;
		}

		return (int) get_post_meta( $course_id, self::META_KEY, true ) === $user_id;
	}

	/**
	 * The published courses this Member teaches, alphabetically — the order a
	 * facilitator scans a short list of their own classes in.
	 *
	 * @return list<int>
	 */
	public function taught_course_ids( int $member_id ): array {
		if ( $member_id <= 0 ) {
			return array();
		}

		$user_id = $this->members->wp_user_id_for_member( $member_id );
		if ( $user_id <= 0 ) {
			return array();
		}

		$ids = get_posts(
			array(
				'post_type'              => CoursePostType::POST_TYPE,
				'post_status'            => 'publish',
				'fields'                 => 'ids',
				'numberposts'            => -1,
				'orderby'                => 'title',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- One indexed meta_key lookup per library render; the instructor of record is post meta by contract (Migration 009).
				'meta_query'             => array(
					array(
						'key'   => self::META_KEY,
						'value' => (string) $user_id,
					),
				),
			)
		);

		return array_values( array_map( 'intval', is_array( $ids ) ? $ids : array() ) );
	}

	/**
	 * Does this Member teach any published course?
	 */
	public function teaches_any( int $member_id ): bool {
		return array() !== $this->taught_course_ids( $member_id );
	}

	/**
	 * Teachers see their own course unlocked, like a course manager does.
	 *
	 * @param bool $bypass    Whether the gate is bypassed so far.
	 * @param int  $member_id The Member being evaluated.
	 * @param int  $course_id The course.
	 */
	public function filter_gate_bypass( bool $bypass, int $member_id, int $course_id ): bool {
		return $bypass || $this->teaches( $member_id, $course_id );
	}
}
