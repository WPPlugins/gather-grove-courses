<?php
/**
 * Elementor dynamic tag — the viewer's standing in this course.
 *
 * @package GatherGrove\Courses\Elementor\DynamicTags
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

/**
 * "Completed" / "In progress" / "Enrolled", and the EMPTY STRING for a viewer
 * with no access.
 *
 * Empty is the designed value, not a gap: this tag is built to drive a card
 * badge, and a badge reading "Not enrolled" on every course a visitor has not
 * bought is noise on a public catalog. Nothing renders, the scaffold CSS
 * collapses the element, and the badge appears exactly when it means something.
 */
final class CourseViewerStatusTag extends AbstractCourseTextTag {

	public function get_name(): string {
		return 'gg_course_viewer_status';
	}

	public function get_title(): string {
		return esc_html__( 'Course: Viewer status', 'gather-grove-courses' );
	}

	public function get_placeholder(): string {
		return esc_html__( 'In progress', 'gather-grove-courses' );
	}

	protected function value( \WP_Post $course ): string {
		$course_id = (int) $course->ID;
		$member_id = CourseTagHelper::current_member_id();
		if ( $member_id <= 0 ) {
			return '';
		}

		if ( ! CourseTagHelper::service( 'enrollment.access_policy' )->can_view_course( $member_id, $course_id ) ) {
			return '';
		}

		$total = CourseTagHelper::lesson_total( $course_id );
		if ( $total <= 0 ) {
			return esc_html__( 'Enrolled', 'gather-grove-courses' );
		}

		$completed = CourseTagHelper::lessons_completed( $course_id, $member_id );

		if ( $completed >= $total ) {
			return esc_html__( 'Completed', 'gather-grove-courses' );
		}

		return $completed > 0
			? esc_html__( 'In progress', 'gather-grove-courses' )
			: esc_html__( 'Enrolled', 'gather-grove-courses' );
	}
}
