<?php
/**
 * Elementor dynamic tag — the current course's permalink.
 *
 * @package GatherGrove\Courses\Elementor\DynamicTags
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

/**
 * The URL a course card's title and button link to.
 *
 * ⚠ Guarded against a zero id on purpose. `get_permalink( 0 )` does not return
 * false — it returns the permalink of the CURRENT GLOBAL POST, so an unresolved
 * course would silently link every card to whatever page the loop happens to sit
 * on. The {@see CourseTagHelper::resolve_course()} guard above is what keeps that
 * from happening; this note is here so nobody "simplifies" it away.
 */
final class CourseUrlTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_course_url';
	}

	public function get_title(): string {
		return esc_html__( 'Course: URL', 'gather-grove-courses' );
	}

	public function get_group(): string {
		return CourseTagHelper::GROUP;
	}

	/**
	 * @return string[]
	 */
	public function get_categories(): array {
		return array( \Elementor\Modules\DynamicTags\Module::URL_CATEGORY );
	}

	public function get_placeholder(): string {
		return home_url( '/courses/sample-course/' );
	}

	protected function render(): void {
		if ( CourseTagHelper::is_edit_mode() ) {
			echo esc_url( $this->get_placeholder() );
			return;
		}

		$course = CourseTagHelper::resolve_course();
		if ( ! $course instanceof \WP_Post ) {
			return;
		}

		$url = get_permalink( $course );
		if ( is_string( $url ) && '' !== $url ) {
			echo esc_url( $url );
		}
	}
}
