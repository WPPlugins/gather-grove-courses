<?php
/**
 * The single place a lesson becomes "complete".
 *
 * @package GatherGrove\Courses\Progress
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Progress;

use GatherGrove\Courses\Activity\ActivityEmitter;
use GatherGrove\Courses\Enrollment\AccessPolicy;
use GatherGrove\Courses\Lessons\LessonRepository;
use GatherGrove\Courses\Support\Logger;

/**
 * Owns the full "mark a lesson complete" sequence so **every** completion path —
 * the live-attendance bridge (§3.1), the recording-watch / manual mark from the
 * player (§3.2), and admin manual marks — produces identical side effects:
 *
 *   1. Upsert the Progress row to `completed` (idempotent — a repeat is a no-op).
 *   2. Fire `gather_grove/courses/lesson_completed` (courses-spec §5.1).
 *   3. Emit the `lesson.completed` activity event (activity-events.md §2.1) —
 *      preceded by `session.recording_watched` when the source is a recording
 *      watch (bundle-handshakes.md §2.4 step 7).
 *   4. If that was the course's last lesson, fire
 *      `gather_grove/courses/course_completed` + the `course.completed` activity.
 *
 * Before this existed the bridge inlined steps 1–3 and never detected course
 * completion; routing both paths through here closes that gap and guarantees the
 * §3.1/§3.2 contracts stay byte-identical.
 *
 * **`completion_source` vs `completed_via`** (the distinction the contracts are
 * emphatic about — CLAUDE.md, activity-events.md §2.1): the caller supplies the
 * Progress-row storage value (`live_session` / `recording_watched` / `manual`);
 * this service maps it to the activity event's `completed_via`
 * (`attendance` / `recording` / `manual`). The taxonomy lives here, once.
 */
final class CompletionService {

	/**
	 * Progress-row `completion_source` → activity-event `completed_via`
	 * (activity-events.md §2.1). The only place the mapping is encoded.
	 *
	 * @var array<string, string>
	 */
	private const VIA_BY_SOURCE = array(
		'live_session'      => 'attendance',
		'recording_watched' => 'recording',
		'manual'            => 'manual',
		// A graded, evidenced completion — distinct from 'manual' ("clicked done").
		// Added in lockstep with activity-events.md §2.1 (ADR 0010 §2); no column
		// widening — `completion_source` is already VARCHAR(20).
		'quiz'              => 'quiz',
		// The Member completed the lesson by submitting a form embedded in it and
		// marked `completes_lesson` (Courses issue #22). Added in lockstep with
		// activity-events.md §2.1, exactly as `quiz` was; no column widening —
		// `completion_source` is already VARCHAR(20).
		'form_submitted'    => 'form',
		// The Member watched the lesson's own media to its authored threshold
		// (native-media-player kickoff D6/D12). Distinct from `recording_watched`,
		// which is the §3.2 "missed the live class" path and must stay separable in
		// the ledger — a live lesson's recording panel is never watch-gated (D11).
		// Added in lockstep with activity-events.md §2.1; still no column widening.
		'media_watched'     => 'media',
	);

	public function __construct(
		private readonly ProgressRepository $progress,
		private readonly LessonRepository $lessons,
		private readonly ActivityEmitter $activity,
		private readonly AccessPolicy $access,
		private readonly Logger $logger,
	) {}

	/**
	 * Mark a lesson complete for a Member. Returns true when the lesson actually
	 * transitioned to complete on this call, false when it was already complete
	 * (so callers stay idempotent and don't re-emit).
	 *
	 * @param int      $member_id         The Member (wp_gg_members.id).
	 * @param int      $lesson_id         The completed lesson.
	 * @param int      $course_id         The lesson's course (gg_course post ID).
	 * @param string   $completion_source Progress-row source: live_session / recording_watched / manual / quiz / form_submitted / media_watched.
	 * @param int|null $source_session_id Provenance Session for attendance/recording completions.
	 */
	public function complete( int $member_id, int $lesson_id, int $course_id, string $completion_source, ?int $source_session_id = null ): bool {
		if ( $member_id <= 0 || $lesson_id <= 0 || $course_id <= 0 ) {
			return false;
		}

		// Belt-and-brace on the choke point (§9). A `quiz` completion is always
		// self-serve (only GradingService emits it), so a non-enrolled member
		// must never reach a recorded completion this way even if a future caller
		// bypasses GradingService's own gate. Deliberately scoped to `quiz`:
		// `manual` is shared with the admin `gg_manage_enrollments` override and
		// attendance/backfill flows run for members who are already enrolled, so
		// a blanket check here would break those trusted paths.
		if ( 'quiz' === $completion_source && ! $this->access->can_complete( $member_id, $course_id ) ) {
			$this->logger->warning(
				'Quiz completion refused: member lacks course access',
				array(
					'lesson_id' => $lesson_id,
					'course_id' => $course_id,
				)
			);

			return false;
		}

		if ( ! isset( self::VIA_BY_SOURCE[ $completion_source ] ) ) {
			// Defensive: an unknown source would emit an off-contract activity
			// value. Fall back to 'manual' and note it rather than poison the bus.
			$this->logger->warning(
				'Unknown completion_source; defaulting to manual',
				array(
					'lesson_id' => $lesson_id,
					'source'    => $completion_source,
				)
			);
			$completion_source = 'manual';
		}

		$transitioned = $this->progress->complete( $member_id, $lesson_id, $course_id, $completion_source );
		if ( ! $transitioned ) {
			return false; // Already complete — stay idempotent, don't re-emit.
		}

		$completed_via = self::VIA_BY_SOURCE[ $completion_source ];
		$now           = gmdate( 'Y-m-d H:i:s' );

		$context = array(
			'course_id'     => $course_id,
			'completed_via' => $completed_via,
		);
		if ( null !== $source_session_id && $source_session_id > 0 ) {
			$context['source_session_id'] = $source_session_id;
		}

		/**
		 * Courses' own follow-up domain hook (courses-spec §5.1). Module/course
		 * completion fan-out and (later) certificate issuance hang off this.
		 *
		 * @param int                  $member_id The Member.
		 * @param int                  $lesson_id The completed lesson.
		 * @param array<string, mixed> $context   course_id, completed_via, source_session_id?.
		 */
		do_action( 'gather_grove/courses/lesson_completed', $member_id, $lesson_id, $context );

		// Timeline records (they ride alongside; never the control channel — §2.1).
		// The recording-watch event goes first so a feed sorted by insertion reads
		// cause-then-effect — "watched Week 4's recording" → "completed Lesson 4" —
		// the same pairing Booking's `session.attended` has with `lesson.completed`.
		if ( 'recording_watched' === $completion_source ) {
			$this->activity->session_recording_watched( $member_id, (int) $source_session_id, $lesson_id, $course_id, $now );
		}
		$this->activity->lesson_completed( $member_id, $lesson_id, $course_id, $completed_via, $source_session_id, $now );

		$this->maybe_complete_course( $member_id, $course_id, $now );

		return true;
	}

	/**
	 * Fire course completion once the Member has completed every published lesson.
	 * Runs only after a real lesson transition, so the equality is crossed exactly
	 * once — the natural idempotency key for `course.completed`.
	 */
	private function maybe_complete_course( int $member_id, int $course_id, string $now ): void {
		$total = $this->lessons->published_lesson_count( $course_id );
		if ( $total <= 0 ) {
			return;
		}

		if ( $this->progress->completed_count( $member_id, $course_id ) < $total ) {
			return;
		}

		$certificate_id = null;
		

		/**
		 * Course fully completed (courses-spec §5.1). Carries the id of the
		 * certificate issued for the completion, or null when none was issued.
		 *
		 * @param int      $member_id      The Member.
		 * @param int      $course_id      The completed course.
		 * @param int|null $certificate_id Issued certificate id.
		 */
		do_action( 'gather_grove/courses/course_completed', $member_id, $course_id, $certificate_id );

		$this->activity->course_completed( $member_id, $course_id, $total, null, $now );
	}
}
