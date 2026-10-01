<?php
/**
 * Elementor dynamic tag — the viewer's "N of M lessons" progress line.
 *
 * @package GatherGrove\Courses\Elementor\DynamicTags
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

/**
 * The readable companion to {@see CourseProgressPercentTag} — "3 of 12 lessons".
 * Viewer-relative and safe for anonymous viewers (renders "0 of 12 lessons").
 */
final class CourseProgressFractionTag extends AbstractCourseTextTag {

	public function get_name(): string {
		return 'gg_course_progress_fraction';
	}

	public function get_title(): string {
		return esc_html__( 'Course: Progress (N of M)', 'gather-grove-courses' );
	}

	public function get_placeholder(): string {
		return esc_html__( '5 of 12 lessons', 'gather-grove-courses' );
	}

	protected function value( \WP_Post $course ): string {
		$course_id = (int) $course->ID;
		$total     = CourseTagHelper::lesson_total( $course_id );
		if ( $total <= 0 ) {
			return '';
		}

		$completed = CourseTagHelper::lessons_completed( $course_id, CourseTagHelper::current_member_id() );

		return sprintf(
			/* translators: 1: lessons completed, 2: total published lessons. */
			_n( '%1$s of %2$s lesson', '%1$s of %2$s lessons', $total, 'gather-grove-courses' ),
			number_format_i18n( $completed ),
			number_format_i18n( $total )
		);
	}
}
