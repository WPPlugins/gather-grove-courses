<?php
/**
 * `[gather_grove_video]` and `[gather_grove_audio]`.
 *
 * @package GatherGrove\Core\Player
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Player;

defined( 'ABSPATH' ) || exit;

/**
 * The player on any page (spec Part 3):
 *
 *     [gather_grove_video url="https://…/class.mp4" poster="https://…/frame.jpg"]
 *     [gather_grove_audio url="https://…/meditation.mp3"]
 *
 * A YouTube or Vimeo link plays in that service's own player; a file you host
 * gets the Gather Grove player with speed, keyboard and the studio's colours.
 * Nothing is saved: a shortcode keeps no resume position and gates nothing.
 */
final class Shortcodes {

	public const VIDEO = 'gather_grove_video';
	public const AUDIO = 'gather_grove_audio';

	private function __construct() {
	}

	public static function register_hooks(): void {
		add_action( 'init', array( __CLASS__, 'register' ) );
	}

	public static function register(): void {
		add_shortcode( self::VIDEO, array( __CLASS__, 'video' ) );
		add_shortcode( self::AUDIO, array( __CLASS__, 'audio' ) );
	}

	/**
	 * @param array<string, string>|string $atts
	 */
	public static function video( $atts ): string {
		return self::render( 'video', $atts );
	}

	/**
	 * @param array<string, string>|string $atts
	 */
	public static function audio( $atts ): string {
		return self::render( 'audio', $atts );
	}

	/**
	 * @param array<string, string>|string $atts
	 */
	private static function render( string $type, $atts ): string {
		$atts = is_array( $atts ) ? $atts : array();
		$url  = isset( $atts['url'] ) ? (string) $atts['url'] : (string) ( $atts['src'] ?? '' );
		$html = Renderer::render(
			$url,
			$type,
			array( 'poster' => isset( $atts['poster'] ) ? (string) $atts['poster'] : '' )
		);
		if ( '' !== $html ) {
			Assets::enqueue();
		}

		return $html;
	}
}
