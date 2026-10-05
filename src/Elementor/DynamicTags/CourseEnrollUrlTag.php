<?php
/**
 * Elementor dynamic tag — the course's checkout / enrolment destination.
 *
 * @package GatherGrove\Courses\Elementor\DynamicTags
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

/**
 * Routes through the same `gather_grove/courses/enroll_url` seam the player's
 * locked view and the Enroll Button both use, so all three agree about where
 * "enrol" goes.
 *
 * **An empty value is the contract, not a failure.** The filter defaults to ''
 * until a commerce workstream wires checkout; an unfiltered site renders no
 * link, which matches the locked view rendering no CTA. A button bound to this
 * tag simply has no href — deliberately preferable to sending a member to a
 * checkout that does not exist.
 */
final class CourseEnrollUrlTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_course_enroll_url';
	}

	public function get_title(): string {
		return esc_html__( 'Course: Enrol URL', 'gather-grove-courses' );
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
		return home_url( '/checkout/' );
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

		/** This filter is documented at its canonical site in PlayerView::render_enroll_cta(). */
		// A bare URL with no slot beside it, so the answerer can send it to
		// a page that still offers a code (Booking's review-and-pay page).
		$url = (string) apply_filters(
			'gather_grove/courses/enroll_url',
			'',
			(int) $course->ID,
			CourseTagHelper::current_member_id(),
			\GatherGrove\Courses\Support\EnrollCtaSlot::SURFACE_LINK
		);

		if ( '' !== $url ) {
			echo esc_url( $url );
		}
	}
}
