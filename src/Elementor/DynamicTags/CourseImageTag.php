<?php
/**
 * Elementor dynamic tag — the course's featured image.
 *
 * @package GatherGrove\Courses\Elementor\DynamicTags
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

/**
 * A `Data_Tag` (not a render tag) so it can be selected from any Elementor image
 * control — the Image widget, a container background, a card media slot.
 *
 * Returns an empty array when the course has no featured image, which Elementor
 * treats as "no image" and emits no `<img>` at all. That is the designed empty
 * state: a card whose course has no artwork collapses to text rather than
 * showing a broken frame or Elementor's grey placeholder on the live site.
 */
final class CourseImageTag extends \Elementor\Core\DynamicTags\Data_Tag {

	public function get_name(): string {
		return 'gg_course_image';
	}

	public function get_title(): string {
		return esc_html__( 'Course: Featured image', 'gather-grove-courses' );
	}

	public function get_group(): string {
		return CourseTagHelper::GROUP;
	}

	/**
	 * @return string[]
	 */
	public function get_categories(): array {
		return array( \Elementor\Modules\DynamicTags\Module::IMAGE_CATEGORY );
	}

	public function get_placeholder(): string {
		return \Elementor\Utils::get_placeholder_image_src();
	}

	/**
	 * @param array<string, mixed> $options Unused; part of Elementor's signature.
	 * @return array{id?: int, url?: string}
	 */
	public function get_value( array $options = array() ): array {
		if ( CourseTagHelper::is_edit_mode() ) {
			return array(
				'id'  => 0,
				'url' => \Elementor\Utils::get_placeholder_image_src(),
			);
		}

		$course = CourseTagHelper::resolve_course();
		if ( ! $course instanceof \WP_Post ) {
			return array();
		}

		$image_id = (int) get_post_thumbnail_id( $course );
		if ( $image_id <= 0 ) {
			return array();
		}

		// wp_get_attachment_image_url() returns false for an attachment whose file
		// is missing — treat that as no image rather than casting false to ''.
		$url = wp_get_attachment_image_url( $image_id, 'full' );

		return array(
			'id'  => $image_id,
			'url' => is_string( $url ) ? $url : '',
		);
	}
}
