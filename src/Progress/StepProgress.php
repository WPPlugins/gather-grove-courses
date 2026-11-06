<?php
/**
 * Step check-offs, resolved against lesson content.
 *
 * @package GatherGrove\Courses\Progress
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Progress;

use GatherGrove\Courses\Lessons\LessonContentMigration;
use GatherGrove\Courses\Lessons\LessonRepository;

/**
 * Joins a member's stored ticks ({@see StepCheckRepository}) to what each
 * lesson holds today ({@see StepChecks::step_blocks()}), and turns that into
 * partial credit for the course percentage.
 *
 * 🔑 Only today's step ids count. A tick on a block since removed, or on an
 * audio block in a course switched back to 'video', is ignored rather than
 * deleted — switching the setting back restores it.
 *
 * Cheap when unused: a course with the setting off does no query at all, and
 * one with it on reads its ticks in one indexed query and then only the
 * lessons the member has ticked something in and not yet completed.
 */
final class StepProgress {

	public function __construct(
		private readonly StepCheckRepository $checks,
		private readonly LessonRepository $lessons,
		private readonly LessonContentMigration $migration
	) {}

	/**
	 * The step ids of one lesson row under the course's setting.
	 *
	 * @param array<string, mixed> $lesson A lesson row (`LessonRepository::find()`).
	 * @return list<string>
	 */
	public function lesson_steps( array $lesson, ?string $mode = null ): array {
		$mode = $mode ?? StepChecks::mode( (int) ( $lesson['course_id'] ?? 0 ) );
		if ( StepChecks::MODE_OFF === $mode ) {
			return array();
		}

		$raw = $lesson['content_json'] ?? null;
		if ( ! is_string( $raw ) || '' === $raw ) {
			return array();
		}

		$decoded = json_decode( $raw, true );
		if ( ! is_array( $decoded ) ) {
			return array();
		}

		return StepChecks::step_blocks( $this->migration->to_v2( (string) ( $lesson['content_type'] ?? '' ), $decoded ), $mode );
	}

	/**
	 * Done-of-total for every lesson the member is part way through: ticked
	 * at least one current step and not completed.
	 *
	 * @param array<int, true> $completed The member's completed lesson map for the course.
	 * @return array<int, array{done: int, total: int}> lesson_id => counts.
	 */
	public function partial_lessons( int $member_id, int $course_id, array $completed ): array {
		$mode = StepChecks::mode( $course_id );
		if ( StepChecks::MODE_OFF === $mode || $member_id <= 0 ) {
			return array();
		}

		$out = array();
		foreach ( $this->checks->for_course( $member_id, $course_id ) as $lesson_id => $ticked ) {
			if ( isset( $completed[ $lesson_id ] ) ) {
				continue;
			}

			$lesson = $this->lessons->find( (int) $lesson_id );
			if ( null === $lesson || (int) $lesson['course_id'] !== $course_id ) {
				continue;
			}

			$steps = $this->lesson_steps( $lesson, $mode );
			$done  = count( array_intersect( $steps, $ticked ) );
			if ( $done > 0 ) {
				$out[ (int) $lesson_id ] = array(
					'done'  => $done,
					'total' => count( $steps ),
				);
			}
		}

		return $out;
	}

	/**
	 * The course's partial credit, in lessons (0 when the setting is off).
	 *
	 * @param array<int, array{done: int, total: int}> $partial From {@see partial_lessons()}.
	 */
	public static function credit( array $partial ): float {
		$sum = 0.0;
		foreach ( $partial as $counts ) {
			$sum += StepChecks::fraction( $counts['done'], $counts['total'] );
		}

		return $sum;
	}

	/**
	 * The member's course percentage, with partial credit when the course
	 * has step check-offs on — the one call every percent display makes.
	 *
	 * @param array<int, true> $completed The member's completed lesson map for the course.
	 */
	public function percent( int $member_id, int $course_id, array $completed, int $total ): int {
		return ProgressRepository::percent(
			count( $completed ),
			$total,
			self::credit( $this->partial_lessons( $member_id, $course_id, $completed ) )
		);
	}
}
