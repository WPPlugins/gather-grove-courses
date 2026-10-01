<?php
/**
 * Elementor integration manager for Gather Grove Courses.
 *
 * Registers the `gather-grove-courses` widget category, the 1.0 widget set
 * (ADR 0008), and the widget stylesheet — the latter declared as a dependency
 * on each widget so it (and the design-token cascade beneath it) only ships on
 * pages that actually render a Courses widget, editor preview included. Boots
 * only after Elementor's `elementor/loaded` action; wired from {@see Plugin}.
 *
 * @package GatherGrove\Courses\Elementor
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Elementor;

use GatherGrove\Core\Brand\StyleBridge;
use GatherGrove\Courses\Elementor\Widgets\CourseCardWidget;
use GatherGrove\Courses\Elementor\DynamicTags\CourseTagHelper;
use GatherGrove\Courses\Elementor\DynamicTags\CourseTitleTag;
use GatherGrove\Courses\Elementor\DynamicTags\CourseDescriptionTag;
use GatherGrove\Courses\Elementor\DynamicTags\CourseLessonCountTag;
use GatherGrove\Courses\Elementor\DynamicTags\CourseModuleCountTag;
use GatherGrove\Courses\Elementor\DynamicTags\CourseProgressPercentTag;
use GatherGrove\Courses\Elementor\DynamicTags\CourseProgressFractionTag;
use GatherGrove\Courses\Elementor\DynamicTags\CourseInstructorTag;
use GatherGrove\Courses\Elementor\DynamicTags\CourseViewerStatusTag;
use GatherGrove\Courses\Elementor\DynamicTags\CourseUrlTag;
use GatherGrove\Courses\Elementor\DynamicTags\CourseEnrollUrlTag;
use GatherGrove\Courses\Elementor\DynamicTags\CourseImageTag;
use GatherGrove\Courses\Frontend\FrontendAssets;
use GatherGrove\Courses\Frontend\PlayerController;

defined( 'ABSPATH' ) || exit;

/**
 * Wires Courses into Elementor. One instance, constructed in the container and
 * `init()`-ed from {@see Plugin::register_hooks()} on `gather_grove/courses/loaded`.
 */
final class ElementorManager {

	/**
	 * The shared ecosystem Elementor panel category (ecosystem-conventions.md), so
	 * all Gather Grove plugins' widgets group under one panel. Must match
	 * {@see Widgets\AbstractCoursesWidget::CATEGORY}.
	 */
	public const CATEGORY = 'gather-grove';

	/**
	 * Stylesheet handle declared by every Courses widget via get_style_depends().
	 * Depends on the token cascade so widgets recolour through `--gg-color-*`.
	 */
	public const STYLE_HANDLE = 'gather-grove-courses-widgets';

	/**
	 * The shipped "My Courses" library stylesheet handle (registered by
	 * {@see \GatherGrove\Courses\Library\LibraryController} at render time). The
	 * Library widget reuses it so its mount of {@see \GatherGrove\Courses\Library\LibraryView}
	 * styles correctly inside the editor preview too.
	 */
	public const LIBRARY_STYLE_HANDLE = 'gather-grove-courses-library';

	/**
	 * The shipped lesson-player stylesheet handle (registered by
	 * {@see \GatherGrove\Courses\Frontend\PlayerController} on the player page). The
	 * Lesson Navigator widget reuses it so its `.gg-courses-nav` markup styles
	 * identically to the player's own sidebar, in the editor preview and on pages
	 * that aren't the player.
	 */
	public const PLAYER_STYLE_HANDLE = 'gather-grove-courses-player';


	/**
	 * The native media player's stylesheet + script handles, shared with
	 * {@see \GatherGrove\Courses\Frontend\PlayerController}.
	 *
	 * ⚠ Deliberately the SAME handles the player uses. On a course page that also
	 * carries a media widget, `wp_enqueue_*` is idempotent per handle, so the
	 * files load once and the control strip mounts once. A second handle pointing
	 * at the same file would load it twice and mount twice.
	 */
	public const MEDIA_STYLE_HANDLE  = 'gather-grove-courses-media';
	public const MEDIA_SCRIPT_HANDLE = 'gather-grove-courses-media';

	public function __construct(
		private readonly StyleBridge $style_bridge,
	) {}

	/**
	 * Register Elementor hooks. No-op when Elementor is not loaded, so the call
	 * is safe to make unconditionally from boot.
	 */
	public function init(): void {
		if ( ! did_action( 'elementor/loaded' ) ) {
			return;
		}

		add_action( 'elementor/elements/categories_registered', array( $this, 'register_categories' ) );
		add_action( 'elementor/widgets/register', array( $this, 'register_widgets' ) );
		add_action( 'elementor/dynamic_tags/register', array( $this, 'register_dynamic_tags' ) );
		add_action( 'elementor/frontend/after_register_styles', array( $this, 'register_styles' ) );
		add_action( 'elementor/frontend/after_register_scripts', array( $this, 'register_scripts' ) );
	}

	/**
	 * Add the Courses category to the Elementor panel.
	 *
	 * @param \Elementor\Elements_Manager $elements_manager Elementor's category registry.
	 */
	public function register_categories( \Elementor\Elements_Manager $elements_manager ): void {
		// Registered idempotently across plugins (Elementor dedupes by slug); the
		// shared title keeps the one panel plugin-neutral.
		$elements_manager->add_category(
			self::CATEGORY,
			array(
				'title' => esc_html__( 'Gather Grove', 'gather-grove-courses' ),
				'icon'  => 'eicon-document-file',
			)
		);
	}

	/**
	 * Register the `ggrove_course` dynamic tags.
	 *
	 * **Why these exist.** Every Courses WIDGET resolves its course through
	 * {@see Widgets\AbstractCoursesWidget::resolve_course_id()}, which falls back
	 * to the queried object only when `is_singular( ggrove_course )`. Inside an
	 * Elementor Loop Item on an archive that is false, so a widget resolves
	 * course 0 — and course 0 draws an editor sample in the builder but NOTHING on
	 * the front end. A loop item composed of widgets therefore previews correctly
	 * and ships blank. These tags lead with `get_the_ID()`, which reads the post
	 * the loop just set up, so they are the resolution that survives a loop.
	 *
	 * Ungated on purpose. Course Card is deliberately the free funnel piece a Free
	 * site builds a course landing page with; a dynamic tag is that same public
	 * course data by another route, and gating it would only push studios back to
	 * hand-written shortcodes.
	 *
	 * @param \Elementor\Core\DynamicTags\Manager $dynamic_tags_manager Elementor's tag registry.
	 */
	public function register_dynamic_tags( \Elementor\Core\DynamicTags\Manager $dynamic_tags_manager ): void {
		$dynamic_tags_manager->register_group(
			CourseTagHelper::GROUP,
			array( 'title' => esc_html__( 'Gather Grove Courses', 'gather-grove-courses' ) )
		);

		// TEXT category — the card/hero copy.
		$dynamic_tags_manager->register( new CourseTitleTag() );
		$dynamic_tags_manager->register( new CourseDescriptionTag() );
		$dynamic_tags_manager->register( new CourseLessonCountTag() );
		$dynamic_tags_manager->register( new CourseModuleCountTag() );
		$dynamic_tags_manager->register( new CourseInstructorTag() );

		// TEXT category — viewer-relative. Safe on a public archive: an anonymous
		// viewer reads as 0% / no badge rather than erroring or leaking.
		$dynamic_tags_manager->register( new CourseProgressPercentTag() );
		$dynamic_tags_manager->register( new CourseProgressFractionTag() );
		$dynamic_tags_manager->register( new CourseViewerStatusTag() );

		// URL category.
		$dynamic_tags_manager->register( new CourseUrlTag() );
		$dynamic_tags_manager->register( new CourseEnrollUrlTag() );

		// IMAGE category — a Data_Tag, so it binds to any image control.
		$dynamic_tags_manager->register( new CourseImageTag() );
	}

	/**
	 * Register the Courses widgets.
	 *
	 * @param \Elementor\Widgets_Manager $widgets_manager Elementor's widget registry.
	 */
	public function register_widgets( \Elementor\Widgets_Manager $widgets_manager ): void {
		$widgets_manager->register( new CourseCardWidget() );

		
	}

	/**
	 * Register (not enqueue) the token cascade + the widget stylesheet. The widget
	 * style depends on the tokens handle, so when a widget enqueues the former via
	 * get_style_depends() WordPress pulls in the latter too — keeping both off
	 * pages with no Courses widget. The tier-1 studio brand overrides are inlined
	 * onto the tokens handle (mirror of {@see FrontendAssets::ensure_tokens()}).
	 */
	public function register_styles(): void {
		if ( ! wp_style_is( FrontendAssets::TOKENS_HANDLE, 'registered' ) ) {
			wp_register_style(
				FrontendAssets::TOKENS_HANDLE,
				GATHER_GROVE_COURSES_URL . 'assets/css/tokens/tokens.css',
				array(),
				GATHER_GROVE_COURSES_VERSION
			);

			$studio_overrides = $this->style_bridge->inline_css();
			if ( '' !== $studio_overrides ) {
				wp_add_inline_style( FrontendAssets::TOKENS_HANDLE, wp_strip_all_tags( $studio_overrides ) );
			}
		}

		wp_register_style(
			self::STYLE_HANDLE,
			GATHER_GROVE_COURSES_URL . 'assets/css/frontend/widgets.css',
			array( FrontendAssets::TOKENS_HANDLE ),
			GATHER_GROVE_COURSES_VERSION
		);

		// The Library widget mounts the shipped LibraryView, which is styled by
		// library.css. Register the same handle here (depending on the tokens) so
		// the widget can declare it via get_style_depends() and have it load in the
		// editor preview as well as on the front end.
		if ( ! wp_style_is( self::LIBRARY_STYLE_HANDLE, 'registered' ) ) {
			wp_register_style(
				self::LIBRARY_STYLE_HANDLE,
				GATHER_GROVE_COURSES_URL . 'assets/css/frontend/library.css',
				array( FrontendAssets::TOKENS_HANDLE ),
				GATHER_GROVE_COURSES_VERSION
			);
		}

		// The Lesson Navigator widget renders the player's `.gg-courses-nav` markup;
		// register the player stylesheet here so the widget can declare it (loads in
		// the editor preview + on non-player pages).
		if ( ! wp_style_is( self::PLAYER_STYLE_HANDLE, 'registered' ) ) {
			wp_register_style(
				self::PLAYER_STYLE_HANDLE,
				GATHER_GROVE_COURSES_URL . 'assets/css/frontend/player.css',
				array( FrontendAssets::TOKENS_HANDLE ),
				GATHER_GROVE_COURSES_VERSION
			);
		}

		

		// The media-player widgets. PlayerController only enqueues these on a
		// singular gg_course, so on a landing page they would not exist at all —
		// registering them here is what lets the widgets declare them and pull
		// them in on the pages that actually use one.
		if ( ! wp_style_is( self::MEDIA_STYLE_HANDLE, 'registered' ) ) {
			wp_register_style(
				self::MEDIA_STYLE_HANDLE,
				GATHER_GROVE_COURSES_URL . 'assets/css/frontend/media.css',
				array( FrontendAssets::TOKENS_HANDLE, self::PLAYER_STYLE_HANDLE ),
				GATHER_GROVE_COURSES_VERSION
			);
		}
	}

	/**
	 * Register the media player's script for the media widgets to declare.
	 *
	 * Its own hook rather than riding along with {@see self::register_styles()}:
	 * a method named for styles quietly registering a script is the kind of thing
	 * that gets moved or dropped by someone tidying up.
	 *
	 * As with the stylesheet, this is a *register*, not an enqueue — the widget's
	 * `get_script_depends()` pulls it in on pages that actually use one.
	 */
	public function register_scripts(): void {
		if ( wp_script_is( self::MEDIA_SCRIPT_HANDLE, 'registered' ) ) {
			return;
		}

		wp_register_script(
			self::MEDIA_SCRIPT_HANDLE,
			GATHER_GROVE_COURSES_URL . 'assets/js/media.js',
			array(),
			GATHER_GROVE_COURSES_VERSION,
			true
		);

		// The same config the lesson player ships, from the same builder — a
		// widget offering different playback rates than the player would be a bug
		// nobody would think to look for in the Elementor layer.
		wp_localize_script( self::MEDIA_SCRIPT_HANDLE, 'gatherGroveCoursesMedia', PlayerController::media_config() );
	}
}
