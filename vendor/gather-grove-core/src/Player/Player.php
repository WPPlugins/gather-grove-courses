<?php
/**
 * Boot for the Player payload.
 *
 * @package GatherGrove\Core\Player
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Player;

defined( 'ABSPATH' ) || exit;

/**
 * `courses-interactive-and-listening-spec-draft.md` Part 3 (core 0.74.0): the
 * audio and video player moved out of Courses so every Gather Grove plugin
 * and any page gets it. {@see Renderer}, `gg-player.js` / `gg-player.css`
 * ({@see Assets}), the `[gather_grove_video]` / `[gather_grove_audio]`
 * shortcodes, and the Elementor Video Player and Audio Player widgets.
 *
 * Named Player, not Media: "Gather Grove Media" is the planned image plugin.
 *
 * Tier-neutral. The Elementor widgets register only while
 * `gather_grove/player/elementor_widgets` is true; a plugin that offers them
 * turns it on, so core decides nothing about who gets them.
 */
final class Player {

	public const ELEMENTOR_FILTER = 'gather_grove/player/elementor_widgets';

	private function __construct() {
	}

	public static function register_hooks(): void {
		Shortcodes::register_hooks();
		add_action( 'elementor/widgets/register', array( __CLASS__, 'register_elementor_widgets' ) );
	}

	/**
	 * @param object $widgets_manager Elementor's Widgets_Manager.
	 */
	public static function register_elementor_widgets( $widgets_manager ): void {
		if ( ! apply_filters( self::ELEMENTOR_FILTER, false ) ) {
			return;
		}
		if ( ! is_object( $widgets_manager ) || ! method_exists( $widgets_manager, 'register' ) || ! class_exists( \Elementor\Widget_Base::class ) ) {
			return;
		}
		$widgets_manager->register( new VideoPlayerWidget() );
		$widgets_manager->register( new AudioPlayerWidget() );
	}
}
