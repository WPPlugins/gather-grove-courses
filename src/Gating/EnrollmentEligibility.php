<?php
/**
 * Enrollment-eligibility resolver — course prerequisites (ADR 0009).
 *
 * @package GatherGrove\Courses\Gating
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Gating;

use GatherGrove\Courses\Lessons\LessonRepository;
use GatherGrove\Courses\Progress\ProgressRepository;

/**
 * Answers the **eligibility** question (ADR 0009 §1): may a Member *enrol* in a
 * course — are its course-level prerequisites met? This is distinct from both
 * `AccessPolicy` ("do they have the course") and {@see LessonGate} ("is this
 * lesson unlocked"): a course prerequisite blocks the *enrol action* (courses-spec
 * §4.1), so no enrollment row is ever created, and the Catalog / Enroll button
 * reads it to show "Complete Course A first".
 *
 * "Completed" reuses the same definition as course-completion detection
 * (CompletionService): every published lesson of the required course is done. A
 * required course with **no published lessons** is treated as satisfied — an
 * unsatisfiable prerequisite would permanently wall off enrolment, so a
 * misconfigured empty course fails *open* (symmetric with the empty-module rule in
 * {@see LessonGate}).
 *
 * Satisfaction is checked **at enrol time only** (ADR 0009 §2 / open decision 2):
 * an existing enrollment is never revoked if a prerequisite is later un-completed
 * (e.g. a refund), so this resolver is only consulted on the enrol path.
 */
final class EnrollmentEligibility {

	/**
	 * Filter: final say on whether a Member may enrol in a course. Distinct from
	 * the view-side `can_view_course` — this gates *acquiring* access.
	 * ( bool $can_enroll, int $member_id, int $course_id )
	 */
	public const CAN_ENROLL_FILTER = 'gather_grove/courses/can_enroll';

	public function __construct(
		private readonly PrerequisiteRepository $prerequisites,
		private readonly LessonRepository $lessons,
		private readonly ProgressRepository $progress
	) {}

	/**
	 * May this Member enrol in the course — are all course prerequisites complete?
	 */
	public function can_enroll( int $member_id, int $course_id ): bool {
		$can = array() === $this->unmet_prerequisites( $member_id, $course_id );

		/**
		 * Final say on enrolment eligibility. Lets a studio express comps / bundle
		 * overrides without a schema change, mirroring the `can_view_course` seam.
		 *
		 * @param bool $can_enroll Resolved eligibility.
		 * @param int  $member_id  The Member (wp_gg_members.id).
		 * @param int  $course_id  The course (gg_course post ID).
		 */
		return (bool) apply_filters( self::CAN_ENROLL_FILTER, $can, $member_id, $course_id );
	}

	/**
	 * The required course IDs the Member has **not** yet completed — what the
	 * Catalog / Enroll button renders as "finish these first". Empty ⇒ eligible.
	 *
	 * @return list<int>
	 */
	public function unmet_prerequisites( int $member_id, int $course_id ): array {
		$unmet = array();
		foreach ( $this->prerequisites->required_course_ids( $course_id ) as $required_course_id ) {
			if ( ! $this->course_complete( $member_id, $required_course_id ) ) {
				$unmet[] = $required_course_id;
			}
		}

		return $unmet;
	}

	/**
	 * Has the Member completed every published lesson of a course? An empty course
	 * (no published lessons) is treated as complete — see the class docblock.
	 */
	private function course_complete( int $member_id, int $course_id ): bool {
		$total = $this->lessons->published_lesson_count( $course_id );
		if ( $total <= 0 ) {
			return true;
		}

		return $this->progress->completed_count( $member_id, $course_id ) >= $total;
	}
}
