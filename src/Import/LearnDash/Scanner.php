<?php
/**
 * Builds a dry-run migration preview from a LearnDash install.
 *
 * @package GatherGrove\Courses\Import\LearnDash
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Import\LearnDash;

/**
 * The one entry point the REST controller and the admin page call. Composes a
 * {@see LearnDashReader} with the {@see MappingStrategy} and the
 * {@see ImportedSourceIndex} into a {@see MigrationPreview}. Read-only: it
 * inspects and counts, it never writes (courses-spec §7.1).
 *
 * The effective reader is resolved through the `gather_grove/courses/learndash_reader`
 * filter on every scan, so a site (or a test) can substitute its own reader
 * without rewiring the container.
 */
final class Scanner {

	/**
	 * Filter that can swap the reader at scan time. Receives and returns a
	 * {@see LearnDashReader}.
	 */
	public const READER_FILTER = 'gather_grove/courses/learndash_reader';

	public function __construct(
		private readonly LearnDashReader $reader,
		private readonly MappingStrategy $strategy,
		private readonly ImportedSourceIndex $index
	) {}

	/**
	 * Produce the dry-run preview. Returns the empty "not detected" preview when
	 * LearnDash is absent.
	 */
	public function scan(): MigrationPreview {
		/** @var LearnDashReader $reader */
		$reader = apply_filters( self::READER_FILTER, $this->reader );

		if ( ! $reader->is_available() ) {
			return MigrationPreview::not_detected();
		}

		$course_rows     = array();
		$warnings        = array();
		$total_modules   = 0;
		$total_lessons   = 0;
		$total_sections  = 0;
		$total_completes = 0;

		foreach ( $reader->courses() as $course ) {
			$ld_id = (int) $course['ld_id'];
			$tree  = $reader->course_tree( $ld_id );
			$plan  = $this->strategy->plan_for_course( $tree );

			$modules = count( $plan['modules'] );
			$lessons = $this->strategy->lesson_count( $plan );

			$total_modules  += $modules;
			$total_lessons  += $lessons;
			$total_sections += count( $tree['sections'] ?? array() );

			$completions      = $reader->completion_count( $ld_id );
			$total_completes += $completions;

			foreach ( $plan['warnings'] as $warning ) {
				$warnings[] = sprintf(
					/* translators: 1: course title, 2: warning detail. */
					__( '%1$s: %2$s', 'gather-grove-courses' ),
					$course['title'],
					$warning
				);
			}

			$course_rows[] = array(
				'ld_id'            => $ld_id,
				'title'            => (string) $course['title'],
				'modules'          => $modules,
				'lessons'          => $lessons,
				'students'         => $reader->student_count( $ld_id ),
				'already_imported' => $this->index->course_imported( $ld_id ),
			);
		}

		$group_rows = array();
		foreach ( $reader->groups() as $group ) {
			$group_rows[] = array(
				'ld_id'           => (int) $group['ld_id'],
				'name'            => (string) $group['name'],
				'courses'         => (int) $group['course_count'],
				'members'         => (int) $group['member_count'],
				'proposed_cohort' => true,
			);
		}

		$deferred             = $reader->deferred_counts();
		$deferred['sections'] = $total_sections;
		$warnings             = array_merge( $warnings, $this->deferred_warnings( $deferred ) );

		$summary = array(
			'courses'     => count( $course_rows ),
			'modules'     => $total_modules,
			'lessons'     => $total_lessons,
			'groups'      => count( $group_rows ),
			'students'    => $reader->total_student_count(),
			'completions' => $total_completes,
		);

		return new MigrationPreview(
			true,
			$reader->version(),
			$summary,
			$course_rows,
			$group_rows,
			$deferred,
			$warnings
		);
	}

	/**
	 * Warnings for the entities that have no migration target at this version.
	 *
	 * @param array{quizzes:int, certificates:int, assignments:int, sections:int} $deferred Deferred counts.
	 * @return list<string>
	 */
	private function deferred_warnings( array $deferred ): array {
		$warnings = array();

		if ( $deferred['quizzes'] > 0 ) {
			$warnings[] = sprintf(
				/* translators: %d: number of LearnDash quizzes. */
				_n(
					'%d quiz is not migrated in this version (quizzes have no Gather Grove target yet).',
					'%d quizzes are not migrated in this version (quizzes have no Gather Grove target yet).',
					$deferred['quizzes'],
					'gather-grove-courses'
				),
				$deferred['quizzes']
			);
		}

		if ( $deferred['certificates'] > 0 ) {
			$warnings[] = sprintf(
				/* translators: %d: number of LearnDash certificates. */
				_n(
					'%d certificate is not migrated; certificates are regenerated from Gather Grove templates after migration.',
					'%d certificates are not migrated; certificates are regenerated from Gather Grove templates after migration.',
					$deferred['certificates'],
					'gather-grove-courses'
				),
				$deferred['certificates']
			);
		}

		if ( $deferred['assignments'] > 0 ) {
			$warnings[] = sprintf(
				/* translators: %d: number of LearnDash assignments. */
				_n(
					'%d assignment is not migrated in this version (assignments arrive in a later release).',
					'%d assignments are not migrated in this version (assignments arrive in a later release).',
					$deferred['assignments'],
					'gather-grove-courses'
				),
				$deferred['assignments']
			);
		}

		return $warnings;
	}
}
