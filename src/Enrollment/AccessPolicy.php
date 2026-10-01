<?php
/**
 * Course / lesson access authorization.
 *
 * @package GatherGrove\Courses\Enrollment
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Enrollment;

/**
 * The single authority for "may this Member view this course / lesson". Both the
 * page renderer **and** the REST layer call it — lesson access is checked in two
 * places by design (courses-spec §9: a Lesson request for a non-enrolled Member
 * returns 403 from the renderer, not merely hidden from the nav).
 *
 * Access is granted when **any** of these hold:
 *
 *   1. The Member has an active enrollment row for the course
 *      (`EnrollmentRepository::has_active`).
 *   2. The all-access seam grants it — the `library_full` membership tier
 *      (Appendix A.3) grants the whole library with **no per-course enrollment
 *      rows**, resolved at read time off the Member's active Products. That
 *      resolution depends on the Product layer, so it is exposed as a filter the
 *      access layer can wire without this class coupling to it:
 *        gather_grove/courses/member_has_library_access ( bool $has, int $member_id )
 *   3. (Lesson only) the lesson is flagged `is_preview` — a non-enrolled visitor,
 *      even anonymous, may view preview lessons (open-question §6, tentative-yes).
 *   4. The Member **teaches** the course — they are its instructor of record
 *      ({@see TeachingAccess}). View only: no enrollment row, and no
 *      completion (see below).
 *
 * The boolean course gate is additionally filterable via
 * `gather_grove/courses/can_enroll`-adjacent custom logic through
 * {@see self::COURSE_ACCESS_FILTER}, so studios can express bespoke grants
 * (bundles, comps) without a schema change.
 *
 * Completing a lesson requires *real* access (1 or 2) — preview-only viewers
 * and teaching-only viewers cannot write progress. See {@see self::can_complete()}.
 */
final class AccessPolicy {

	/**
	 * Filter: final say on whether a Member may view a course.
	 * ( bool $can_view, int $member_id, int $course_id )
	 */
	public const COURSE_ACCESS_FILTER = 'gather_grove/courses/can_view_course';

	/**
	 * Filter: the `library_full` all-access resolution (Appendix A.3).
	 * ( bool $has_library_access, int $member_id )
	 */
	public const LIBRARY_ACCESS_FILTER = 'gather_grove/courses/member_has_library_access';

	public function __construct(
		private readonly EnrollmentRepository $enrollments,
		private readonly ?TeachingAccess $teaching = null
	) {}

	/**
	 * May this Member view the course shell (player, full lesson list)? Preview
	 * lessons sit outside this gate — see {@see self::can_view_lesson()}.
	 */
	public function can_view_course( int $member_id, int $course_id ): bool {
		$has_access = $this->is_learner( $member_id, $course_id ) || $this->teaches( $member_id, $course_id );

		return $this->final_say( $has_access, $member_id, $course_id );
	}

	/**
	 * Does this Member teach this course (its instructor of record)?
	 */
	public function teaches( int $member_id, int $course_id ): bool {
		return null !== $this->teaching && $this->teaching->teaches( $member_id, $course_id );
	}

	/**
	 * Is this Member in the course ONLY as its teacher — they may open it, but
	 * nothing they do in it is progress? The player uses this to swap the
	 * mark-complete control for a plain note instead of offering a button the
	 * server would refuse.
	 *
	 * Cheapest-first: the teaching check is one cached meta read and is false
	 * for nearly everyone, so the learner check only runs for teachers.
	 */
	public function is_teaching_only( int $member_id, int $course_id ): bool {
		return $this->teaches( $member_id, $course_id ) && ! $this->can_complete( $member_id, $course_id );
	}

	/**
	 * Learner access: an active enrollment, or the all-access tier.
	 */
	private function is_learner( int $member_id, int $course_id ): bool {
		return $member_id > 0 && (
			$this->enrollments->has_active( $member_id, $course_id )
			/**
			 * All-access library tier (Appendix A.3). Default false; the Product
			 * layer wires this to grant the whole library off `library_full`.
			 *
			 * @param bool $has_library_access Whether the Member holds all-access.
			 * @param int  $member_id          The Member (wp_gg_members.id).
			 */
			|| (bool) apply_filters( self::LIBRARY_ACCESS_FILTER, false, $member_id )
		);
	}

	private function final_say( bool $has_access, int $member_id, int $course_id ): bool {
		/**
		 * Final say on course view access. Lets studios express bespoke grants
		 * (bundles, comps, time-limited passes) without a schema change.
		 *
		 * @param bool $has_access Resolved access so far.
		 * @param int  $member_id  The Member (wp_gg_members.id); 0 = anonymous.
		 * @param int  $course_id  The course (gg_course post ID).
		 */
		return (bool) apply_filters( self::COURSE_ACCESS_FILTER, $has_access, $member_id, $course_id );
	}

	/**
	 * May this viewer see this specific lesson? True when they can view the course,
	 * or the lesson is a preview (open to non-enrolled, including anonymous).
	 *
	 * @param array{course_id:int, is_preview:int} $lesson A lesson row (LessonRepository::find()).
	 */
	public function can_view_lesson( int $member_id, array $lesson ): bool {
		if ( 1 === (int) ( $lesson['is_preview'] ?? 0 ) ) {
			return true;
		}

		return $this->can_view_course( $member_id, (int) $lesson['course_id'] );
	}

	/**
	 * May this Member mark progress on this course? Requires real access — a
	 * preview-only viewer can watch but cannot write a Progress row.
	 *
	 * 🔑 **Learner access only — teaching does not count.** This is exactly
	 * what `can_view_course()` answered before teaching existed (enrollment or
	 * all-access, then the same final-say filter), so every existing caller
	 * behaves as it did; only the teaching grant is left out. A teacher writes
	 * no Progress row, watch state, quiz completion or reflection, and so never
	 * shows up in anything that counts students.
	 */
	public function can_complete( int $member_id, int $course_id ): bool {
		return $this->final_say( $this->is_learner( $member_id, $course_id ), $member_id, $course_id );
	}
}
