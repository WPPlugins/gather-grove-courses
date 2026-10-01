<?php
/**
 * Shared base for every Gather Grove Courses Elementor widget.
 *
 * Centralises the bits every Courses widget repeats: the widget category, the
 * per-placement brand-palette control (core `PaletteControls` trait, ADR 0001
 * payload 3c), the canonical wrapper-opener marker, and the container helpers
 * for resolving the current Member + Courses services. Concrete widgets extend
 * this and implement {@see register_controls()} + {@see render()}.
 *
 * The class extends Elementor's `Widget_Base`, so the file is only ever loaded
 * after `elementor/loaded` (guarded in {@see \GatherGrove\Courses\Elementor\ElementorManager}).
 *
 * @package GatherGrove\Courses\Elementor
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Elementor\Widgets;

use GatherGrove\Core\Elementor\Kit\PaletteControls;
use GatherGrove\Courses\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Base widget. Not registered directly — only its concrete subclasses are.
 */
abstract class AbstractCoursesWidget extends \Elementor\Widget_Base {

	use PaletteControls;

	/**
	 * The Elementor panel category every Courses widget lives under — the SHARED
	 * ecosystem slug `gather-grove` (ecosystem-conventions.md §"Elementor category
	 * slug"), so every Gather Grove plugin's widgets group under one panel. Matches
	 * the category registered in {@see \GatherGrove\Courses\Elementor\ElementorManager::register_categories()}.
	 */
	public const CATEGORY = 'gather-grove';

	/**
	 * Outer wrapper base class shared by all widgets — the type/colour foundation
	 * that the `--gg-color-*` token cascade chains into (mirror of Booking's
	 * `gg-booking-widget-inner`). Styled in `assets/css/frontend/widgets.css`.
	 */
	public const WRAPPER_BASE = 'gg-courses-widget-inner';

	/**
	 * Palette marker class the core wrapper-opener adds only when a placement
	 * chooses a named palette. Keeps any future Kit-armor CSS scoped to Courses
	 * widgets (ecosystem-conventions §7).
	 */
	public const PALETTE_MARKER = 'gg-courses--gg';

	/**
	 * Every Courses widget shows under the single Courses category.
	 *
	 * @return string[]
	 */
	public function get_categories(): array {
		return array( self::CATEGORY );
	}

	/**
	 * Keywords shared by every Courses widget; subclasses merge their own.
	 *
	 * @return string[]
	 */
	public function get_keywords(): array {
		return array( 'gather grove', 'courses', 'lms', 'learning', 'course' );
	}

	/**
	 * The plugin's stylesheet — declared on every widget so the widget styles ship
	 * only on pages that actually render a Courses widget (and inside the editor
	 * preview, which Elementor enqueues from get_style_depends()).
	 *
	 * @return string[]
	 */
	public function get_style_depends(): array {
		return array( \GatherGrove\Courses\Elementor\ElementorManager::STYLE_HANDLE );
	}

	// -------------------------------------------------------------------------
	// Shared render helpers
	// -------------------------------------------------------------------------

	/**
	 * Opens the widget's outer wrapper with the per-placement palette baked in
	 * once (core wrapper-opener seam) — so editor previews, empty / error states
	 * and the main render all carry the same marker + `--gg-color-*` vars. Always
	 * includes {@see WRAPPER_BASE}; the caller adds the widget's own base class +
	 * any state/variant classes.
	 *
	 * @param array<string, mixed> $settings The widget's resolved settings.
	 * @param string               $base     The widget's own wrapper class(es) (e.g. 'gg-courses-card-widget').
	 * @param string               $extra    Optional state/variant classes (plain tokens, not escaped here).
	 */
	protected function wrapper_open( array $settings, string $base, string $extra = '' ): string {
		return $this->gg_widget_wrapper_open(
			$settings,
			array(
				'base'   => trim( self::WRAPPER_BASE . ' ' . $base ),
				'extra'  => $extra,
				'marker' => self::PALETTE_MARKER,
			)
		);
	}

	/**
	 * Registers the standard per-placement palette SELECT (core trait) with a
	 * Courses-flavoured description. Call inside a content controls section.
	 */
	protected function register_courses_palette_control(): void {
		$this->gg_register_palette_control(
			array(
				'description' => esc_html__(
					'Inherit the page brand, use the Gather Grove default, or apply a named palette to this widget.',
					'gather-grove-courses'
				),
			)
		);
	}

	/**
	 * Are we rendering inside the Elementor editor canvas? Concrete widgets branch
	 * on this to draw a sample/placeholder so the studio can style member-scoped
	 * states they couldn't otherwise see (Booking Elementor rule 9).
	 */
	protected function is_editor(): bool {
		return \Elementor\Plugin::$instance->editor->is_edit_mode();
	}

	/**
	 * The current request's Member id (wp_gg_members.id), 0 for anonymous — routed
	 * through the sanctioned `MemberContext` seam (ADR 0004), never
	 * `get_current_user_id()` at the call site.
	 */
	protected function current_member_id(): int {
		return (int) Plugin::instance()->get( 'support.member_context' )->current_member_id();
	}

	/**
	 * Resolve a Courses container service by id. Thin sugar over the plugin
	 * container so widgets read `$this->service( 'library.view' )`.
	 */
	protected function service( string $id ): mixed {
		return Plugin::instance()->get( $id );
	}

	/**
	 * A text setting's trimmed value, or a default when the studio left it empty.
	 *
	 * @param array<string, mixed> $settings The widget's resolved settings.
	 * @param string               $key      The control id.
	 * @param string               $fallback Used when the setting is blank.
	 */
	protected function setting_text( array $settings, string $key, string $fallback ): string {
		$value = trim( (string) ( $settings[ $key ] ?? '' ) );

		return '' === $value ? $fallback : $value;
	}

	/**
	 * Published-course options for a widget's "Select Course" SELECT, keyed by
	 * post id. The leading entry is the empty/placeholder choice. Shared by every
	 * single-course widget (Card, Progress Ring, Curriculum, Enroll Button, …).
	 *
	 * @param string $placeholder Label for the leading empty option.
	 * @return array<string, string>
	 */
	/**
	 * The course `<select>` options, once per request, shared by every widget
	 * type. Keyed by placeholder because the placeholder is part of the list.
	 *
	 * @var array<string, array<string, string>>
	 */
	private static array $course_options = array();

	protected function course_options( string $placeholder ): array {
		// 🚨 **An unbounded catalog query that runs on the FRONT end.**
		// Elementor builds a widget's control stack lazily, and
		// `get_settings_for_display()` triggers it during render — so this
		// admin-only `<select>` source executes on public pages. It is cached
		// per widget TYPE, not per instance, so five Course Cards cost one
		// query; but a page carrying Card + Ring + Curriculum + Enroll Button
		// cost four full-table course reads whose only product was discarded
		// `<option>` labels, growing linearly with the studio's catalog.
		//
		// ⚠ Static, so every widget type shares one read per request — and
		// keyed by placeholder, because the placeholder is part of the result.
		// NOT skipped on the front end: Elementor's setting resolution can
		// consult control definitions, and a missing option list would change
		// what a widget renders.
		if ( isset( self::$course_options[ $placeholder ] ) ) {
			return self::$course_options[ $placeholder ];
		}

		$options = array( '0' => $placeholder );

		$courses = get_posts(
			array(
				'post_type'              => \GatherGrove\Courses\PostTypes\CoursePostType::POST_TYPE,
				'post_status'            => 'publish',
				'numberposts'            => -1,
				'orderby'                => 'title',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);

		foreach ( $courses as $course ) {
			$options[ (string) $course->ID ] = get_the_title( $course );
		}

		self::$course_options[ $placeholder ] = $options;

		return $options;
	}

	/**
	 * Resolves the course id a single-course widget should render: the widget's
	 * `course_id` setting, else — on a singular `gg_course` page — the current
	 * post, so a widget dropped into a Theme Builder course template "just works".
	 *
	 * @param array<string, mixed> $settings The widget's resolved settings.
	 */
	protected function resolve_course_id( array $settings ): int {
		$course_id = absint( $settings['course_id'] ?? 0 );
		if ( $course_id > 0 ) {
			return $course_id;
		}

		if ( is_singular( \GatherGrove\Courses\PostTypes\CoursePostType::POST_TYPE ) ) {
			return (int) get_queried_object_id();
		}

		return 0;
	}
}
