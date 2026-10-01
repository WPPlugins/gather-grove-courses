<?php
/**
 * Elementor dynamic tag — the current course's title.
 *
 * @package GatherGrove\Courses\Elementor\DynamicTags
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class CourseTitleTag extends AbstractCourseTextTag {

	public function get_name(): string {
		return 'gg_course_title';
	}

	public function get_title(): string {
		return esc_html__( 'Course: Title', 'gather-grove-courses' );
	}

	public function get_placeholder(): string {
		return esc_html__( 'Foundations of Breathwork', 'gather-grove-courses' );
	}

	protected function value( \WP_Post $course ): string {
		return (string) get_the_title( $course );
	}
}
