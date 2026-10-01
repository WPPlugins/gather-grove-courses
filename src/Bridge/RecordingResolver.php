<?php
/**
 * Recording-watch → lesson complete: resolve the watchable recording for a
 * lesson (bundle-handshakes.md §2.4 — Pattern A; courses-spec-draft.md §3.2).
 *
 * @package GatherGrove\Courses\Bridge
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Bridge;

use wpdb;

/**
 * The read side of the "missed class? watch the recording" flow. Given a live
 * lesson, answers: is there a Session recording this Member is allowed to watch,
 * and where is it?
 *
 * **No coupling to Booking code.** The recording lives on the Booking-owned
 * `wp_gg_booking_sessions` table (the `recording_url` column Booking ships as
 * forward-compat schema — bundle-handshakes §2.4 readiness). This reads that
 * table directly — a table read, which the data-model §6.1 consumer contract
 * allows — never a Booking service class. If the table is absent (Booking
 * inactive), it degrades to `absent`, exactly like {@see AttendanceListener}.
 *
 * **Eligibility (`recording_policy`).** courses-spec §3.2 / handshakes §2.4:
 *   - `always_show`        — any Member who can view the course may watch.
 *   - `requires_attendance` — only Members who attended that Session.
 *   - `cohort_only`        — only Members in the Session's Cohort.
 *
 * Only `always_show` can be resolved from a table read without reaching into
 * Booking's attendance/cohort ownership. The other two are **denied by default**
 * and exposed through the {@see self::ELIGIBILITY_FILTER} read-side seam, so the
 * attendance/cohort owner grants them at read time with zero call-site change —
 * the same frozen-but-not-yet-implemented-contract pattern as the ADR-0004
 * player seams. Honor the seam; don't make this class read Booking attendance.
 *
 * The course-view gate (AccessPolicy) is the caller's responsibility and is
 * assumed already satisfied for `always_show` — this resolves recording
 * eligibility, not course access.
 */
final class RecordingResolver {

	/**
	 * Filter: may this Member watch this Session's recording under the lesson's
	 * `recording_policy`? Default is true only for `always_show`; the attendance
	 * / cohort owner wires the real check for `requires_attendance` / `cohort_only`.
	 *
	 * ( bool $eligible, int $member_id, int $session_id, string $recording_policy )
	 */
	public const ELIGIBILITY_FILTER = 'gather_grove/courses/recording_eligible';

	public function __construct( private readonly wpdb $wpdb ) {}

	/**
	 * The recording state for a (lesson, member) pair:
	 *
	 *   - `available`  — a recording exists and the Member may watch it; `url` set.
	 *   - `ineligible` — a recording exists but the Member is not eligible per
	 *                    `recording_policy`; `url` empty.
	 *   - `absent`     — no recording for this lesson (or Booking inactive);
	 *                    `url` empty, `session_id` 0.
	 *
	 * @return array{state:string, session_id:int, url:string}
	 */
	public function recording_state( int $lesson_id, int $member_id, string $recording_policy ): array {
		$recording = $this->find_for_lesson( $lesson_id );
		if ( null === $recording ) {
			return array(
				'state'      => 'absent',
				'session_id' => 0,
				'url'        => '',
			);
		}

		if ( ! $this->member_is_eligible( $member_id, $recording['session_id'], $recording_policy ) ) {
			return array(
				'state'      => 'ineligible',
				'session_id' => $recording['session_id'],
				'url'        => '',
			);
		}

		return array(
			'state'      => 'available',
			'session_id' => $recording['session_id'],
			'url'        => $recording['url'],
		);
	}

	/**
	 * The most recent Session linked to this lesson that has a recording, or null
	 * when none exists (or the Booking table/column is absent). Reads the
	 * Booking-owned table, never Booking's code (data-model §6.1 consumer contract).
	 *
	 * @return array{session_id:int, url:string}|null
	 */
	public function find_for_lesson( int $lesson_id ): ?array {
		$wpdb  = $this->wpdb;
		$table = $wpdb->prefix . 'gg_booking_sessions';

		// Guard: the Booking table may not exist (Booking inactive). Existence probe
		// mirrors AttendanceListener. The `recording_url` column ships in the same
		// Booking migration as the table, so a present table always has the column.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- cross-plugin table existence probe; LIKE value parameterized.
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( $table !== $exists ) {
			return null;
		}

		// Highest id = most recently created Session — the latest recording wins
		// when a lesson maps to several sessions (e.g. successive cohort runs).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Booking-owned table read (data-model §6.1); table is a trusted internal value; id parameterized.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, recording_url FROM %i WHERE course_lesson_id = %d AND recording_url IS NOT NULL AND recording_url <> '' ORDER BY id DESC LIMIT 1",
				$table,
				$lesson_id
			),
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			return null;
		}

		return array(
			'session_id' => (int) $row['id'],
			'url'        => (string) $row['recording_url'],
		);
	}

	/**
	 * Default eligibility + the read-side seam. `always_show` is true off a course
	 * read; `requires_attendance` / `cohort_only` are false until a resolver wired
	 * to {@see self::ELIGIBILITY_FILTER} grants them.
	 */
	private function member_is_eligible( int $member_id, int $session_id, string $recording_policy ): bool {
		$default = 'always_show' === $recording_policy;

		/**
		 * Final say on recording eligibility (courses-spec §3.2). Lets the
		 * attendance/cohort owner resolve `requires_attendance` / `cohort_only`
		 * without Courses coupling to Booking attendance data.
		 *
		 * @param bool   $eligible         Resolved eligibility so far.
		 * @param int    $member_id        The viewing Member (wp_gg_members.id).
		 * @param int    $session_id       The Session that holds the recording.
		 * @param string $recording_policy always_show / requires_attendance / cohort_only.
		 */
		return (bool) apply_filters( self::ELIGIBILITY_FILTER, $default, $member_id, $session_id, $recording_policy );
	}
}
