<?php
/**
 * The markup for one piece of media: our element, or the provider's iframe.
 *
 * @package GatherGrove\Core\Player
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Player;

defined( 'ABSPATH' ) || exit;

/**
 * Moved from Courses' `LessonContentRenderer::render_embed()` (core 0.74.0,
 * spec Part 3), byte-for-byte in what it emits, so a lesson, a shortcode, an
 * Elementor widget and a Communities post all get the same player.
 *
 * Two branches, decided by {@see MediaUrl::is_direct()}:
 *
 *   - **Provider URL** (YouTube, Vimeo) → `wp_oembed_get()`, the provider's
 *     own player. We do not drive their iframe APIs.
 *   - **Direct URL** → our own element with native `controls` as the no-JS
 *     floor (`gg-player.js` swaps in the strip once it has mounted),
 *     `playsinline` on video, and a download link for a browser that can't
 *     play the file at all.
 *
 * A host adds its own `data-gg-*` attributes through `$opts['attributes']`
 * (Courses: the lesson, the block and the watch threshold); the renderer
 * emits only what it is given, so nothing outside a lesson can produce a
 * gated element.
 *
 * Returned HTML is fully escaped. A caller that echoes it uses
 * `wp_kses( $html, Renderer::allowed_html() )`.
 */
final class Renderer {

	private function __construct() {
	}

	/**
	 * @param string               $url  Direct media URL or a provider URL.
	 * @param string               $type 'video' or 'audio'; anything else is video.
	 * @param array<string, mixed> $opts {
	 *     @type string                $wrapper_class Class(es) for the outer div. Default `gg-player-media gg-player-media--{type}`.
	 *     @type string                $poster        Poster image URL (video, our element only).
	 *     @type array<string, string> $attributes    Extra `data-gg-*` attributes for our element.
	 * }
	 */
	public static function render( string $url, string $type, array $opts = array() ): string {
		$type = 'audio' === $type ? 'audio' : 'video';
		$url  = esc_url_raw( trim( $url ) );
		if ( '' === $url ) {
			return '';
		}

		$wrapper = isset( $opts['wrapper_class'] ) && is_string( $opts['wrapper_class'] ) && '' !== $opts['wrapper_class']
			? $opts['wrapper_class']
			: 'gg-player-media gg-player-media--' . $type;

		if ( ! MediaUrl::is_direct( $url ) && function_exists( 'wp_oembed_get' ) ) {
			$embed = wp_oembed_get( $url );
			if ( is_string( $embed ) && '' !== $embed ) {
				return '<div class="' . esc_attr( $wrapper . ' gg-courses-embed' ) . '">' . wp_kses( $embed, self::allowed_html() ) . '</div>';
			}
		}

		$attributes = array(
			'class'         => 'gg-courses-media gg-courses-media--' . $type,
			'src'           => $url,
			'preload'       => 'metadata',
			'data-gg-media' => $type,
		);

		$poster = isset( $opts['poster'] ) && is_string( $opts['poster'] ) ? esc_url_raw( trim( $opts['poster'] ) ) : '';
		if ( 'video' === $type && '' !== $poster ) {
			$attributes['poster'] = $poster;
		}

		foreach ( (array) ( $opts['attributes'] ?? array() ) as $name => $value ) {
			if ( is_string( $name ) && 1 === preg_match( '/^data-gg-[a-z][a-z-]{0,30}$/', $name ) && is_scalar( $value ) && '' !== (string) $value ) {
				$attributes[ $name ] = (string) $value;
			}
		}

		$html = '<' . $type;
		foreach ( $attributes as $name => $value ) {
			$html .= ' ' . $name . '="' . ( ( 'src' === $name || 'poster' === $name ) ? esc_url( $value ) : esc_attr( $value ) ) . '"';
		}

		// `controls` is the no-JS floor. `playsinline` keeps iOS from taking
		// inline video into its own fullscreen player on first play.
		$html .= ' controls';
		if ( 'video' === $type ) {
			$html .= ' playsinline';
		}

		$html .= '>'
			. '<a href="' . esc_url( $url ) . '" rel="noopener">' . esc_html__( 'Download this file', 'gather-grove-core' ) . '</a>'
			. '</' . $type . '>';

		return '<div class="' . esc_attr( $wrapper ) . '">' . $html . '</div>';
	}

	/**
	 * Every tag the renderer (and a provider's oEmbed) may emit, for
	 * `wp_kses()`: `wp_kses_post` plus our media elements and provider
	 * iframes.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function allowed_html(): array {
		static $allowed = null;
		if ( null !== $allowed ) {
			return $allowed;
		}

		$allowed = function_exists( 'wp_kses_allowed_html' ) ? (array) wp_kses_allowed_html( 'post' ) : array();
		$media   = array(
			'class'                 => true,
			'src'                   => true,
			'poster'                => true,
			'preload'               => true,
			'controls'              => true,
			'playsinline'           => true,
			'data-gg-media'         => true,
			'data-gg-block'         => true,
			'data-gg-lesson'        => true,
			'data-gg-watch-percent' => true,
			'data-*'                => true,
		);

		$allowed['video']  = $media;
		$allowed['audio']  = $media;
		$allowed['div']    = array_merge( (array) ( $allowed['div'] ?? array() ), array( 'class' => true ) );
		$allowed['a']      = array_merge(
			(array) ( $allowed['a'] ?? array() ),
			array(
				'href' => true,
				'rel'  => true,
			)
		);
		$allowed['iframe'] = array(
			'src'             => true,
			'width'           => true,
			'height'          => true,
			'title'           => true,
			'class'           => true,
			'id'              => true,
			'style'           => true,
			'name'            => true,
			'frameborder'     => true,
			'allow'           => true,
			'allowfullscreen' => true,
			'loading'         => true,
			'referrerpolicy'  => true,
			'sandbox'         => true,
			'scrolling'       => true,
			'marginwidth'     => true,
			'marginheight'    => true,
			'security'        => true,
			'data-*'          => true,
			'aria-label'      => true,
		);

		return $allowed;
	}
}
