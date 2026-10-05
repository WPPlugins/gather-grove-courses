<?php
/**
 * `[gather_grove_interactive]` — any registered widget on any page.
 *
 * @package GatherGrove\Core\Interactive
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Interactive;

defined( 'ABSPATH' ) || exit;

/**
 * Spec §1.4:
 *
 * ```
 * [gather_grove_interactive widget="gts/saturation-explorer" id="sat-1" drive="18"]
 * [gather_grove_interactive widget="gg/flashcards" config='{"cards":[{"front":"Om","back":"…"}]}']
 * ```
 *
 * Every other attribute is an option, validated through the widget's schema
 * exactly as a lesson block's config is (`list` values as comma-separated
 * text). `items` can't be written as attributes, so they come from the JSON
 * `config` attribute, which is validated the same way; a named attribute wins
 * over the same key in `config`.
 *
 * Saved progress (§6.1) is keyed `post:{id}:{instance}`. The instance is the
 * `id` attribute when given, else a hash of the widget and its config, so
 * adding a widget above this one never orphans what a member saved here.
 */
final class Shortcode {

	public const TAG = 'gather_grove_interactive';

	private const RESERVED = array( 'widget', 'id', 'caption', 'config' );

	private function __construct() {
	}

	public static function register_hooks(): void {
		add_action( 'init', array( __CLASS__, 'register' ) );
	}

	public static function register(): void {
		add_shortcode( self::TAG, array( __CLASS__, 'render' ) );
	}

	/**
	 * @param array<string, string>|string $atts
	 */
	public static function render( $atts ): string {
		$atts = is_array( $atts ) ? $atts : array();
		$slug = strtolower( trim( (string) ( $atts['widget'] ?? '' ) ) );
		if ( ! Config::valid_slug( $slug ) ) {
			return current_user_can( 'edit_posts' ) ? Renderer::notice() : '';
		}

		$raw = array();
		if ( isset( $atts['config'] ) ) {
			$decoded = json_decode( html_entity_decode( (string) $atts['config'], ENT_QUOTES ), true );
			if ( is_array( $decoded ) ) {
				$raw = $decoded;
			}
		}
		foreach ( $atts as $key => $value ) {
			if ( is_string( $key ) && ! in_array( $key, self::RESERVED, true ) ) {
				$raw[ $key ] = $value;
			}
		}

		$config = Config::sanitize( $slug, $raw ) ?? array();

		$instance = isset( $atts['id'] )
			? (string) preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $atts['id'] )
			: substr( md5( $slug . (string) wp_json_encode( $config ) ), 0, 12 );

		$post_id = (int) get_the_ID();
		$context = $post_id > 0 && '' !== $instance ? StateContext::build( 'post', $post_id, substr( $instance, 0, 64 ) ) : '';

		return Renderer::render(
			$slug,
			$config,
			array(
				'context' => $context,
				'block'   => $instance,
				'caption' => (string) ( $atts['caption'] ?? '' ),
				'surface' => 'shortcode',
			)
		);
	}
}
