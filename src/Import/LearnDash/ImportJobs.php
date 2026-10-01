<?php
/**
 * Action Scheduler wiring for the LearnDash migration.
 *
 * @package GatherGrove\Courses\Import\LearnDash
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Import\LearnDash;

use GatherGrove\Core\Async\JobRunner;

/**
 * Runs the migration as one background Action Scheduler job per course
 * (courses-spec §8.4), through the shared `GatherGrove\Core\Async\JobRunner`.
 * Courses' first async consumer. (The seam was once reserved in a
 * `Support\Cron` that never scheduled anything and has been removed; async
 * work runs through core's `JobRunner`, not WP-Cron.)
 *
 * Each job marks its course running, imports it via {@see CourseImporter}, then
 * records the outcome on the {@see ImportRun} record the admin UI polls. Import
 * failures are deterministic and already rolled back by the importer, so they
 * are recorded (not retried) — `max_attempts` is 1; the dead-letter path remains
 * available for genuinely unexpected handler exceptions.
 */
final class ImportJobs {

	/**
	 * Action Scheduler hook for a single-course import.
	 */
	public const HOOK = 'gather_grove_courses_import_ld_course';

	/**
	 * Action Scheduler group (one place to find/cancel a run's jobs).
	 */
	public const GROUP = 'gather_grove_courses_ld_import';

	public function __construct(
		private readonly CourseImporter $importer,
		private readonly ImportRun $runs
	) {}

	/**
	 * Attach the job handler to the hook. Wired unconditionally at boot so the
	 * handler is present when Action Scheduler runs the job in a background
	 * request (not necessarily an admin context).
	 */
	public function register(): void {
		JobRunner::register(
			self::HOOK,
			array( $this, 'handle' ),
			array(
				'max_attempts' => 1,
				'group'        => self::GROUP,
				'dlq'          => true,
			)
		);
	}

	/**
	 * Enqueue one async job per course in a run.
	 *
	 * @param string                                                $run_id        The run id.
	 * @param list<int>                                             $course_ids    LearnDash course IDs to import.
	 * @param bool                                                  $skip_imported Skip already-imported courses (idempotency).
	 * @param array{with_people?:bool, cohort_group_ids?:list<int>} $options       Confirm-screen choices (Arc 2b people backfill).
	 */
	public function enqueue_run( string $run_id, array $course_ids, bool $skip_imported, array $options = array() ): void {
		foreach ( $course_ids as $ld_course_id ) {
			JobRunner::enqueue(
				self::HOOK,
				array(
					'run_id'        => $run_id,
					'ld_course_id'  => (int) $ld_course_id,
					'skip_imported' => $skip_imported,
					'options'       => $options,
				),
				self::GROUP
			);
		}
	}

	/**
	 * Job handler for one course. JobRunner spreads the enqueued args positionally
	 * (run_id, ld_course_id, skip_imported, options).
	 *
	 * @param string                                                $run_id        The run id.
	 * @param int                                                   $ld_course_id  LearnDash course id.
	 * @param bool                                                  $skip_imported Skip when already imported.
	 * @param array{with_people?:bool, cohort_group_ids?:list<int>} $options       Confirm-screen choices.
	 */
	public function handle( string $run_id = '', int $ld_course_id = 0, bool $skip_imported = true, array $options = array() ): void {
		if ( '' === $run_id || $ld_course_id <= 0 ) {
			return;
		}

		$this->runs->mark( $run_id, $ld_course_id, ImportRun::STATE_RUNNING );

		$result = $this->importer->import( $ld_course_id, $skip_imported, $options );

		$this->runs->mark(
			$run_id,
			$ld_course_id,
			(string) $result['status'],
			array(
				'gg_course_id' => (int) $result['gg_course_id'],
				'modules'      => (int) $result['modules'],
				'lessons'      => (int) $result['lessons'],
				'enrollments'  => (int) ( $result['enrollments'] ?? 0 ),
				'progress'     => (int) ( $result['progress'] ?? 0 ),
				'cohorts'      => (int) ( $result['cohorts'] ?? 0 ),
				'error'        => $result['error'] ?? null,
			)
		);
	}
}
