<?php
/**
 * Elementor dynamic tag — published lesson count for the current course.
 *
 * @package GatherGrove\Courses\Elementor\DynamicTags
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

/**
 * Formatted ("12 lessons"), not a bare integer. A card's meta line is the only
 * consumer, and a bare number there would need a hardcoded "lessons" label
 * sitting beside it in the template — untranslatable, and wrong at 1.
 */
final class CourseLessonCountTag extends AbstractCourseTextTag {

	public function get_name(): string {
		return 'gg_course_lesson_count';
	}

	public function get_title(): string {
		return esc_html__( 'Course: Lesson count', 'gather-grove-courses' );
	}

	public function get_placeholder(): string {
		return esc_html__( '12 lessons', 'gather-grove-courses' );
	}

	protected function value( \WP_Post $course ): string {
		$total = CourseTagHelper::lesson_total( (int) $course->ID );
		if ( $total <= 0 ) {
			return '';
		}

		return sprintf(
			/* translators: %s: number of published lessons. */
			_n( '%s lesson', '%s lessons', $total, 'gather-grove-courses' ),
			number_format_i18n( $total )
		);
	}
}
