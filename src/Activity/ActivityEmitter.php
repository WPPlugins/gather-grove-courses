<?php
/**
 * Ecosystem activity-stream emitter.
 *
 * @package GatherGrove\Courses\Activity
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Activity;

/**
 * Emits Courses' events onto the ecosystem-wide `gather_grove/activity` action —
 * the unified Member timeline every Gather Grove plugin publishes to and any
 * plugin can subscribe to (the Communities feed, Companion's activity summary,
 * the v2.0 Member Activity widget). Contract: `gather-grove-core`'s
 * `docs/activity-events.md` (§2 registry + §2.1 attendance bridge) +
 * `data-model.md` §3.3 (payload shape).
 *
 * Courses owns four **shared-entity** kinds (the domain is the entity, never a
 * `courses.` plugin prefix — activity-events.md §3 naming rules):
 *
 *   - `course.enrolled`     — subject `{ type: 'course', id }`, context `{ cohort_id?, enrollment_source }`
 *   - `lesson.completed`    — subject `{ type: 'lesson', id }`, context `{ course_id, completed_via, source_session_id?, source_booking_id? }`
 *   - `course.completed`    — subject `{ type: 'course', id }`, context `{ cohort_id?, lessons_total }`
 *   - `certificate.issued`  — subject `{ type: 'certificate', id }`, context `{ course_id, template }` (ADR 0011)
 *
 * …and emits one **Booking-namespaced** kind it does not own:
 *
 *   - `session.recording_watched` — subject `{ type: 'session', id }`, context `{ course_lesson_id, course_id }`
 *
 * That is deliberate, and `bundle-handshakes.md` §2.4 step 7 says so in as many
 * words: the act-of-watching is a Booking event (the subject is a Booking
 * Session), Courses just happens to be the trigger location, so the kind keeps
 * the `session.` domain even though this file fires it. Do not "correct" it to
 * `course.*` — activity-events.md §3's naming rule is that the domain is the
 * shared entity, never the emitting plugin.
 *
 * `completed_via` is the event contract value (`attendance` / `recording` /
 * `manual`) and is distinct from the Progress-row storage column
 * `completion_source` (`live_session` / `recording_watched` / `manual`).
 * activity-events.md §2.1 maps `live_session → attendance`,
 * `recording_watched → recording`.
 *
 * Stateless — emission is `do_action`; this just shapes the payload. An
 * extraction candidate alongside the rest of the shared-service layer.
 */
final class ActivityEmitter {

	public const KIND_COURSE_ENROLLED    = 'course.enrolled';
	public const KIND_LESSON_COMPLETED   = 'lesson.completed';
	public const KIND_COURSE_COMPLETED   = 'course.completed';
	public const KIND_CERTIFICATE_ISSUED = 'certificate.issued';

	/**
	 * Booking-namespaced (see the class docblock) — Courses is the emitter,
	 * Booking owns the `session.` domain. bundle-handshakes.md §2.4 step 7.
	 */
	public const KIND_SESSION_RECORDING_WATCHED = 'session.recording_watched';

	/**
	 * Emit `course.enrolled`.
	 *
	 * @param int      $member_id         Subject Member (wp_gg_members.id).
	 * @param int      $course_id         The course (gg_course post ID).
	 * @param string   $enrollment_source One of: product_purchase, cohort_auto, application, self_enroll, manual, import.
	 * @param int|null $cohort_id         Cohort when the enrollment is cohort-scoped.
	 * @param string   $occurred_at       Event time as a UTC MySQL datetime.
	 */
	public function course_enrolled( int $member_id, int $course_id, string $enrollment_source, ?int $cohort_id, string $occurred_at ): void {
		$context = array( 'enrollment_source' => $enrollment_source );
		if ( null !== $cohort_id ) {
			$context['cohort_id'] = $cohort_id;
		}

		$this->dispatch( self::KIND_COURSE_ENROLLED, $member_id, 'course', $course_id, $occurred_at, $context );
	}

	/**
	 * Emit `lesson.completed`.
	 *
	 * @param int      $member_id    Subject Member (wp_gg_members.id).
	 * @param int      $lesson_id    The completed lesson.
	 * @param int      $course_id    The lesson's course.
	 * @param string   $completed_via attendance / recording / manual.
	 * @param int|null $source_session_id Provenance session for auto-completions.
	 * @param string   $occurred_at  Event time as a UTC MySQL datetime.
	 */
	public function lesson_completed( int $member_id, int $lesson_id, int $course_id, string $completed_via, ?int $source_session_id, string $occurred_at ): void {
		$context = array(
			'course_id'     => $course_id,
			'completed_via' => $completed_via,
		);
		if ( null !== $source_session_id ) {
			$context['source_session_id'] = $source_session_id;
		}

		$this->dispatch( self::KIND_LESSON_COMPLETED, $member_id, 'lesson', $lesson_id, $occurred_at, $context );
	}

	/**
	 * Emit `course.completed`.
	 *
	 * @param int      $member_id     Subject Member (wp_gg_members.id).
	 * @param int      $course_id     The completed course.
	 * @param int      $lessons_total Number of lessons in the course.
	 * @param int|null $cohort_id     Cohort when cohort-scoped.
	 * @param string   $occurred_at   Event time as a UTC MySQL datetime.
	 */
	public function course_completed( int $member_id, int $course_id, int $lessons_total, ?int $cohort_id, string $occurred_at ): void {
		$context = array( 'lessons_total' => $lessons_total );
		if ( null !== $cohort_id ) {
			$context['cohort_id'] = $cohort_id;
		}

		$this->dispatch( self::KIND_COURSE_COMPLETED, $member_id, 'course', $course_id, $occurred_at, $context );
	}

	/**
	 * Emit `certificate.issued` (ADR 0011 §7). Fired by the issuer on a fresh
	 * issuance only — issuance is idempotent per (member, course), so a
	 * re-completion re-emits nothing. The subject is the credential row id; the
	 * verification UUID deliberately does not ride the event.
	 *
	 * @param int    $member_id      Subject Member (wp_gg_members.id).
	 * @param int    $certificate_id The issued credential row.
	 * @param int    $course_id      The completed course.
	 * @param string $template       Template slug the credential was issued with.
	 * @param string $occurred_at    Event time as a UTC MySQL datetime.
	 */
	public function certificate_issued( int $member_id, int $certificate_id, int $course_id, string $template, string $occurred_at ): void {
		$context = array(
			'course_id' => $course_id,
			'template'  => $template,
		);

		$this->dispatch( self::KIND_CERTIFICATE_ISSUED, $member_id, 'certificate', $certificate_id, $occurred_at, $context );
	}

	/**
	 * Emit `session.recording_watched` — the Member completed a live lesson by
	 * watching its session recording instead of attending (bundle-handshakes.md
	 * §2.4 step 7; the "missed class? watch the recording" flow).
	 *
	 * Pairs with `lesson.completed` (`completed_via: 'recording'`) exactly the way
	 * Booking's `session.attended` pairs with it on the attendance bridge
	 * (activity-events.md §2.1): the timeline reads "watched Week 4's recording" →
	 * "completed Lesson 4", and neither emission *causes* the completion.
	 *
	 * Fired only on a real transition to `completion_source = 'recording_watched'`,
	 * so a member re-watching an already-complete lesson re-emits nothing (the §4
	 * natural-key idempotency rule). The subject is the recorded **Session**, so
	 * with no resolvable session id there is no event to emit at all.
	 *
	 * @param int    $member_id   Subject Member (wp_gg_members.id).
	 * @param int    $session_id  The recorded Booking Session that was watched.
	 * @param int    $lesson_id   The lesson the recording completed.
	 * @param int    $course_id   That lesson's course.
	 * @param string $occurred_at Event time as a UTC MySQL datetime.
	 */
	public function session_recording_watched( int $member_id, int $session_id, int $lesson_id, int $course_id, string $occurred_at ): void {
		if ( $session_id <= 0 ) {
			return; // No subject ⇒ no event (activity-events.md §1, missing required field).
		}

		$context = array(
			'course_lesson_id' => $lesson_id,
			'course_id'        => $course_id,
		);

		$this->dispatch( self::KIND_SESSION_RECORDING_WATCHED, $member_id, 'session', $session_id, $occurred_at, $context );
	}

	/**
	 * Fire the canonical `gather_grove/activity` action.
	 *
	 * @param array<string, mixed> $context
	 */
	private function dispatch( string $kind, int $member_id, string $subject_type, int $subject_id, string $occurred_at, array $context ): void {
		if ( $member_id <= 0 ) {
			return;
		}

		/**
		 * The ecosystem-wide Member activity stream (canonical in
		 * `gather-grove-core/docs/activity-events.md`). Fire-and-forget;
		 * subscribers treat unknown kinds as inert.
		 *
		 * @param array{member_id:int, kind:string, subject:array{type:string,id:int}, occurred_at:string, context:array<string,mixed>} $event
		 */
		do_action(
			'gather_grove/activity',
			array(
				'member_id'   => $member_id,
				'kind'        => $kind,
				'subject'     => array(
					'type' => $subject_type,
					'id'   => $subject_id,
				),
				'occurred_at' => self::to_iso8601( $occurred_at ),
				'context'     => $context,
			)
		);
	}

	/**
	 * Convert a UTC MySQL datetime (`Y-m-d H:i:s`) to ISO-8601 with a `Z` suffix,
	 * the shape activity-events.md §1 mandates. Falls back to "now" (UTC) for an
	 * empty/unparseable input rather than emitting a broken stamp.
	 */
	private static function to_iso8601( string $mysql_utc ): string {
		$ts = '' !== $mysql_utc ? strtotime( $mysql_utc . ' UTC' ) : false;
		if ( false === $ts ) {
			$ts = time();
		}
		return gmdate( 'Y-m-d\TH:i:s\Z', $ts );
	}
}
