<?php
/**
 * A course's description, trimmed for a card.
 *
 * @package GatherGrove\Courses\Support
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Support;

defined( 'ABSPATH' ) || exit;

/**
 * One pipeline for "show me a short, plain-text version of this course's
 * description".
 *
 * ## 🚨 Why
 *
 * There were three, at three different word counts, and one was missing a
 * step. `CourseCardWidget` and `CourseCatalogWidget` both did
 * `strip_shortcodes()` → `wp_strip_all_tags()` → `wp_trim_words()`;
 * `CourseDescriptionTag` skipped `strip_shortcodes()`, so a studio whose
 * course description contains a shortcode — a gallery, a button, anything —
 * got the raw `[shortcode …]` text rendered into the description on every
 * surface that tag feeds. Not cosmetic, and not something the other two
 * copies' correctness would ever reveal.
 *
 * ⚠ The differing word counts are kept, as arguments. They are a real design
 * choice per surface (a card is not a catalog tile is not a dynamic tag); the
 * pipeline was never supposed to differ.
 *
 * @since 1.30.0
 */
final class Excerpts {

	/**
	 * A trimmed, plain-text description for a course.
	 *
	 * Prefers the manual excerpt, falls back to the body.
	 *
	 * @param int    $words Maximum words; 0 or fewer yields ''.
	 * @param string $more  Appended when the text is trimmed.
	 */
	public static function for_course( \WP_Post $post, int $words, string $more = '…' ): string {
		if ( $words <= 0 ) {
			return '';
		}

		$raw = '' !== trim( (string) $post->post_excerpt )
			? (string) $post->post_excerpt
			: (string) $post->post_content;

		// 🔑 `strip_shortcodes()` FIRST. Stripping tags first leaves the
		// shortcode's own square-bracket text behind, which is what a reader
		// then sees in the middle of a course description.
		$text = trim( wp_strip_all_tags( strip_shortcodes( $raw ) ) );

		if ( '' === $text ) {
			return '';
		}

		return wp_trim_words( $text, $words, $more );
	}
}
