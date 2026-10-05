<?php
/**
 * Boot for the Interactive payload.
 *
 * @package GatherGrove\Core\Interactive
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Interactive;

defined( 'ABSPATH' ) || exit;

/**
 * `courses-interactive-and-listening-spec-draft.md` Part 1 (0.72.0): live,
 * scripted widgets that authors pick and configure and never paste. A
 * registry plugins fill on `gather_grove/interactive/register`, one renderer,
 * the `gg-interactive` browser runtime, the `[gather_grove_interactive]`
 * shortcode, a per-member progress store, and four built-in widgets.
 *
 * Core's rather than Courses' (Rob, 2026-10-05, decision 1) so a page, a
 * Communities post or a Pulse landing page can host a widget without Courses.
 * host surface (a lesson block, say) offers widgets is that host's call.
 *
 * Every hook here is dormant until WordPress asks: no asset loads on a page
 * that renders no widget, and the state table is created on first write.
 */
final class Interactive {

	private function __construct() {
	}

	public static function register_hooks(): void {
		add_action( WidgetRegistry::HOOK, array( BuiltinWidgets::class, 'register' ), 5 );
		Shortcode::register_hooks();
		StateRest::register_hooks();
		PreviewRest::register_hooks();
		Block::register_hooks();
		StateStore::register_hooks();

		// Elementor (spec §7.2, decision 4): dormant unless Elementor loads.
		add_action( 'elementor/elements/categories_registered', array( __CLASS__, 'register_elementor_category' ) );
		add_action( 'elementor/widgets/register', array( __CLASS__, 'register_elementor_widget' ) );
	}

	/**
	 * The shared "Gather Grove" panel category. Every GG plugin registers it
	 * under the same slug and title; Elementor keeps one.
	 *
	 * @param object $elements_manager Elementor's Elements_Manager.
	 */
	public static function register_elementor_category( $elements_manager ): void {
		if ( ! is_object( $elements_manager ) || ! method_exists( $elements_manager, 'add_category' ) ) {
			return;
		}
		$elements_manager->add_category(
			ElementorWidget::CATEGORY,
			array(
				'title' => esc_html__( 'Gather Grove', 'gather-grove-core' ),
				'icon'  => 'eicon-apps',
			)
		);
	}

	/**
	 * @param object $widgets_manager Elementor's Widgets_Manager.
	 */
	public static function register_elementor_widget( $widgets_manager ): void {
		if ( ! is_object( $widgets_manager ) || ! method_exists( $widgets_manager, 'register' ) || ! class_exists( \Elementor\Widget_Base::class ) ) {
			return;
		}
		$widgets_manager->register( new ElementorWidget() );
	}
}
