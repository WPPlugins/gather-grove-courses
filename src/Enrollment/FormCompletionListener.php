<?php
/**
 * Form submission → lesson completion.
 *
 * @package GatherGrove\Courses\Enrollment
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Enrollment;

use GatherGrove\Courses\Gating\LessonGate;
use GatherGrove\Courses\Lessons\LessonRepository;
use GatherGrove\Courses\Progress\CompletionService;
use GatherGrove\Courses\Support\MemberContext;
use GatherGrove\Courses\Support\Sanitizer;

/**
 * The Courses subscriber to Forms' `gather_grove/forms/entry_created` hook — the
 * context-aware ecosystem hook siblings listen on. Hook payloads only; `$form` is
 * opaque and read via a duck-typed `uuid()`, never as a Forms class.
 *
 * Completes the lesson a form was embedded in when that form block is marked
 * `completes_lesson` ({@see \GatherGrove\Courses\Lessons\LessonContentSanitizer}).
 * Per-block opt-in by design: a terminal survey finishes the lesson, a mid-lesson
 * reflection prompt does not.
 *
 * ## Trust boundary
 *
 * The placement context riding on a submission is **client-supplied telemetry**
 * (Forms' `PlacementContext` docblock is explicit about this) — a hostile client
 * can post any `course_lesson_id` it likes. So the claimed lesson is never
 * trusted on its own: {@see self::block_completes_lesson()} re-reads the lesson's
 * own stored content and requires it to actually carry a `form` block whose
 * `form_uuid` is the form that was just submitted **and** whose
 * `completes_lesson` flag is set. A spoofed context therefore names a lesson that
 * does not embed that form, and nothing happens.
 *
 * Three further guards, in order:
 *
 *   1. **Live lessons are never auto-completed.** A `live_session_required`
 *      lesson completes by attendance (activity-events.md §2.1) — attending *is*
 *      the point, and a feedback form about the session must not stand in for it.
 *   2. **Access is required.** Completion routes through
 *      {@see AccessPolicy::can_complete()}, so a preview-lesson viewer who is not
 *      enrolled can submit the form but writes no Progress row — the same rule
 *      the player's self-mark path obeys.
 *   3. **Anonymous submissions do nothing.** No WP user ⇒ no Member ⇒ no
 *      progress to write. The entry is still stored by Forms as normal.
 *   4. **A locked lesson cannot be completed.** The same form is often reused
 *      across lessons, so a submission placed in an unlocked lesson could be
 *      replayed with the `course_lesson_id` of a drip-locked or
 *      prerequisite-locked sibling. Completion therefore re-checks
 *      {@see LessonGate::evaluate()} exactly as the REST self-mark and the quiz
 *      grader do — an enrolled member is not the same as an unlocked lesson.
 *
 * Completion itself is single-sourced through {@see CompletionService}, so course
 * completion detection, the activity event and certificate issuance behave
 * identically to every other completion path.
 */
final class FormCompletionListener {

	/**
	 * Progress-row `completion_source` for this path. Maps to the
	 * `completed_via: 'form'` activity value in {@see CompletionService}.
	 */
	public const COMPLETION_SOURCE = 'form_submitted';

	public function __construct(
		private readonly LessonRepository $lessons,
		private readonly CompletionService $completion,
		private readonly AccessPolicy $access,
		private readonly MemberContext $members,
		private readonly Sanitizer $sanitizer,
		private readonly LessonGate $gate
	) {}

	public function register_hooks(): void {
		add_action( 'gather_grove/forms/entry_created', array( $this, 'on_entry_created' ), 10, 4 );
	}

	/**
	 * @param object               $form           Forms' Form object — opaque here; only uuid() is read.
	 * @param string               $entry_uuid     The stored entry (unused; completion is per-lesson, not per-entry).
	 * @param array<string, mixed> $sanitized      Validated values (unused).
	 * @param array<string, mixed> $stored_context Placement context as persisted — UNTRUSTED, see class docblock.
	 */
	public function on_entry_created( object $form, string $entry_uuid, array $sanitized, array $stored_context ): void {
		unset( $entry_uuid, $sanitized );

		if ( ! method_exists( $form, 'uuid' ) ) {
			return;
		}

		$lesson_id = absint( $stored_context['course_lesson_id'] ?? 0 );
		if ( $lesson_id <= 0 ) {
			return;
		}

		$member_id = $this->members->current_member_id();
		if ( $member_id <= 0 ) {
			return; // Anonymous submission — nothing to attribute progress to.
		}

		$lesson = $this->lessons->find( $lesson_id );
		if ( null === $lesson ) {
			return;
		}

		// Attendance owns live lessons; a form never stands in for being there.
		if ( 1 === (int) $lesson['live_session_required'] ) {
			return;
		}

		if ( ! $this->block_completes_lesson( $lesson, (string) $form->uuid() ) ) {
			return;
		}

		$course_id = (int) $lesson['course_id'];
		if ( ! $this->access->can_complete( $member_id, $course_id ) ) {
			return;
		}

		// Drip / prerequisite gate (ADR 0009): a form embedded in an unlocked
		// lesson must not complete a locked one the client merely named.
		if ( ! $this->gate->evaluate( $member_id, $lesson_id )->unlocked ) {
			return;
		}

		$this->completion->complete( $member_id, $lesson_id, $course_id, self::COMPLETION_SOURCE );
	}

	/**
	 * Does this lesson genuinely embed the submitted form as a completing block?
	 * The authority is the lesson's own stored content — never the submission's
	 * claim. Reads the v2 block list directly (a v1 payload cannot contain a form
	 * block, so no migration is needed to answer this).
	 *
	 * @param array{content_json:?string} $lesson    The lesson row.
	 * @param string                      $form_uuid The submitted form's uuid.
	 */
	private function block_completes_lesson( array $lesson, string $form_uuid ): bool {
		if ( '' === $form_uuid || null === $lesson['content_json'] ) {
			return false;
		}

		$content = $this->sanitizer->json( (string) $lesson['content_json'] );
		if ( ! is_array( $content ) ) {
			return false;
		}

		$blocks = is_array( $content['blocks'] ?? null ) ? $content['blocks'] : array();
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) || 'form' !== ( $block['type'] ?? '' ) ) {
				continue;
			}

			$data = is_array( $block['data'] ?? null ) ? $block['data'] : array();
			if ( (string) ( $data['form_uuid'] ?? '' ) !== $form_uuid ) {
				continue;
			}

			if ( (bool) ( $data['completes_lesson'] ?? false ) ) {
				return true;
			}
		}

		return false;
	}
}
