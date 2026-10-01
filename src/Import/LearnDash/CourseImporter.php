<?php
/**
 * Commits one LearnDash course into Gather Grove.
 *
 * @package GatherGrove\Courses\Import\LearnDash
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Import\LearnDash;

use GatherGrove\Courses\Lessons\LessonContentSanitizer;
use GatherGrove\Courses\Lessons\LessonRepository;
use GatherGrove\Courses\Modules\ModuleRepository;
use GatherGrove\Courses\PostTypes\CoursePostType;
use GatherGrove\Courses\Support\Logger;
use Throwable;

/**
 * The Arc 2 commit engine, one course at a time (courses-spec §7). Consumes the
 * exact {@see MappingStrategy} plan the dry-run previewed and writes the GG
 * curriculum: a `gg_course` post (+ the `_gg_ld_source_id` ledger), its Modules,
 * and its Lessons with sanitized `content_json`.
 *
 * Guarantees:
 *   - **Read-only on LearnDash.** Only GG rows are written; LearnDash is never
 *     touched (courses-spec §7.3).
 *   - **Idempotent.** A course already carrying a `_gg_ld_source_id` ledger entry
 *     is skipped (unless re-import is forced), so re-running a run is safe.
 *   - **Per-course atomic.** SQLite/dbDelta give no real transactions, so on any
 *     failure mid-course a compensating teardown deletes everything written for
 *     that course — a failed course leaves no partial GG data (courses-spec §7.1).
 *
 * Enrollment, progress, and cohorts are Arc 2b — this writes curriculum only.
 */
final class CourseImporter {

	public function __construct(
		private readonly LearnDashReader $reader,
		private readonly MappingStrategy $strategy,
		private readonly ModuleRepository $modules,
		private readonly LessonRepository $lessons,
		private readonly LessonContentSanitizer $sanitizer,
		private readonly PeopleImporter $people,
		private readonly Logger $logger
	) {}

	/**
	 * Import one LearnDash course.
	 *
	 * @param int                                                   $ld_course_id  LearnDash course post ID.
	 * @param bool                                                  $skip_imported Skip when already imported (the idempotency guard).
	 * @param array{with_people?:bool, cohort_group_ids?:list<int>} $options Confirm-screen choices (Arc 2b people backfill).
	 *
	 * @return array{status:string, gg_course_id:int, modules:int, lessons:int, enrollments:int, progress:int, cohorts:int, skipped:bool, error?:string}
	 */
	public function import( int $ld_course_id, bool $skip_imported = true, array $options = array() ): array {
		/** @var LearnDashReader $reader */
		$reader = apply_filters( Scanner::READER_FILTER, $this->reader );

		$course = $this->find_course( $reader, $ld_course_id );
		if ( null === $course ) {
			return $this->failure( 'LearnDash course not found.' );
		}

		$existing = $this->existing_gg_course( $ld_course_id );
		if ( $existing > 0 && $skip_imported ) {
			return array(
				'status'       => ImportRun::STATE_SKIPPED,
				'gg_course_id' => $existing,
				'modules'      => 0,
				'lessons'      => 0,
				'enrollments'  => 0,
				'progress'     => 0,
				'cohorts'      => 0,
				'skipped'      => true,
			);
		}

		$plan         = $this->strategy->plan_for_course( $reader->course_tree( $ld_course_id ) );
		$gg_course_id = $this->create_course( $reader, $course, $ld_course_id );
		if ( 0 === $gg_course_id ) {
			return $this->failure( 'Could not create the Gather Grove course.' );
		}

		try {
			$counts = $this->write_curriculum( $reader, $gg_course_id, $plan );

			$people = array(
				'enrollments' => 0,
				'progress'    => 0,
				'cohorts'     => 0,
			);
			if ( ! empty( $options['with_people'] ) ) {
				$people = $this->people->import( $reader, $gg_course_id, $ld_course_id, $options );
			}

			/**
			 * Fires after a course's curriculum **and** people have been imported,
			 * while still inside the per-course atomic boundary — a listener that
			 * throws rolls the whole course back. The migrator's own enrollment /
			 * progress / cohort backfill has already run ({@see PeopleImporter});
			 * this remains an extension point (e.g. Communities provisioning a
			 * cohort Space).
			 *
			 * @param int                                                            $gg_course_id The new gg_course post ID.
			 * @param int                                                            $ld_course_id The source LearnDash course ID.
			 * @param array{modules:int, lessons:int, enrollments:int, progress:int, cohorts:int} $counts What was written.
			 * @param array{with_people?:bool, cohort_group_ids?:list<int>}          $options      The run's confirm-screen choices.
			 */
			do_action( 'gather_grove/courses/ld_import/course_imported', $gg_course_id, $ld_course_id, array_merge( $counts, $people ), $options );

			return array(
				'status'       => ImportRun::STATE_DONE,
				'gg_course_id' => $gg_course_id,
				'modules'      => $counts['modules'],
				'lessons'      => $counts['lessons'],
				'enrollments'  => $people['enrollments'],
				'progress'     => $people['progress'],
				'cohorts'      => $people['cohorts'],
				'skipped'      => false,
			);
		} catch ( Throwable $e ) {
			// Compensating teardown — no partial course survives a failure.
			$this->teardown( $gg_course_id );
			$this->logger->error(
				'LearnDash course import failed; rolled back',
				array(
					'ld_course_id' => $ld_course_id,
					'reason'       => $e->getMessage(),
				)
			);

			return $this->failure( $e->getMessage() );
		}
	}

	/**
	 * Locate the LearnDash course row by id.
	 *
	 * @return array{ld_id:int, title:string, description:string, status:string}|null
	 */
	private function find_course( LearnDashReader $reader, int $ld_course_id ): ?array {
		foreach ( $reader->courses() as $course ) {
			if ( (int) $course['ld_id'] === $ld_course_id ) {
				return $course;
			}
		}

		return null;
	}

	/**
	 * Insert the gg_course post + meta + the source-id ledger entry.
	 *
	 * @param array{ld_id:int, title:string, description:string, status:string} $course The LD course row.
	 * @return int The new gg_course post ID, or 0 on failure.
	 */
	private function create_course( LearnDashReader $reader, array $course, int $ld_course_id ): int {
		$body        = (string) ( $reader->step_content( $ld_course_id )['body'] ?? '' );
		$post_status = 'publish' === $course['status'] ? 'publish' : 'draft';

		$gg_course_id = wp_insert_post(
			array(
				'post_type'    => CoursePostType::POST_TYPE,
				'post_title'   => $course['title'],
				'post_content' => $body,
				'post_excerpt' => (string) $course['description'],
				'post_status'  => $post_status,
			),
			true
		);

		if ( is_wp_error( $gg_course_id ) || (int) $gg_course_id <= 0 ) {
			return 0;
		}

		$gg_course_id = (int) $gg_course_id;
		update_post_meta( $gg_course_id, ImportedSourceIndex::META_KEY, (string) $ld_course_id );
		update_post_meta( $gg_course_id, 'gg_course_status', 'publish' === $post_status ? 'published' : 'draft' );

		return $gg_course_id;
	}

	/**
	 * Write the plan's modules + lessons (with content). Throws on any repository
	 * failure so the caller can roll the whole course back.
	 *
	 * @param array{modules: list<array{title:string, lessons: list<array{title:string, source:array{type:string, ld_id:int}, content_type:string, position:int}>}>} $plan The mapping plan.
	 * @return array{modules:int, lessons:int}
	 *
	 * @throws \RuntimeException When a module or lesson row cannot be written.
	 */
	private function write_curriculum( LearnDashReader $reader, int $gg_course_id, array $plan ): array {
		$module_count = 0;
		$lesson_count = 0;

		foreach ( $plan['modules'] as $module ) {
			$module_id = $this->modules->create( $gg_course_id, (string) $module['title'] );
			if ( $module_id <= 0 ) {
				throw new \RuntimeException( 'Failed to create a module row.' );
			}
			++$module_count;

			foreach ( $module['lessons'] as $lesson ) {
				$lesson_id = $this->lessons->create( $gg_course_id, $module_id, (string) $lesson['title'] );
				if ( $lesson_id <= 0 ) {
					throw new \RuntimeException( 'Failed to create a lesson row.' );
				}

				$content      = $reader->step_content( (int) $lesson['source']['ld_id'] );
				$content_json = $this->sanitizer->sanitize(
					(string) $content['content_type'],
					array(
						'body'      => (string) ( $content['body'] ?? '' ),
						'video_url' => (string) ( $content['video_url'] ?? '' ),
					)
				);

				$this->lessons->update(
					$lesson_id,
					array(
						'content_type' => (string) $content['content_type'],
						'content_json' => (string) wp_json_encode( $content_json ),
						// The per-lesson source ledger (Arc 2b): lets the people
						// backfill resolve a completed LearnDash step to this row.
						'source_ld_id' => (int) $lesson['source']['ld_id'],
					)
				);
				++$lesson_count;
			}
		}

		return array(
			'modules' => $module_count,
			'lessons' => $lesson_count,
		);
	}

	/**
	 * The gg_course already created from this LearnDash course, or 0.
	 */
	private function existing_gg_course( int $ld_course_id ): int {
		$found = get_posts(
			array(
				'post_type'     => CoursePostType::POST_TYPE,
				'post_status'   => 'any',
				'fields'        => 'ids',
				'numberposts'   => 1,
				'no_found_rows' => true,
				'meta_key'      => ImportedSourceIndex::META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-off admin migration.
				'meta_value'    => (string) $ld_course_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- one-off admin migration.
			)
		);

		return empty( $found ) ? 0 : (int) $found[0];
	}

	/**
	 * Delete everything written for a course: its people (enrollments / progress /
	 * cohorts), then its lessons + modules, then the post. People rows are removed
	 * because the backfill writes them inside this same atomic boundary.
	 */
	private function teardown( int $gg_course_id ): void {
		$this->people->teardown( $gg_course_id );
		foreach ( $this->modules->list_for_course( $gg_course_id ) as $module ) {
			$this->lessons->delete_for_module( (int) $module['id'] );
			$this->modules->delete( (int) $module['id'] );
		}
		wp_delete_post( $gg_course_id, true );
	}

	/**
	 * A failed-result shape.
	 *
	 * @return array{status:string, gg_course_id:int, modules:int, lessons:int, enrollments:int, progress:int, cohorts:int, skipped:bool, error:string}
	 */
	private function failure( string $error ): array {
		return array(
			'status'       => ImportRun::STATE_FAILED,
			'gg_course_id' => 0,
			'modules'      => 0,
			'lessons'      => 0,
			'enrollments'  => 0,
			'progress'     => 0,
			'cohorts'      => 0,
			'skipped'      => false,
			'error'        => $error,
		);
	}
}
