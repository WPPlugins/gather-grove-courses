<?php
/**
 * The runtime's handles, and loading a widget's own.
 *
 * @package GatherGrove\Core\Interactive
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Interactive;

use GatherGrove\Core\Core;
use GatherGrove\Core\REST\Nonce;

defined( 'ABSPATH' ) || exit;

/**
 * Everything boots through the dependency API: `gg-interactive` (the
 * runtime, `window.ggInteractive`) and its stylesheet, plus one script handle
 * per built-in widget that depends on it. The only thing that crosses from
 * PHP is one `window.ggInteractiveConfig = {…};` line added with
 * `wp_add_inline_script()`.
 *
 * Assets load only on a page that rendered a widget: the renderer enqueues
 * them, nothing enqueues them globally.
 */
final class Assets {

	public const RUNTIME = 'gg-interactive';
	public const STYLE   = 'gg-interactive';

	/** Built-in widget slug => script file under assets/js/interactive/. */
	public const BUILTIN_SCRIPTS = array(
		'gg/flashcards' => 'gg-flashcards.js',
		'gg/hotspots'   => 'gg-hotspots.js',
		'gg/compare'    => 'gg-compare.js',
		'gg/steps'      => 'gg-steps.js',
	);

	private function __construct() {
	}

	public static function builtin_handle( string $slug ): string {
		return 'gg-interactive-' . substr( $slug, 3 );
	}

	/**
	 * Register the runtime, the shared stylesheet and the built-in widget
	 * scripts. Idempotent.
	 */
	public static function register(): void {
		if ( wp_script_is( self::RUNTIME, 'registered' ) ) {
			return;
		}

		Nonce::register_script();

		wp_register_style( self::STYLE, Core::asset_url( 'assets/css/gg-interactive.css' ), array(), Core::VERSION );

		wp_register_script(
			self::RUNTIME,
			Core::asset_url( 'assets/js/gg-interactive.js' ),
			array( Nonce::HANDLE ),
			Core::VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		$config = array(
			'stateUrl' => esc_url_raw( StateRest::url() ),
			'nonce'    => Nonce::for_output(),
			'loggedIn' => is_user_logged_in(),
			'i18n'     => self::strings(),
		);
		wp_add_inline_script( self::RUNTIME, 'window.ggInteractiveConfig = ' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );

		foreach ( self::BUILTIN_SCRIPTS as $slug => $file ) {
			wp_register_script(
				self::builtin_handle( $slug ),
				Core::asset_url( 'assets/js/interactive/' . $file ),
				array( self::RUNTIME ),
				Core::VERSION,
				array(
					'in_footer' => true,
					'strategy'  => 'defer',
				)
			);
		}
	}

	/**
	 * The built-in widgets' words, translated here so the scripts need no
	 * `wp-i18n` dependency. `%1$d` / `%2$d` are filled in by the widget.
	 *
	 * @return array<string, string>
	 */
	private static function strings(): array {
		return array(
			'logIn'      => __( 'Log in to save your progress.', 'gather-grove-core' ),
			'flip'       => __( 'Flip card', 'gather-grove-core' ),
			'gotIt'      => __( 'Got it', 'gather-grove-core' ),
			'again'      => __( 'Again', 'gather-grove-core' ),
			'restart'    => __( 'Start over', 'gather-grove-core' ),
			/* translators: 1: cards still to learn, 2: cards in the deck. */
			'cardsLeft'  => __( '%1$d of %2$d left', 'gather-grove-core' ),
			'deckDone'   => __( 'Every card done. Nice work.', 'gather-grove-core' ),
			'front'      => __( 'Front', 'gather-grove-core' ),
			'back'       => __( 'Back', 'gather-grove-core' ),
			/* translators: %d: the point's number. */
			'point'      => __( 'Point %d', 'gather-grove-core' ),
			'close'      => __( 'Close', 'gather-grove-core' ),
			/* translators: 1: points opened, 2: points in the image. */
			'pointsSeen' => __( '%1$d of %2$d opened', 'gather-grove-core' ),
			'before'     => __( 'Before', 'gather-grove-core' ),
			'after'      => __( 'After', 'gather-grove-core' ),
			'divider'    => __( 'Drag to compare', 'gather-grove-core' ),
			'play'       => __( 'Play', 'gather-grove-core' ),
			'pause'      => __( 'Pause', 'gather-grove-core' ),
			/* translators: %s: the clip's label, e.g. "Before". */
			'listenTo'   => __( 'Listen to %s', 'gather-grove-core' ),
			'next'       => __( 'Next', 'gather-grove-core' ),
			'previous'   => __( 'Back', 'gather-grove-core' ),
			/* translators: 1: this step's number, 2: how many steps. */
			'stepOf'     => __( 'Step %1$d of %2$d', 'gather-grove-core' ),
		);
	}

	/**
	 * Enqueue the runtime plus one widget's own script and style.
	 *
	 * @param array<string, mixed> $widget A registry entry.
	 */
	public static function enqueue_widget( array $widget ): void {
		self::register();

		wp_enqueue_style( self::STYLE );
		wp_enqueue_script( self::RUNTIME );

		if ( '' !== $widget['style'] ) {
			wp_enqueue_style( $widget['style'] );
		}
		wp_enqueue_script( $widget['script'] );
	}

	/**
	 * Enqueue the runtime and every registered widget's script and style, for
	 * an editing surface that previews whichever widget the author picks (the
	 * Courses builder, the block editor). A widget script only `define()`s,
	 * so loading them all mounts nothing.
	 */
	public static function enqueue_all(): void {
		self::register();
		wp_enqueue_style( self::STYLE );
		wp_enqueue_script( self::RUNTIME );
		foreach ( WidgetRegistry::all() as $widget ) {
			if ( '' !== $widget['style'] ) {
				wp_enqueue_style( $widget['style'] );
			}
			wp_enqueue_script( $widget['script'] );
		}
	}
}
