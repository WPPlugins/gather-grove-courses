<?php
/**
 * Shared base for the TEXT-category course dynamic tags.
 *
 * @package GatherGrove\Courses\Elementor\DynamicTags
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

/**
 * Boilerplate every text tag repeats: the group, the TEXT category, the
 * editor-placeholder branch and the resolve-or-render-nothing guard. Subclasses
 * supply a name, a title, a placeholder and {@see value()}.
 *
 * **Rendering nothing is the designed empty state.** A tag whose course has no
 * value for it emits the empty string, and the scaffold CSS collapses the
 * element — the same contract Booking's tags follow, so a studio can drop a tag
 * into a template without every course needing that field filled in.
 */
abstract class AbstractCourseTextTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_group(): string {
		return CourseTagHelper::GROUP;
	}

	/**
	 * @return string[]
	 */
	public function get_categories(): array {
		return array( \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY );
	}

	/**
	 * The tag's value for a resolved, published course. Return '' to render
	 * nothing.
	 */
	abstract protected function value( \WP_Post $course ): string;

	protected function render(): void {
		if ( CourseTagHelper::is_edit_mode() ) {
			echo esc_html( $this->get_placeholder() );
			return;
		}

		$course = CourseTagHelper::resolve_course();
		if ( ! $course instanceof \WP_Post ) {
			return;
		}

		$value = $this->value( $course );
		if ( '' === $value ) {
			return;
		}

		echo esc_html( $value );
	}
}
