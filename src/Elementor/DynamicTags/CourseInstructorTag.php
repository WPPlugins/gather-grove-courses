<?php
/**
 * Elementor dynamic tag — the course instructor's display name.
 *
 * @package GatherGrove\Courses\Elementor\DynamicTags
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves `gg_course_instructor_user_id` — a WordPress user id — to a display
 * name, the same way
 * {@see \GatherGrove\Courses\Certificates\CertificateIssuer::instructor_name()}
 * does, so a certificate and a template always name the same person.
 */
final class CourseInstructorTag extends AbstractCourseTextTag {

	public function get_name(): string {
		return 'gg_course_instructor';
	}

	public function get_title(): string {
		return esc_html__( 'Course: Instructor', 'gather-grove-courses' );
	}

	public function get_placeholder(): string {
		return esc_html__( 'Dana Reyes', 'gather-grove-courses' );
	}

	protected function value( \WP_Post $course ): string {
		$instructor_id = (int) get_post_meta( (int) $course->ID, 'gg_course_instructor_user_id', true );
		if ( $instructor_id <= 0 ) {
			return '';
		}

		$user = get_userdata( $instructor_id );

		return ( false !== $user ) ? (string) $user->display_name : '';
	}
}
