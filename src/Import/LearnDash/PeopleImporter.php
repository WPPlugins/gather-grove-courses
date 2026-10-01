<?php
/**
 * Backfills a LearnDash course's people: enrollments, progress, and cohorts.
 *
 * @package GatherGrove\Courses\Import\LearnDash
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Import\LearnDash;

use GatherGrove\Courses\Enrollment\CohortRepository;
use GatherGrove\Courses\Enrollment\EnrollmentRepository;
use GatherGrove\Courses\Lessons\LessonRepository;
use GatherGrove\Courses\Progress\ProgressRepository;
use GatherGrove\Courses\Support\MemberContext;
use GatherGrove\Courses\Support\Logger;

/**
 * The Arc 2b "people" half of the migrator (courses-spec §7). Runs **inside**
 * {@see CourseImporter}'s per-course atomic boundary, after the curriculum is
 * written, so a course stays all-or-nothing: any failure here throws and the
 * importer's compensating teardown removes the whole course (curriculum +
 * people).
 *
 * For one already-imported course it:
 *   - **Enrolls** every LearnDash student of the course (`member_id` resolved
 *     through {@see MemberContext} — `member_id === wp_user_id` by default),
 *     idempotently (skips an existing active enrollment).
 *   - **Backfills completed-lesson progress**: each LearnDash completed
 *     lesson/topic is resolved to its GG lesson via the `source_ld_id` ledger
 *     and marked complete with `completion_source = 'manual'`. These are
 *     historical completions, written **event-free** (no `lesson.completed`
 *     activity emission — that would flood timelines/emails).
 *   - **Maps Groups → Cohorts**: only for the LearnDash groups the admin toggled
 *     on (`$options['cohort_group_ids']`). A cohort is course-scoped, so the
 *     relevant groups are exactly those that share a member with this course's
 *     roster; each such group yields one Cohort per course (found-or-created by
 *     `source_ld_group_id`, so re-runs don't duplicate). Default is no cohorts.
 *
 * Read-only on LearnDash — only GG rows are written (courses-spec §7.3).
 */
final class PeopleImporter {

	public function __construct(
		private readonly EnrollmentRepository $enrollments,
		private readonly ProgressRepository $progress,
		private readonly CohortRepository $cohorts,
		private readonly LessonRepository $lessons,
		private readonly MemberContext $members,
		private readonly Logger $logger
	) {}

	/**
	 * Backfill one course's people. The reader is passed in (already resolved
	 * through {@see Scanner::READER_FILTER} by the caller) so the test seam swaps
	 * one reader for both curriculum and people.
	 *
	 * @param LearnDashReader                     $reader       The (resolved) LearnDash reader.
	 * @param int                                 $gg_course_id The imported gg_course post id.
	 * @param int                                 $ld_course_id The source LearnDash course id.
	 * @param array{cohort_group_ids?: list<int>} $options Confirm-screen choices.
	 *
	 * @return array{enrollments:int, progress:int, cohorts:int}
	 *
	 * @throws \RuntimeException When an enrollment or cohort row cannot be written.
	 */
	public function import( LearnDashReader $reader, int $gg_course_id, int $ld_course_id, array $options = array() ): array {
		$cohort_group_ids = array_values( array_map( 'intval', $options['cohort_group_ids'] ?? array() ) );
		$group_members    = $this->group_membership( $reader, $cohort_group_ids );
		$group_names      = $this->group_names( $reader );

		$cohort_ids       = array(); // ld_group_id => gg cohort id (found or created).
		$cohorts_created  = 0;
		$enrollment_count = 0;
		$progress_count   = 0;

		foreach ( $reader->enrolled_user_ids( $ld_course_id ) as $wp_user_id ) {
			$wp_user_id = (int) $wp_user_id;
			$member_id  = $this->members->member_id_for_user( $wp_user_id );
			if ( $member_id <= 0 ) {
				continue;
			}

			$cohort_id = null;
			foreach ( $cohort_group_ids as $ld_group_id ) {
				if ( ! isset( $group_members[ $ld_group_id ][ $wp_user_id ] ) ) {
					continue;
				}
				if ( ! isset( $cohort_ids[ $ld_group_id ] ) ) {
					$cohort_ids[ $ld_group_id ] = $this->resolve_cohort(
						$gg_course_id,
						$ld_group_id,
						$group_names[ $ld_group_id ] ?? 'Imported cohort',
						$created
					);
					$cohorts_created           += $created ? 1 : 0;
				}
				$cohort_id = $cohort_ids[ $ld_group_id ];
				break;
			}

			if ( ! $this->enrollments->has_active( $member_id, $gg_course_id ) ) {
				// Revive a cancelled row before inserting: member_course_uq allows
				// one row per member + course, so an insert over a cancelled pair
				// would throw and roll the whole course import back. Still
				// silent — imports announce nothing (no hook, no activity).
				$enrollment_id = $this->enrollments->reactivate( $member_id, $gg_course_id, 'learndash_import', array( 'cohort_id' => $cohort_id ) );
				if ( $enrollment_id <= 0 ) {
					$enrollment_id = $this->enrollments->create(
						$member_id,
						$gg_course_id,
						array(
							'enrollment_source' => 'learndash_import',
							'cohort_id'         => $cohort_id,
						)
					);
				}
				if ( $enrollment_id <= 0 ) {
					throw new \RuntimeException( 'Failed to create an enrollment row.' );
				}
				++$enrollment_count;
			}

			$progress_count += $this->backfill_progress( $reader, $gg_course_id, $ld_course_id, $member_id, $wp_user_id );
		}

		$this->logger->info(
			'LearnDash people backfill complete',
			array(
				'gg_course_id' => $gg_course_id,
				'enrollments'  => $enrollment_count,
				'progress'     => $progress_count,
				'cohorts'      => $cohorts_created,
			)
		);

		return array(
			'enrollments' => $enrollment_count,
			'progress'    => $progress_count,
			'cohorts'     => $cohorts_created,
		);
	}

	/**
	 * Remove every people row written for a course — enrollments, progress, and
	 * cohorts. {@see CourseImporter} calls this from its compensating teardown so a
	 * rolled-back course leaves no orphaned people data (courses-spec §7.1). Safe
	 * to call when nothing was written (deletes zero rows).
	 */
	public function teardown( int $gg_course_id ): void {
		$this->progress->delete_for_course( $gg_course_id );
		$this->enrollments->delete_for_course( $gg_course_id );
		$this->cohorts->delete_for_course( $gg_course_id );
	}

	/**
	 * Mark a user's completed LearnDash steps complete on the matching GG lessons.
	 * Returns the number of lessons newly completed (skips steps with no imported
	 * GG lesson and lessons already complete).
	 */
	private function backfill_progress( LearnDashReader $reader, int $gg_course_id, int $ld_course_id, int $member_id, int $wp_user_id ): int {
		$count = 0;
		foreach ( $reader->completed_step_ids( $ld_course_id, $wp_user_id ) as $ld_step_id ) {
			$lesson_id = $this->lessons->find_id_by_source( $gg_course_id, (int) $ld_step_id );
			if ( $lesson_id <= 0 ) {
				continue;
			}
			if ( $this->progress->complete( $member_id, $lesson_id, $gg_course_id, 'manual' ) ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Find or create the Cohort for a course from a LearnDash group. Sets
	 * `$created` to whether a new row was inserted (for the report tally).
	 *
	 * @throws \RuntimeException When the cohort row cannot be created.
	 */
	private function resolve_cohort( int $gg_course_id, int $ld_group_id, string $name, ?bool &$created ): int {
		$created  = false;
		$existing = $this->cohorts->find_id_by_source( $gg_course_id, $ld_group_id );
		if ( $existing > 0 ) {
			return $existing;
		}

		$cohort_id = $this->cohorts->create( $gg_course_id, $name, array( 'source_ld_group_id' => $ld_group_id ) );
		if ( $cohort_id <= 0 ) {
			throw new \RuntimeException( 'Failed to create a cohort row.' );
		}

		$created = true;
		return $cohort_id;
	}

	/**
	 * Membership sets for the toggled-on groups: ld_group_id => { wp_user_id => true }
	 * for O(1) lookup while iterating the course roster.
	 *
	 * @param list<int> $cohort_group_ids
	 * @return array<int, array<int, true>>
	 */
	private function group_membership( LearnDashReader $reader, array $cohort_group_ids ): array {
		$out = array();
		foreach ( $cohort_group_ids as $ld_group_id ) {
			$members = array();
			foreach ( $reader->group_user_ids( $ld_group_id ) as $user_id ) {
				$members[ (int) $user_id ] = true;
			}
			$out[ $ld_group_id ] = $members;
		}

		return $out;
	}

	/**
	 * Group names keyed by ld_group_id, for naming created cohorts.
	 *
	 * @return array<int, string>
	 */
	private function group_names( LearnDashReader $reader ): array {
		$out = array();
		foreach ( $reader->groups() as $group ) {
			$out[ (int) $group['ld_id'] ] = (string) $group['name'];
		}

		return $out;
	}
}
