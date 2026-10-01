<?php
/**
 * The course-nav module wrapper, rendered one way.
 *
 * @package GatherGrove\Courses\Frontend
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * The `<details>` wrapper around one module's lessons in the course nav.
 *
 * ## 🚨 Why this is shared
 *
 * `LessonNavigatorWidget`'s docblock says it "renders the same
 * `.gg-courses-nav` markup as `PlayerView::render_nav()` … so a nav matches
 * the native one exactly", and it pulls `player.css` verbatim through
 * `get_style_depends()`. It had not matched since 1.18.0: the player moved to
 * `<details>`/`<summary>` with `data-gg-module` and a lesson count, and the
 * widget kept emitting a plain `<div>` with an `<h3>`. So a studio composing
 * a custom player in Elementor got a nav whose modules cannot collapse —
 * `player.js` targets `data-gg-module` and finds nothing — styled against a
 * sheet written for different markup.
 *
 * ⚠ `<details>`, for the reason 1.18.0 chose it: collapsing works with **no
 * JS at all**, and the keyboard and screen-reader behaviour comes from the
 * platform rather than an `aria-expanded` dance. Every module renders `open`,
 * so a member whose script never runs sees exactly what shipped before;
 * `player.js` only ever *closes* what they previously closed.
 *
 * @since 1.30.0
 */
final class NavModule {

	/**
	 * The opening `<details>` and its `<summary>`.
	 *
	 * @param array<string, mixed> $module       Outline module: `id`, `title`, `lessons`.
	 * @param bool                 $show_heading Render the module title. The Lesson
	 *                                           Navigator widget lets a studio hide
	 *                                           headings; the summary still carries
	 *                                           the count, so the control stays usable.
	 */
	public static function open_tag( array $module, bool $show_heading = true ): string {
		$lessons = is_array( $module['lessons'] ?? null ) ? $module['lessons'] : array();
		$count   = count( $lessons );

		$html = '<details class="gg-courses-nav__module" data-gg-module="' . esc_attr( (string) ( $module['id'] ?? 0 ) ) . '" open>'
			. '<summary class="gg-courses-nav__module-summary">';

		if ( $show_heading ) {
			$html .= '<h3 class="gg-courses-nav__module-title">' . esc_html( (string) ( $module['title'] ?? '' ) ) . '</h3>';
		}

		// The count is what makes a collapsed module still say something. It is
		// also the only hint that an empty module IS empty rather than closed.
		$html .= '<span class="gg-courses-nav__module-count">'
			. esc_html(
				sprintf(
					/* translators: 1: number of lessons in the module, 2: the studio's word for lesson(s), lowercase, already singular or plural to match the number. */
					_n( '%1$d %2$s', '%1$d %2$s', $count, 'gather-grove-courses' ),
					$count,
					\GatherGrove\Courses\Support\Wording::lower_for_count( 'lesson', $count )
				)
			)
			. '</span>'
			. '</summary>';

		return $html;
	}

	/**
	 * The closing tag for the lesson list and its module.
	 */
	public static function close_tag(): string {
		return '</ul></details>';
	}
}
