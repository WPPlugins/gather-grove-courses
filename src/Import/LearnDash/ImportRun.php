<?php
/**
 * Progress record for a LearnDash migration run.
 *
 * @package GatherGrove\Courses\Import\LearnDash
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Import\LearnDash;

/**
 * Tracks the state of one migration run across its per-course Action Scheduler
 * jobs, so the admin UI can poll progress (courses-spec §8.4).
 *
 * Storage is **race-safe by design**: an immutable manifest option is written
 * once at run creation, and each course's state lives in its *own* option that
 * only that course's job writes — so concurrent jobs never read-modify-write a
 * shared blob. {@see status()} aggregates the manifest + per-course options on
 * read. All options are non-autoloaded (a run is one-off; they don't belong on
 * every page load) and removable via {@see forget()}.
 */
final class ImportRun {

	private const PREFIX = 'gather_grove_courses_ld_import_';

	public const STATE_QUEUED  = 'queued';
	public const STATE_RUNNING = 'running';
	public const STATE_DONE    = 'done';
	public const STATE_FAILED  = 'failed';
	public const STATE_SKIPPED = 'skipped';

	/**
	 * Create a run: write the immutable manifest and seed each course as queued.
	 *
	 * @param string    $run_id     A caller-generated run id (e.g. wp_generate_uuid4()).
	 * @param list<int> $course_ids LearnDash course IDs in the run.
	 */
	public function create( string $run_id, array $course_ids ): void {
		$course_ids = array_values( array_map( 'intval', $course_ids ) );

		update_option(
			$this->manifest_key( $run_id ),
			array(
				'run_id'     => $run_id,
				'course_ids' => $course_ids,
				'total'      => count( $course_ids ),
			),
			false
		);

		foreach ( $course_ids as $ld_course_id ) {
			$this->mark( $run_id, $ld_course_id, self::STATE_QUEUED );
		}
	}

	/**
	 * Record one course's state. Only that course's job calls this for its own id.
	 *
	 * @param string               $run_id       Run id.
	 * @param int                  $ld_course_id LearnDash course id.
	 * @param string               $state        One of the STATE_* constants.
	 * @param array<string, mixed> $extra        Optional detail (modules, lessons, error, gg_course_id).
	 */
	public function mark( string $run_id, int $ld_course_id, string $state, array $extra = array() ): void {
		update_option(
			$this->course_key( $run_id, $ld_course_id ),
			array_merge( array( 'state' => $state ), $extra ),
			false
		);
	}

	/**
	 * Aggregate the run's progress, or null when the run id is unknown.
	 *
	 * @return array{
	 *     run_id:string, total:int, done:int, failed:int, skipped:int, running:int,
	 *     queued:int, complete:bool, enrollments:int, progress:int, cohorts:int,
	 *     courses:list<array{ld_id:int, state:string}>
	 * }|null
	 */
	public function status( string $run_id ): ?array {
		$manifest = get_option( $this->manifest_key( $run_id ) );
		if ( ! is_array( $manifest ) || ! isset( $manifest['course_ids'] ) ) {
			return null;
		}

		$counts  = array(
			self::STATE_DONE    => 0,
			self::STATE_FAILED  => 0,
			self::STATE_SKIPPED => 0,
			self::STATE_RUNNING => 0,
			self::STATE_QUEUED  => 0,
		);
		$people  = array(
			'enrollments' => 0,
			'progress'    => 0,
			'cohorts'     => 0,
		);
		$courses = array();

		foreach ( $manifest['course_ids'] as $ld_course_id ) {
			$ld_course_id = (int) $ld_course_id;
			$row          = get_option( $this->course_key( $run_id, $ld_course_id ) );
			$state        = is_array( $row ) && isset( $row['state'] ) ? (string) $row['state'] : self::STATE_QUEUED;
			if ( isset( $counts[ $state ] ) ) {
				++$counts[ $state ];
			}
			if ( is_array( $row ) ) {
				foreach ( $people as $key => $_ ) {
					$people[ $key ] += (int) ( $row[ $key ] ?? 0 );
				}
			}
			$courses[] = is_array( $row )
				? array_merge( array( 'ld_id' => $ld_course_id ), $row )
				: array(
					'ld_id' => $ld_course_id,
					'state' => $state,
				);
		}

		$total    = (int) $manifest['total'];
		$terminal = $counts[ self::STATE_DONE ] + $counts[ self::STATE_FAILED ] + $counts[ self::STATE_SKIPPED ];

		return array(
			'run_id'      => $run_id,
			'total'       => $total,
			'done'        => $counts[ self::STATE_DONE ],
			'failed'      => $counts[ self::STATE_FAILED ],
			'skipped'     => $counts[ self::STATE_SKIPPED ],
			'running'     => $counts[ self::STATE_RUNNING ],
			'queued'      => $counts[ self::STATE_QUEUED ],
			'complete'    => $terminal >= $total,
			'enrollments' => $people['enrollments'],
			'progress'    => $people['progress'],
			'cohorts'     => $people['cohorts'],
			'courses'     => $courses,
		);
	}

	/**
	 * Delete a run's manifest + per-course options.
	 */
	public function forget( string $run_id ): void {
		$manifest = get_option( $this->manifest_key( $run_id ) );
		if ( is_array( $manifest ) && isset( $manifest['course_ids'] ) ) {
			foreach ( $manifest['course_ids'] as $ld_course_id ) {
				delete_option( $this->course_key( $run_id, (int) $ld_course_id ) );
			}
		}
		delete_option( $this->manifest_key( $run_id ) );
	}

	private function manifest_key( string $run_id ): string {
		return self::PREFIX . $run_id;
	}

	private function course_key( string $run_id, int $ld_course_id ): string {
		return self::PREFIX . $run_id . '_c' . $ld_course_id;
	}
}
