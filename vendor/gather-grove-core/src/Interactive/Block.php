<?php
/**
 * The block-editor block `gather-grove/interactive`.
 *
 * @package GatherGrove\Core\Interactive
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Interactive;

use GatherGrove\Core\Core;
use GatherGrove\Core\I18n\Translations;

defined( 'ABSPATH' ) || exit;

/**
 * Spec §7.2 (decision 5). Any registered widget on a page or post, rendered on
 * the server by the same {@see Renderer} as a lesson block, the shortcode and
 * the Elementor widget.
 *
 * Attributes `{ widget, config, caption, instance }`: the lesson block's data
 * plus `instance`, a random id the editor sets once when the block is added,
 * so saved progress is keyed `post:{id}:{instance}` and moving the block
 * never orphans it.
 *
 * The editor script is plain JS on the `wp.*` globals (no build step, like
 * every other core script). Its settings form is generated from the option
 * schema, and the canvas previews the real widget through
 * {@see PreviewRest}: the runtime and every widget script are loaded into
 * the canvas on `enqueue_block_assets`.
 */
final class Block {

	public const NAME          = 'gather-grove/interactive';
	public const EDITOR_SCRIPT = 'gg-interactive-block';

	private function __construct() {
	}

	public static function register_hooks(): void {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'enqueue_block_assets', array( __CLASS__, 'enqueue_canvas_assets' ) );
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'enqueue_editor_config' ) );
	}

	public static function register(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}

		wp_register_script(
			self::EDITOR_SCRIPT,
			Core::asset_url( 'assets/js/gg-interactive-block.js' ),
			array( 'wp-blocks', 'wp-element', 'wp-components', 'wp-block-editor', 'wp-api-fetch', 'wp-i18n' ),
			Core::VERSION,
			true
		);
		// 0.83.0: the script's own fallbacks go through wp.i18n (the labels
		// themselves still arrive translated in window.ggInteractiveBlock).
		Translations::script( self::EDITOR_SCRIPT );

		register_block_type(
			self::NAME,
			array(
				'api_version'     => 3,
				'title'           => __( 'Interactive', 'gather-grove-core' ),
				'category'        => 'widgets',
				'editor_script'   => self::EDITOR_SCRIPT,
				'attributes'      => array(
					'widget'   => array(
						'type'    => 'string',
						'default' => '',
					),
					'config'   => array(
						'type'    => 'object',
						'default' => new \stdClass(),
					),
					'caption'  => array(
						'type'    => 'string',
						'default' => '',
					),
					'instance' => array(
						'type'    => 'string',
						'default' => '',
					),
				),
				'supports'        => array(
					'html'  => false,
					'align' => array( 'wide', 'full' ),
				),
				'render_callback' => array( __CLASS__, 'render' ),
			)
		);
	}

	/**
	 * The editor's data, added only where the block editor loads the script.
	 */
	public static function editor_config(): array {
		return array(
			'widgets'    => WidgetRegistry::for_builder(),
			'previewUrl' => '/gather-grove/core/v1/interactive/preview',
			'i18n'       => array(
				'title'        => __( 'Interactive', 'gather-grove-core' ),
				'description'  => __( 'A live activity: flashcards, a hotspot image, a before-and-after compare, step-by-step, and more.', 'gather-grove-core' ),
				'widget'       => __( 'Widget', 'gather-grove-core' ),
				'choose'       => __( 'Choose a widget…', 'gather-grove-core' ),
				'noWidgets'    => __( 'No interactive widgets are available on this site yet.', 'gather-grove-core' ),
				'settings'     => __( 'Settings', 'gather-grove-core' ),
				'caption'      => __( 'Caption', 'gather-grove-core' ),
				'add'          => __( 'Add', 'gather-grove-core' ),
				'remove'       => __( 'Remove', 'gather-grove-core' ),
				'moveUp'       => __( 'Move up', 'gather-grove-core' ),
				'moveDown'     => __( 'Move down', 'gather-grove-core' ),
				/* translators: %d: the row's number. */
				'itemN'        => __( 'Item %d', 'gather-grove-core' ),
				'chooseImage'  => __( 'Choose image', 'gather-grove-core' ),
				'chooseAudio'  => __( 'Choose audio', 'gather-grove-core' ),
				'replace'      => __( 'Replace', 'gather-grove-core' ),
				'listHelp'     => __( 'Separate items with commas.', 'gather-grove-core' ),
				'loading'      => __( 'Loading preview…', 'gather-grove-core' ),
				'previewError' => __( 'The preview could not load. The block still saves.', 'gather-grove-core' ),
			),
		);
	}

	/**
	 * The runtime and every widget's script and style in the editor canvas,
	 * so the preview is the real widget. Front-end pages load assets only when
	 * the renderer actually renders a widget.
	 */
	public static function enqueue_canvas_assets(): void {
		if ( ! is_admin() ) {
			return;
		}
		Assets::enqueue_all();
	}

	/**
	 * The widget list and strings for the editor script, as one
	 * `window.ggInteractiveBlock = {…};` line before it.
	 */
	public static function enqueue_editor_config(): void {
		if ( wp_script_is( self::EDITOR_SCRIPT, 'registered' ) ) {
			wp_add_inline_script( self::EDITOR_SCRIPT, 'window.ggInteractiveBlock = ' . wp_json_encode( self::editor_config(), JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
		}
	}

	/**
	 * @param array<string, mixed> $attributes
	 */
	public static function render( $attributes ): string {
		$attributes = is_array( $attributes ) ? $attributes : array();
		$slug       = is_string( $attributes['widget'] ?? null ) ? $attributes['widget'] : '';
		if ( ! Config::valid_slug( $slug ) ) {
			return '';
		}

		$config   = Config::sanitize( $slug, $attributes['config'] ?? array() ) ?? array();
		$instance = is_string( $attributes['instance'] ?? null ) ? (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $attributes['instance'] ) : '';
		if ( '' === $instance ) {
			$instance = substr( md5( $slug . (string) wp_json_encode( $config ) ), 0, 12 );
		}
		$post = (int) get_the_ID();

		return Renderer::render(
			$slug,
			$config,
			array(
				'context' => $post > 0 ? StateContext::build( 'post', $post, substr( $instance, 0, 64 ) ) : '',
				'block'   => $instance,
				'caption' => is_string( $attributes['caption'] ?? null ) ? $attributes['caption'] : '',
				'surface' => 'block',
			)
		);
	}
}
