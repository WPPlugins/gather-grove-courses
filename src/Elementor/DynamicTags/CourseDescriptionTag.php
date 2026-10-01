<?php
/**
 * Elementor dynamic tag — the current course's short description.
 *
 * @package GatherGrove\Courses\Elementor\DynamicTags
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Elementor\DynamicTags;

use GatherGrove\Courses\Support\Excerpts;

defined( 'ABSPATH' ) || exit;

/**
 * Prefers the hand-written excerpt and falls back to a trimmed slice of the
 * course body.
 *
 * ⚠ The fallback runs the body through `wp_strip_all_tags()` BEFORE trimming and
 * never applies `the_content`. Applying it here would re-enter
 * {@see \GatherGrove\Courses\Frontend\PlayerController::render_into_content()},
 * which injects the whole lesson player — so a card meant to show two lines of
 * description would render an entire classroom inside itself.
 */
final class CourseDescriptionTag extends AbstractCourseTextTag {

	/**
	 * Words kept from the body when a course has no explicit excerpt.
	 */
	private const FALLBACK_WORDS = 28;

	public function get_name(): string {
		return 'gg_course_description';
	}

	public function get_title(): string {
		return esc_html__( 'Course: Description', 'gather-grove-courses' );
	}

	public function get_placeholder(): string {
		return esc_html__( 'A six-week introduction to breath, posture and rest — at your own pace.', 'gather-grove-courses' );
	}

	protected function value( \WP_Post $course ): string {
		$excerpt = trim( (string) $course->post_excerpt );
		if ( '' !== $excerpt ) {
			return $excerpt;
		}

		// ⚠ This used to strip tags without `strip_shortcodes()`, so a
		// description containing a shortcode rendered its raw `[…]` text.
		return Excerpts::for_course( $course, self::FALLBACK_WORDS, '&hellip;' );
	}
}
