<?php
/**
 * Elementor dynamic tag — module count for the current course.
 *
 * @package GatherGrove\Courses\Elementor\DynamicTags
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

/**
 * Counts rows from `ModuleRepository::list_for_course()` — the repository
 * exposes no COUNT method, and a course's module list is small enough that
 * fetching it is cheaper than adding one.
 */
final class CourseModuleCountTag extends AbstractCourseTextTag {

	public function get_name(): string {
		return 'gg_course_module_count';
	}

	public function get_title(): string {
		return esc_html__( 'Course: Module count', 'gather-grove-courses' );
	}

	public function get_placeholder(): string {
		return esc_html__( '4 modules', 'gather-grove-courses' );
	}

	protected function value( \WP_Post $course ): string {
		$modules = (array) CourseTagHelper::service( 'modules.repository' )->list_for_course( (int) $course->ID );
		$total   = count( $modules );
		if ( $total <= 0 ) {
			return '';
		}

		return sprintf(
			/* translators: %s: number of modules. */
			_n( '%s module', '%s modules', $total, 'gather-grove-courses' ),
			number_format_i18n( $total )
		);
	}
}
