<?php
/**
 * Turns a widget slug and its config into the mount the runtime picks up.
 *
 * @package GatherGrove\Core\Interactive
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Interactive;

defined( 'ABSPATH' ) || exit;

/**
 * Spec §1.4. One renderer behind every surface: a Courses lesson block, the
 * `[gather_grove_interactive]` shortcode, and (P3) the Elementor widget.
 *
 * ```html
 * <figure class="gg-interactive" data-gg-interactive="gg/flashcards"
 *         data-gg-block="b7f2" data-gg-complete="1"
 *         data-gg-state="lesson:412:b7f2.3f9a1c0e5b7d2a46"
 *         data-gg-config="{…}">
 *   <div class="gg-interactive__mount"></div>
 *   <noscript><p class="gg-interactive__fallback">…</p></noscript>
 *   <figcaption class="gg-interactive__caption">…</figcaption>
 * </figure>
 * ```
 *
 * 🚨 **The config is an attribute, never a `<script>` element.** It is
 * `wp_json_encode()`d and `esc_attr()`d, so no author string can leave the
 * attribute, and core keeps its no-hand-written-tags rule (the raw-tag gate,
 * wp.org's "use wp_enqueue commands"). The runtime reads it with
 * `JSON.parse( el.dataset.ggConfig )`.
 *
 * Media is resolved **here**, not in the browser: every `attachment` value
 * becomes `{ id, url, alt, mime }` (images add `width` / `height`), so a
 * widget never calls the media REST API and a logged-out visitor sees the
 * same images a member does. A deleted attachment resolves to null.
 */
final class Renderer {

	public const CONFIG_FILTER = 'gather_grove/interactive/config';
	public const RENDERED      = 'gather_grove/interactive/rendered';

	/**
	 * Every tag and attribute {@see self::render()} and {@see self::notice()}
	 * emit, for a surface that has to echo the markup through `wp_kses()`
	 * (an Elementor widget's `render()`). `wp_kses_post` would strip the
	 * `<noscript>`, leaving the fallback sentence visible to everyone.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function allowed_html(): array {
		$data = array(
			'class'               => true,
			'data-gg-interactive' => true,
			'data-gg-block'       => true,
			'data-gg-complete'    => true,
			'data-gg-state'       => true,
			'data-gg-config'      => true,
		);
		return array(
			'figure'     => $data,
			'div'        => array( 'class' => true ),
			'noscript'   => array(),
			'p'          => array( 'class' => true ),
			'figcaption' => array( 'class' => true ),
		);
	}

	/**
	 * Test seam: `fn( int $id, string $media ): ?array`.
	 *
	 * @var callable|null
	 */
	private static $media_resolver = null;

	private function __construct() {
	}

	/**
	 * @param callable|null $resolver `fn( int $id, string $media ): ?array`, or null for WordPress.
	 */
	public static function set_media_resolver( ?callable $resolver ): void {
		self::$media_resolver = $resolver;
	}

	/**
	 * Render a widget.
	 *
	 * @param string               $slug   The widget slug.
	 * @param array<string, mixed> $config The stored config (re-validated here).
	 * @param array<string, mixed> $args   Rendering options. {
	 *     @type string    $context  Unsigned state context (StateContext::build()), '' for none.
	 *     @type string    $block    Host block id, emitted as data-gg-block.
	 *     @type bool      $complete The host wants a completion signal (only honoured when the widget can complete).
	 *     @type string    $caption  Plain-text caption.
	 *     @type bool|null $notice   Show the "plugin isn't active" notice when the widget is missing. Null: editors only.
	 *     @type string    $surface  Where it renders ('lesson', 'shortcode', …), passed to the hooks.
	 * }
	 */
	public static function render( string $slug, array $config, array $args = array() ): string {
		$widget  = WidgetRegistry::get( $slug );
		$surface = (string) ( $args['surface'] ?? 'page' );

		if ( null === $widget ) {
			$notice = $args['notice'] ?? null;
			if ( null === $notice ) {
				$notice = current_user_can( 'edit_posts' );
			}
			return $notice ? self::notice() : '';
		}

		$config = Config::with_defaults( Config::sanitize_registered( $config, $widget['options'] ), $widget['options'] );
		$config = apply_filters( self::CONFIG_FILTER, $config, $slug, $args );
		$config = is_array( $config ) ? self::resolve_media( $config, $widget['options'] ) : array();

		Assets::enqueue_widget( $widget );

		$attrs = array(
			'class'               => 'gg-interactive gg-interactive--' . sanitize_html_class( str_replace( '/', '-', $slug ) ),
			'data-gg-interactive' => $slug,
		);

		$block = (string) ( $args['block'] ?? '' );
		if ( '' !== $block ) {
			$attrs['data-gg-block'] = $block;
		}
		if ( ! empty( $args['complete'] ) && $widget['can_complete'] ) {
			$attrs['data-gg-complete'] = '1';
		}
		$context = (string) ( $args['context'] ?? '' );
		if ( $widget['has_state'] && '' !== $context && StateContext::valid( $context ) ) {
			$attrs['data-gg-state'] = StateContext::sign( $context, $slug );
		}
		$attrs['data-gg-config'] = (string) wp_json_encode( (object) $config );

		$html = '<figure';
		foreach ( $attrs as $name => $value ) {
			$html .= ' ' . $name . '="' . esc_attr( $value ) . '"';
		}
		$html .= '><div class="gg-interactive__mount"></div>';

		if ( '' !== $widget['fallback'] ) {
			$html .= '<noscript><p class="gg-interactive__fallback">' . esc_html( $widget['fallback'] ) . '</p></noscript>';
		}

		$caption = sanitize_text_field( (string) ( $args['caption'] ?? '' ) );
		if ( '' !== $caption ) {
			$html .= '<figcaption class="gg-interactive__caption">' . esc_html( $caption ) . '</figcaption>';
		}
		$html .= '</figure>';

		do_action( self::RENDERED, $slug, $surface, $args );

		return $html;
	}

	/**
	 * The text a surface shows in place of the widget where no script runs
	 * (excerpts, exports, feeds).
	 */
	public static function fallback_text( string $slug ): string {
		$widget = WidgetRegistry::get( $slug );
		return null === $widget ? '' : $widget['fallback'];
	}

	/**
	 * The notice a manager sees where a missing widget would be. Members see
	 * nothing.
	 */
	public static function notice(): string {
		return '<p class="gg-interactive-notice">'
			. esc_html__( 'This page uses an interactive widget from a plugin that isn\'t active.', 'gather-grove-core' )
			. '</p>';
	}

	/**
	 * @param array<string, mixed>                $config
	 * @param array<string, array<string, mixed>> $options
	 * @return array<string, mixed>
	 */
	private static function resolve_media( array $config, array $options ): array {
		foreach ( $options as $key => $option ) {
			if ( ! array_key_exists( $key, $config ) ) {
				continue;
			}
			if ( 'attachment' === $option['type'] ) {
				$config[ $key ] = self::media( $config[ $key ], (string) $option['media'] );
			} elseif ( 'items' === $option['type'] && is_array( $config[ $key ] ) ) {
				foreach ( $config[ $key ] as $i => $row ) {
					foreach ( $option['fields'] as $fkey => $field ) {
						if ( 'attachment' === $field['type'] && is_array( $row ) && array_key_exists( $fkey, $row ) ) {
							$config[ $key ][ $i ][ $fkey ] = self::media( $row[ $fkey ], (string) $field['media'] );
						}
					}
				}
			}
		}
		return $config;
	}

	/**
	 * @param mixed $id
	 * @return array<string, mixed>|null
	 */
	private static function media( $id, string $media ): ?array {
		$id = is_numeric( $id ) ? (int) $id : 0;
		if ( $id <= 0 ) {
			return null;
		}
		if ( null !== self::$media_resolver ) {
			$out = ( self::$media_resolver )( $id, $media );
			return is_array( $out ) ? $out : null;
		}

		$mime = (string) get_post_mime_type( $id );
		if ( 0 !== strpos( $mime, $media . '/' ) ) {
			return null;
		}

		if ( 'image' === $media ) {
			$src = wp_get_attachment_image_src( $id, 'large' );
			if ( ! $src ) {
				return null;
			}
			return array(
				'id'     => $id,
				'url'    => esc_url_raw( (string) $src[0] ),
				'width'  => (int) $src[1],
				'height' => (int) $src[2],
				'alt'    => sanitize_text_field( (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) ),
				'mime'   => $mime,
			);
		}

		$url = wp_get_attachment_url( $id );
		if ( ! $url ) {
			return null;
		}
		return array(
			'id'   => $id,
			'url'  => esc_url_raw( (string) $url ),
			'alt'  => sanitize_text_field( get_the_title( $id ) ),
			'mime' => $mime,
		);
	}
}
