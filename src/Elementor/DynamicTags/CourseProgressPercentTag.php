<?php
/**
 * Elementor dynamic tag — the viewer's completion percentage for this course.
 *
 * @package GatherGrove\Courses\Elementor\DynamicTags
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Elementor\DynamicTags;

use GatherGrove\Courses\Progress\ProgressRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Viewer-relative: 0% for an anonymous visitor, so this is safe to drop on a
 * public archive card. Renders nothing when the course has no published lessons
 * (a percentage of zero lessons is a meaningless "0%", not a real state).
 */
final class CourseProgressPercentTag extends AbstractCourseTextTag {

	public function get_name(): string {
		return 'gg_course_progress_percent';
	}

	public function get_title(): string {
		return esc_html__( 'Course: Progress (%)', 'gather-grove-courses' );
	}

	public function get_placeholder(): string {
		return '45%';
	}

	protected function value( \WP_Post $course ): string {
		$course_id = (int) $course->ID;
		$total     = CourseTagHelper::lesson_total( $course_id );
		if ( $total <= 0 ) {
			return '';
		}

		$completed = CourseTagHelper::lessons_completed( $course_id, CourseTagHelper::current_member_id() );
		$pct       = ProgressRepository::percent( $completed, $total );

		/* translators: %s: completion percentage, already localised. */
		return sprintf( __( '%s%%', 'gather-grove-courses' ), number_format_i18n( $pct ) );
	}
}
