<?php
/**
 * Pure LearnDash-tree → Gather Grove-structure mapping rules.
 *
 * @package GatherGrove\Courses\Import\LearnDash
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Import\LearnDash;

/**
 * The default mapping from a LearnDash course tree onto the Gather Grove
 * Course → Module → Lesson hierarchy (courses-spec §7.1). Pure — no WordPress
 * calls, no I/O — so the rules are fully unit-testable and the Arc 2 commit
 * engine can reuse this exact plan to write entities.
 *
 * Rules:
 *   - A LearnDash **Lesson** becomes a Gather Grove **Module** (it groups Topics
 *     the way a GG Module groups Lessons).
 *   - Each LearnDash **Topic** becomes a Gather Grove **Lesson** in that module.
 *   - The lesson's own body becomes a Gather Grove **Lesson** at position 0 of
 *     its module, so a topicless LearnDash lesson still yields Module + 1 Lesson
 *     and no content is dropped. A lesson that is a pure container (has topics
 *     but no body) contributes only its topics.
 *   - LearnDash **Sections** (heading-only builder dividers) have no place in the
 *     three-level GG hierarchy, so they are flattened and reported as a warning;
 *     section→module mapping is a later enhancement.
 *
 * Each emitted node carries a `source` descriptor (`type` + `ld_id`) so the
 * commit engine can write the `_gg_ld_source_id` ledger and keep re-runs
 * idempotent.
 */
final class MappingStrategy {

	/**
	 * Map a normalized course tree to a GG module/lesson plan.
	 *
	 * @param array{
	 *     sections?: list<array{title:string}>,
	 *     lessons?: list<array{
	 *         ld_id:int, title:string, has_content:bool, content_type:string,
	 *         topics?: list<array{ld_id:int, title:string, content_type:string}>
	 *     }>
	 * } $tree Normalized tree from {@see LearnDashReader::course_tree()}.
	 *
	 * @return array{
	 *     modules: list<array{
	 *         title:string, source:array{type:string, ld_id:int},
	 *         lessons: list<array{title:string, source:array{type:string, ld_id:int}, content_type:string, position:int}>
	 *     }>,
	 *     warnings: list<string>
	 * }
	 */
	public function plan_for_course( array $tree ): array {
		$modules  = array();
		$warnings = array();

		foreach ( $tree['lessons'] ?? array() as $lesson ) {
			$topics      = $lesson['topics'] ?? array();
			$lessons_out = array();
			$position    = 0;

			// The lesson's own body becomes a lesson when it carries content, or
			// when there are no topics to stand in for it (never drop a lesson).
			if ( ! empty( $lesson['has_content'] ) || array() === $topics ) {
				$lessons_out[] = array(
					'title'        => (string) $lesson['title'],
					'source'       => array(
						'type'  => 'lesson',
						'ld_id' => (int) $lesson['ld_id'],
					),
					'content_type' => (string) ( $lesson['content_type'] ?? 'text' ),
					'position'     => $position++,
				);
			}

			foreach ( $topics as $topic ) {
				$lessons_out[] = array(
					'title'        => (string) $topic['title'],
					'source'       => array(
						'type'  => 'topic',
						'ld_id' => (int) $topic['ld_id'],
					),
					'content_type' => (string) ( $topic['content_type'] ?? 'text' ),
					'position'     => $position++,
				);
			}

			$modules[] = array(
				'title'   => (string) $lesson['title'],
				'source'  => array(
					'type'  => 'lesson',
					'ld_id' => (int) $lesson['ld_id'],
				),
				'lessons' => $lessons_out,
			);
		}

		$section_count = count( $tree['sections'] ?? array() );
		if ( $section_count > 0 ) {
			$warnings[] = sprintf(
				/* translators: %d: number of LearnDash section headings. */
				_n(
					'%d section heading is flattened (section → module mapping arrives in a later version).',
					'%d section headings are flattened (section → module mapping arrives in a later version).',
					$section_count,
					'gather-grove-courses'
				),
				$section_count
			);
		}

		return array(
			'modules'  => $modules,
			'warnings' => $warnings,
		);
	}

	/**
	 * Total number of GG lessons a plan would create (sum across modules).
	 *
	 * @param array{modules: list<array{lessons: list<mixed>}>} $plan A plan from {@see plan_for_course()}.
	 */
	public function lesson_count( array $plan ): int {
		$total = 0;
		foreach ( $plan['modules'] as $module ) {
			$total += count( $module['lessons'] );
		}
		return $total;
	}
}
