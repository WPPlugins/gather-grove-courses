<?php
/**
 * Deleting a lesson, and everything keyed to it.
 *
 * @package GatherGrove\Courses\Lessons
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Lessons;

use GatherGrove\Courses\Discussion\ReflectionRepository;
use GatherGrove\Courses\Progress\ProgressRepository;
use GatherGrove\Courses\Progress\StepCheckRepository;
use GatherGrove\Courses\Progress\WatchStateRepository;

defined( 'ABSPATH' ) || exit;

/**
 * The lesson-delete cascade.
 *
 * ## 🚨 Why this exists
 *
 * `delete_lesson` and `delete_module` removed the lesson row and nothing else.
 * Three tables key off `lesson_id` — `wp_gg_courses_progress`,
 * `wp_gg_courses_quizzes` and `wp_gg_courses_reflections` — and all three kept
 * their rows. The Progress orphans are the ones with teeth:
 * `ProgressRepository::completed_count()` counts by `course_id` while
 * `LessonRepository::published_lesson_count()` stops counting the deleted
 * lessons, so `completed` can exceed `total`. A studio replacing three
 * outdated lessons in an eight-lesson course pushed every member who had done
 * them over the line, and the next lesson any of them finished fired
 * `course_completed`, minted a real certificate through `CertificateIssuer`
 * and emitted `course.completed` — with lessons still untouched. The same rule
 * drives `CertificatesService::is_course_complete()`, so the lazy backfill
 * minted the same undeserved credential on a My Achievements view.
 *
 * ## 🔑 Why a service and not `LessonRepository::delete()`
 *
 * `ModuleRepository` states the convention outright: the module delete leaves
 * lessons to `LessonRepository::delete_for_module()` "so each repository stays
 * single-table". A repository reaching into three others would be the first
 * exception, and the cascade is a policy about what a lesson owns — which is
 * the kind of thing a service is for.
 *
 * ⚠ Reflections are deleted with the lesson. A private note is written
 * *about* a lesson and shown *under* it; with the lesson gone there is no
 * surface it can ever appear on again, so keeping the rows would be storing
 * members' private writing with no way to read or remove it. A note the
 * member chose to SHARE also lives in Communities as a post, and that post is
 * untouched — sharing moved a copy out of this plugin's custody on purpose.
 *
 * @since 1.28.0
 */
final class LessonDeleter {

	/**
	 * @param LessonRepository     $lessons     Lesson rows.
	 * @param ProgressRepository   $progress    Progress rows.
	 * @param ReflectionRepository $reflections Lesson notes.
	 * @param WatchStateRepository $watch_state Media watch state.
	 * @param StepCheckRepository  $step_checks Step check-offs.
	 */
	public function __construct(
		private readonly LessonRepository $lessons,
		private readonly ProgressRepository $progress,
		private readonly ReflectionRepository $reflections,
		private readonly WatchStateRepository $watch_state,
		private readonly StepCheckRepository $step_checks,
	) {}

	/**
	 * Delete one lesson and everything keyed to it.
	 *
	 * @return bool Whether the lesson row itself was removed.
	 */
	public function delete_lesson( int $lesson_id ): bool {
		if ( $lesson_id <= 0 ) {
			return false;
		}

		$this->cascade( array( $lesson_id ) );

		return $this->lessons->delete( $lesson_id );
	}

	/**
	 * Delete every lesson in a module and everything keyed to those lessons.
	 *
	 * ⚠ The ids are read BEFORE the lessons are deleted. Afterwards there is
	 * nothing left to ask which lessons the module held, which is precisely
	 * how the orphans were created.
	 *
	 * @return int Lesson rows removed.
	 */
	public function delete_module_lessons( int $module_id ): int {
		if ( $module_id <= 0 ) {
			return 0;
		}

		$this->cascade( $this->lessons->ids_for_module( $module_id ) );

		return $this->lessons->delete_for_module( $module_id );
	}

	/**
	 * @param list<int> $lesson_ids
	 */
	private function cascade( array $lesson_ids ): void {
		$ids = array_values(
			array_filter( array_map( 'intval', $lesson_ids ), static fn ( int $id ): bool => $id > 0 )
		);

		if ( array() === $ids ) {
			return;
		}

		$this->progress->delete_for_lessons( $ids );
		$this->reflections->delete_for_lessons( $ids );
		// Watch state (D13) — positions and satisfied gates on media that no
		// longer exists anywhere a member could see it.
		$this->watch_state->delete_for_lessons( $ids );
		$this->step_checks->delete_for_lessons( $ids );

		
	}
}
