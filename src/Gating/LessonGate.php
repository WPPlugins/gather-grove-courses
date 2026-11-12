<?php
/**
 * Lesson-availability resolver — drip + module prerequisites (ADR 0009).
 *
 * @package GatherGrove\Courses\Gating
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Gating;

use GatherGrove\Courses\Enrollment\CohortRepository;
use GatherGrove\Courses\Enrollment\EnrollmentRepository;
use GatherGrove\Courses\Lessons\LessonRepository;
use GatherGrove\Courses\Modules\ModuleRepository;
use GatherGrove\Courses\Progress\ProgressRepository;
use GatherGrove\Courses\Support\Clock;

/**
 * Answers the **availability** question (ADR 0009 §1): given a Member who already
 * *has* the course (that is `AccessPolicy`'s job, unchanged), is a specific lesson
 * unlocked *right now*? Two things can lock it:
 *
 *   - **Drip** — cohort-scoped lesson release (§3): `calendar` (date math off the
 *     cohort start), `enrollment_relative` (off the Member's enrollment date), or
 *     `attendance_relative` (the moat — a week unlocks once the Member has attended
 *     *or watched the recording of* that week's live session). A self-paced Member
 *     (no cohort) gets no drip unless they opt into a personal cadence
 *     (`enrollments.drip_interval_days`, ADR 0009 §5).
 *   - **Module prerequisite** — a lesson is locked while its module's prerequisite
 *     module is incomplete (§4, linear unlock). This applies regardless of cohort.
 *
 * Preview lessons and holders of `gg_manage_courses` see everything unlocked
 * (builder + the drip-preview tool). A completed lesson is never re-locked.
 *
 * The **drip clock is injected** ({@see Clock}) so the admin drip-preview is the
 * same code path with a frozen `now` (§2). `attendance_relative` reuses the
 * already-live `gather_grove/booking/attendance_recorded` bridge and the existing
 * `lessons.cohort_position` column — no new keying mechanism, and it never
 * re-drives completion (the §3.1 bridge owns that), so progress can't double-fire.
 *
 * Final say is the house-pattern filter {@see self::UNLOCK_FILTER}.
 */
final class LessonGate {

	/**
	 * Filter: final say on whether a lesson is unlocked for a Member.
	 * ( bool $unlocked, int $member_id, int $lesson_id )
	 */
	public const UNLOCK_FILTER = 'gather_grove/courses/lesson_unlocked';

	/**
	 * Filter: whether the viewer bypasses the gate entirely (every lesson
	 * unlocked). Defaults to the manage-courses capability. The drip preview
	 * suppresses it (returns false) so an admin can render a real *member's* view
	 * rather than the all-unlocked manager view (ADR 0009 §6).
	 * ( bool $bypass, int $member_id, int $course_id )
	 */
	public const BYPASS_FILTER = 'gather_grove/courses/gate_bypass';


	/**
	 * Capability whose holders bypass the gate entirely (builder + drip preview).
	 */
	public const MANAGE_CAP = 'gg_manage_courses';

	public function __construct(
		private readonly LessonRepository $lessons,
		private readonly ModuleRepository $modules,
		private readonly EnrollmentRepository $enrollments,
		private readonly CohortRepository $cohorts,
		private readonly ProgressRepository $progress,
		private readonly Clock $clock,
	) {}

	/**
	 * Availability of a single lesson for a Member. Resolves the lesson's course
	 * and delegates to {@see self::evaluate_course()} (one course-scoped batch),
	 * keeping a single code path. A lesson the gate doesn't track because it is
	 * itself unpublished, or absent, is reported unlocked — the lesson's own
	 * publish state is not the gate's concern.
	 *
	 * 🚨 **A published lesson in a drafted module is locked** (reason
	 * `unpublished`). {@see LessonRepository::gate_rows()} leaves a drafted
	 * module out, so the course map has no entry for its lessons — and the old
	 * "untracked ⇒ unlocked" fallback handed a member who had the lesson's URL
	 * or UUID the whole lesson, with drip and prerequisites never consulted
	 * (the player opens any published lesson by UUID; the REST completion,
	 * watch-state, step-check and quiz paths all ask this method). The manager
	 * / teaching bypass still opens it, so the builder and the author preview
	 * are unchanged. Not run through {@see self::UNLOCK_FILTER}: publishing a
	 * module is the studio's switch, not an availability rule to override.
	 */
	public function evaluate( int $member_id, int $lesson_id ): Availability {
		$lesson = $this->lessons->find_any_status( $lesson_id );
		if ( null === $lesson ) {
			return Availability::unlocked();
		}

		$course_id = $lesson['course_id'];
		$map       = $this->evaluate_course( $member_id, $course_id );
		if ( isset( $map[ $lesson_id ] ) ) {
			return $map[ $lesson_id ];
		}

		// Untracked yet published: its module is drafted (see gate_rows()).
		if ( 'published' === $lesson['status'] && ! $this->sees_all( $member_id, $course_id ) ) {
			return Availability::locked( 'unpublished' );
		}

		return Availability::unlocked();
	}

	/**
	 * Whether the viewer bypasses the gate (every lesson unlocked): a course
	 * manager by default, through {@see self::BYPASS_FILTER} (teaching access
	 * widens it; the drip and author "member view" previews switch it off).
	 */
	private function sees_all( int $member_id, int $course_id ): bool {
		return (bool) apply_filters( self::BYPASS_FILTER, current_user_can( self::MANAGE_CAP ), $member_id, $course_id );
	}

	/**
	 * Availability of every published lesson in a course for a Member, as
	 * `lesson_id => Availability`. One batch of reads (gate rows, completed map,
	 * module prereqs, enrollment context, cohort) so nav rendering is O(1) queries.
	 *
	 * @return array<int, Availability>
	 */
	public function evaluate_course( int $member_id, int $course_id ): array {
		$rows = $this->lessons->gate_rows( $course_id );
		if ( array() === $rows ) {
			return array();
		}

		// Any course manager sees the unlocked course — but the drip preview
		// suppresses this (BYPASS_FILTER → false) so it can render a member's view.
		$sees_all = $this->sees_all( $member_id, $course_id );

		$completed   = $this->progress->completed_lesson_map( $member_id, $course_id );
		$prereq_map  = $this->modules->prerequisite_map( $course_id );
		$by_module   = $this->index_by_module( $rows );
		$module_done = array();

		// A time-based release rule for this Member's enrollment, when one applies
		// (null: every lesson past its prerequisites is available).
		$release_rule = null;
		

		$result = array();
		foreach ( $rows as $row ) {
			$lesson_id = $row['id'];
			$decided   = $this->decide(
				$row,
				$sees_all,
				$completed,
				$prereq_map,
				$by_module,
				$module_done,
				$release_rule
			);

			/**
			 * Final say on whether a lesson is unlocked for a Member. Lets a studio
			 * (or the attendance/cohort owner) override the computed state without
			 * touching the resolver.
			 *
			 * @param bool $unlocked  Resolved unlock state.
			 * @param int  $member_id The Member (wp_gg_members.id).
			 * @param int  $lesson_id The lesson.
			 */
			$filtered = (bool) apply_filters( self::UNLOCK_FILTER, $decided->unlocked, $member_id, $lesson_id );

			if ( $filtered === $decided->unlocked ) {
				$result[ $lesson_id ] = $decided;
			} elseif ( $filtered ) {
				$result[ $lesson_id ] = Availability::unlocked();
			} else {
				$result[ $lesson_id ] = new Availability( false, $decided->reason, $decided->unlocks_at );
			}
		}

		return $result;
	}

	/**
	 * Where a Member's class is: the id of the last lesson their cohort's
	 * schedule has released, or null when there is no class to keep pace with.
	 *
	 * Answers "Your class is currently at Lesson N" on the library's Continue
	 * strip and the Next-Lesson Hero. It is the cohort's schedule, not this
	 * Member's progress: two members of one cohort get the same answer.
	 *
	 * Only a **calendar** cohort has one. `enrollment_relative` drips each
	 * member on their own clock (there is no shared "where the class is"), and
	 * `attendance_relative` has no dates to read. Also null: no cohort, drip not
	 * has released every lesson (nothing left to pace against). "Last" is the
	 * highest released schedule position, so a week that releases several
	 * lessons puts the class at that week's last one.
	 */
	public function class_lesson_id( int $member_id, int $course_id ): ?int {
		$lesson_id = null;
		

		return $lesson_id;
	}

	/**
	 * The pure frontier rule behind {@see self::class_lesson_id()}: among the
	 * lessons on the schedule (a `cohort_position`) whose release time has
	 * passed, the one at the highest position; within one position, the last
	 * row (rows come in module, then lesson order). Null before the first
	 * release and once every scheduled lesson is out.
	 *
	 * @param list<array{id:int, cohort_position:?int}> $rows      Gate rows.
	 * @param int                                       $anchor    The cohort start, Unix time.
	 * @param int                                       $interval  Days between positions.
	 * @param int                                       $now       Unix time.
	 */
	public static function class_frontier( array $rows, int $anchor, int $interval, int $now ): ?int {
		$frontier  = null;
		$at        = -1;
		$scheduled = 0;
		$released  = 0;

		foreach ( $rows as $row ) {
			if ( null === ( $row['cohort_position'] ?? null ) ) {
				continue;
			}
			$position = (int) $row['cohort_position'];
			++$scheduled;
			if ( $anchor + ( $position * $interval * DAY_IN_SECONDS ) <= $now ) {
				++$released;
				if ( $position >= $at ) {
					$at       = $position;
					$frontier = (int) $row['id'];
				}
			}
		}

		return ( null === $frontier || $released === $scheduled ) ? null : $frontier;
	}

	/**
	 * The core per-lesson decision, before the filter. Precedence: preview and
	 * manager bypass → already-completed (never re-lock) → module prerequisite →
	 * the release rule, when there is one.
	 *
	 * @param array{id:int, module_id:int, position:int, is_preview:int, live_session_required:int, cohort_position:?int} $row
	 * @param array<int, true>                                                                                            $completed
	 * @param array<int, int>                                                                                             $prereq_map  module_id => prerequisite_module_id.
	 * @param array<int, list<int>>                                                                                       $by_module   module_id => lesson ids.
	 * @param array<int, bool>                                                                                            $module_done  Memo, by reference.
	 * @param (callable(array): Availability)|null                                                                        $release_rule Time-based release, if any.
	 */
	private function decide(
		array $row,
		bool $sees_all,
		array $completed,
		array $prereq_map,
		array $by_module,
		array &$module_done,
		?callable $release_rule
	): Availability {
		if ( $sees_all || 1 === $row['is_preview'] || isset( $completed[ $row['id'] ] ) ) {
			return Availability::unlocked();
		}

		// Module prerequisite (structural) before drip (temporal).
		$prereq_module_id = $prereq_map[ $row['module_id'] ] ?? 0;
		if ( $prereq_module_id > 0 && ! $this->module_complete( $prereq_module_id, $by_module, $completed, $module_done ) ) {
			return Availability::locked( 'prereq' );
		}

		return null === $release_rule ? Availability::unlocked() : $release_rule( $row );
	}

	/**
	 * Is a module complete for the Member — every published lesson in it done? A
	 * module with no published lessons is vacuously complete (a prerequisite
	 * pointing at an empty module is not a barrier). Memoized in `$module_done`.
	 *
	 * @param array<int, list<int>> $by_module   module_id => lesson ids.
	 * @param array<int, true>      $completed
	 * @param array<int, bool>      $module_done Memo, by reference.
	 */
	private function module_complete( int $module_id, array $by_module, array $completed, array &$module_done ): bool {
		if ( isset( $module_done[ $module_id ] ) ) {
			return $module_done[ $module_id ];
		}

		$done = true;
		foreach ( $by_module[ $module_id ] ?? array() as $lesson_id ) {
			if ( ! isset( $completed[ $lesson_id ] ) ) {
				$done = false;
				break;
			}
		}

		$module_done[ $module_id ] = $done;

		return $done;
	}

	/**
	 * Group lesson ids by their module.
	 *
	 * @param list<array{id:int, module_id:int}> $rows
	 * @return array<int, list<int>>
	 */
	private function index_by_module( array $rows ): array {
		$by_module = array();
		foreach ( $rows as $row ) {
			$by_module[ $row['module_id'] ][] = $row['id'];
		}

		return $by_module;
	}
}
