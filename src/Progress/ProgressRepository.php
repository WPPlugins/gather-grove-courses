<?php
/**
 * Lesson-progress persistence.
 *
 * @package GatherGrove\Courses\Progress
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Progress;

use GatherGrove\Courses\Support\IdSet;
use wpdb;

/**
 * CRUD for `wp_gg_courses_progress` (Member ↔ Lesson, with state). The
 * highest-row-count table in the plugin.
 *
 * `member_id` FKs by convention to the core-owned `wp_gg_members.id`. The
 * internal `completion_source` column stores `live_session` / `recording_watched`
 * / `manual` — distinct from the `completed_via` value on the `lesson.completed`
 * activity event (activity-events.md §2.1).
 */
final class ProgressRepository {

	/**
	 * Fully-qualified table name (`{$wpdb->prefix}gg_courses_progress`).
	 *
	 * @var string
	 */
	private string $table;

	public function __construct( private readonly wpdb $wpdb ) {
		$this->table = $wpdb->prefix . 'gg_courses_progress';
	}

	/**
	 * How many of these Members completed each of these lessons, as
	 * `lesson_id => count` (lessons nobody completed are absent). One query, for
	 * a cohort's shared progress: a group total, never who did what.
	 *
	 * @param list<int> $lesson_ids The lessons.
	 * @param list<int> $member_ids The Members (wp_gg_members.id).
	 * @return array<int, int>
	 */
	public function completed_counts( array $lesson_ids, array $member_ids ): array {
		$lesson_ids = array_values( array_unique( array_filter( array_map( 'intval', $lesson_ids ) ) ) );
		$member_ids = array_values( array_unique( array_filter( array_map( 'intval', $member_ids ) ) ) );
		if ( array() === $lesson_ids || array() === $member_ids ) {
			return array();
		}

		$wpdb = $this->wpdb;

		// The IN lists are built inline from array_fill() so the wp.org scanner
		// (which ignores annotations) can see they are placeholders only.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; every value parameterized.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT lesson_id, COUNT(*) AS done FROM %i WHERE state = %s AND lesson_id IN (' . implode( ', ', array_fill( 0, count( $lesson_ids ), '%d' ) ) . ') AND member_id IN (' . implode( ', ', array_fill( 0, count( $member_ids ), '%d' ) ) . ') GROUP BY lesson_id',
				array_merge( array( $this->table, 'completed' ), $lesson_ids, $member_ids )
			),
			ARRAY_A
		);

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (int) $row['lesson_id'] ] = (int) $row['done'];
		}

		return $out;
	}

	/**
	 * Is this lesson already completed for the Member? The attendance bridge must
	 * be idempotent (activity-events.md §2.1 / §4 natural-key rule): a
	 * re-recorded attendance must not re-fire `lesson.completed`.
	 */
	public function is_completed( int $member_id, int $lesson_id ): bool {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository wraps direct DB access; table from a constructor-set property; values parameterized.
		$state = $wpdb->get_var( $wpdb->prepare( 'SELECT state FROM %i WHERE member_id = %d AND lesson_id = %d LIMIT 1', $this->table, $member_id, $lesson_id ) );

		return 'completed' === $state;
	}

	/**
	 * The set of completed lesson IDs for a Member in a course — read once per
	 * lesson-page render to paint the nav (✓ on each completed lesson) and compute
	 * the progress ring. Hits the `(member_id, lesson_id)` hot-path index via the
	 * `course_id` filter (§8.2). Returned as `int => true` for O(1) membership.
	 *
	 * @return array<int, true>
	 */
	/**
	 * Completed-lesson maps for many courses in one query.
	 *
	 * The library needs one per card to resolve each course's "continue where
	 * you left off" link; asking per course made that a query per card.
	 *
	 * @param list<int> $course_ids
	 *
	 * @return array<int, array<int, true>> course_id => (lesson_id => true).
	 */
	public function completed_lesson_maps( int $member_id, array $course_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $course_ids ), static fn ( int $id ): bool => $id > 0 ) ) );
		if ( $member_id <= 0 || array() === $ids ) {
			return array();
		}

		$wpdb = $this->wpdb;
		$set  = IdSet::of( $ids );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT course_id, lesson_id FROM %i WHERE member_id = %d AND course_id BETWEEN %d AND %d AND course_id REGEXP %s AND state = %s',
				$this->table,
				$member_id,
				$set['min'],
				$set['max'],
				$set['pattern'],
				'completed'
			),
			ARRAY_A
		);

		$out = array_fill_keys( $ids, array() );
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (int) $row['course_id'] ][ (int) $row['lesson_id'] ] = true;
		}

		return $out;
	}

	public function completed_lesson_map( int $member_id, int $course_id ): array {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; values parameterized.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT lesson_id FROM %i WHERE member_id = %d AND course_id = %d AND state = %s', $this->table, $member_id, $course_id, 'completed' ) );

		$map = array();
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			$map[ (int) $id ] = true;
		}

		return $map;
	}

	/**
	 * Count of completed lessons for a Member in a course — the numerator for the
	 * course progress ring and the course-completion check (CompletionService).
	 */
	public function completed_count( int $member_id, int $course_id ): int {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; values parameterized.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE member_id = %d AND course_id = %d AND state = %s', $this->table, $member_id, $course_id, 'completed' ) );
	}

	/**
	 * Per-course completion summary for a Member: one entry per course the Member
	 * has completed lessons in, with the completed count and the latest completion
	 * moment. The certificate lazy-backfill read (ADR 0011 open decisions 1 + 4) —
	 * the count decides "is this course complete", the MAX(completed_at) becomes
	 * the backfilled credential's `completed_at`.
	 *
	 * @return array<int, array{completed:int, latest_completed_at:string}> Keyed by course id.
	 */
	public function completion_summary( int $member_id ): array {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; values parameterized.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT course_id, COUNT(*) AS completed, MAX(completed_at) AS latest_completed_at FROM %i WHERE member_id = %d AND state = %s GROUP BY course_id', $this->table, $member_id, 'completed' ), ARRAY_A );

		$summary = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$summary[ (int) $row['course_id'] ] = array(
				'completed'           => (int) $row['completed'],
				'latest_completed_at' => (string) $row['latest_completed_at'],
			);
		}

		return $summary;
	}

	/**
	 * Delete all of a Member's Progress rows for a course — the `revoke_all` refund
	 * path (CoursePostType `gg_course_refund_policy`). The default refund policy
	 * keeps progress, so this runs only when a course is explicitly configured to
	 * wipe it. Returns the number of rows removed.
	 */
	/**
	 * Remove every Progress row for one lesson — the cascade that runs when a
	 * lesson is deleted.
	 *
	 * 🚨 **Its absence issued certificates nobody had earned.** `delete_lesson`
	 * and `delete_module` removed the lesson row and left these behind, while
	 * `completed_count()` counts by `course_id` and
	 * `published_lesson_count()` stopped counting the deleted lessons. A
	 * studio replacing three outdated lessons in an eight-lesson course pushed
	 * every member who had done them past `completed >= total`, so the next
	 * lesson they finished fired `course_completed`, minted a certificate and
	 * emitted `course.completed` — with lessons still untouched.
	 *
	 * @return int Rows removed.
	 */
	public function delete_for_lesson( int $lesson_id ): int {
		if ( $lesson_id <= 0 ) {
			return 0;
		}

		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository write; table from a constructor-set property; value parameterized.
		$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE lesson_id = %d', $this->table, $lesson_id ) );

		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * Remove every Progress row for a set of lessons — the module cascade.
	 *
	 * @param list<int> $lesson_ids
	 *
	 * @return int Rows removed.
	 */
	public function delete_for_lessons( array $lesson_ids ): int {
		$ids = array_values( array_filter( array_map( 'intval', $lesson_ids ), static fn ( int $id ): bool => $id > 0 ) );
		if ( array() === $ids ) {
			return 0;
		}

		$wpdb = $this->wpdb;
		$set  = IdSet::of( $ids );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository write; table from a constructor-set property.
		$deleted = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE lesson_id BETWEEN %d AND %d AND lesson_id REGEXP %s',
				$this->table,
				$set['min'],
				$set['max'],
				$set['pattern']
			)
		);

		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * A member's completion percentage for a course, clamped to 0–100.
	 *
	 * 🔑 One place, because it was five — `PlayerView`, `LibraryService` and
	 * `ProgressController` computed it without a clamp, `ProgressRingWidget`
	 * and `CourseProgressPercentTag` with one. `LibraryView` writes the result
	 * straight into `style="width:{$percent}%"`, so the three unclamped copies
	 * were the ones that could overflow a container — and they were the three
	 * most likely to meet an over-counted ledger, because an install that ran
	 * the old lesson delete still carries orphaned rows today.
	 *
	 * ⚠ The clamp is a second line of defence, not a substitute for
	 * {@see delete_for_lesson()}. It stops the display lying; only the cascade
	 * stops the course completing early.
	 */
	public function progress_percent( int $member_id, int $course_id, int $total ): int {
		if ( $total <= 0 ) {
			return 0;
		}

		return self::percent( $this->completed_count( $member_id, $course_id ), $total );
	}

	/**
	 * Completed-of-total as a whole percentage, clamped to 0–100.
	 *
	 * Static and pure, because two of the five call sites already hold both
	 * numbers (`PlayerView::render_progress()` is handed them; the Elementor
	 * tag reads them through `CourseTagHelper`) and should not have to reach
	 * for a repository to divide.
	 *
	 * `$partial` is step check-off credit in lessons ({@see StepProgress}),
	 * 0 for every course without the setting. It can move the number but
	 * never reach 100: rounding 99.6 up would show a finished course that has
	 * not completed.
	 */
	public static function percent( int $completed, int $total, float $partial = 0.0 ): int {
		if ( $total <= 0 ) {
			return 0;
		}

		$percent = max( 0, min( 100, (int) round( ( ( $completed + max( 0.0, $partial ) ) / $total ) * 100 ) ) );

		return $partial > 0 && $completed < $total ? min( 99, $percent ) : $percent;
	}

	public function delete_for_member_course( int $member_id, int $course_id ): int {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository write; table from a constructor-set property; values parameterized.
		$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE member_id = %d AND course_id = %d', $this->table, $member_id, $course_id ) );

		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * Delete every Progress row for a course — the migrator's compensating teardown
	 * when a course import is rolled back (the people backfill writes progress rows
	 * inside the per-course atomic boundary). Distinct from
	 * {@see delete_for_member_course()} (the per-member refund path). Returns the
	 * rows removed.
	 */
	public function delete_for_course( int $course_id ): int {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository write; table from a constructor-set property; value parameterized.
		$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE course_id = %d', $this->table, $course_id ) );

		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * Mark a lesson complete for a Member, upserting the Progress row. Returns
	 * true when the row transitioned to completed (false if it was already
	 * complete — the caller uses this to gate the `lesson.completed` emission).
	 *
	 * @param string $completion_source live_session / recording_watched / manual.
	 */
	public function complete( int $member_id, int $lesson_id, int $course_id, string $completion_source ): bool {
		$wpdb = $this->wpdb;
		if ( $this->is_completed( $member_id, $lesson_id ) ) {
			return false;
		}

		$now = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository wraps direct DB access; table from a constructor-set property; values parameterized.
		$existing = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE member_id = %d AND lesson_id = %d LIMIT 1', $this->table, $member_id, $lesson_id ) );

		if ( null !== $existing ) {
			$wpdb->update(
				$this->table,
				array(
					'state'             => 'completed',
					'completion_source' => $completion_source,
					'completed_at'      => $now,
					'updated_at'        => $now,
				),
				array( 'id' => (int) $existing ),
				array( '%s', '%s', '%s', '%s' ),
				array( '%d' )
			);
		} else {
			$wpdb->insert(
				$this->table,
				array(
					'member_id'         => $member_id,
					'lesson_id'         => $lesson_id,
					'course_id'         => $course_id,
					'state'             => 'completed',
					'completion_source' => $completion_source,
					'completed_at'      => $now,
					'created_at'        => $now,
					'updated_at'        => $now,
				),
				array( '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s' )
			);
		}

		return true;
	}
}
