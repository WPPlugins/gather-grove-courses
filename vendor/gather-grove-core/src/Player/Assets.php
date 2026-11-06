<?php
/**
 * The player's script and stylesheet, and the config they read.
 *
 * @package GatherGrove\Core\Player
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Player;

use GatherGrove\Core\Core;

defined( 'ABSPATH' ) || exit;

/**
 * `gg-player` (script + style), registered once from the winning core copy.
 * A host enqueues it where media renders: the shortcodes and the Elementor
 * widgets do it themselves; Courses depends on it for lessons. The only thing
 * that crosses from PHP is one `window.ggPlayerConfig = {…};` line.
 */
final class Assets {

	public const HANDLE        = 'gg-player';
	public const RATES_FILTER  = 'gather_grove/player/rates';
	public const DEFAULT_RATES = array( 0.75, 1.0, 1.25, 1.5, 1.75, 2.0 );

	private function __construct() {
	}

	public static function register(): void {
		if ( wp_script_is( self::HANDLE, 'registered' ) ) {
			return;
		}

		wp_register_style( self::HANDLE, Core::asset_url( 'assets/css/gg-player.css' ), array(), Core::VERSION );
		wp_register_script( self::HANDLE, Core::asset_url( 'assets/js/gg-player.js' ), array(), Core::VERSION, true );
		wp_add_inline_script( self::HANDLE, 'window.ggPlayerConfig = ' . wp_json_encode( self::config(), JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}

	public static function enqueue(): void {
		self::register();
		wp_enqueue_style( self::HANDLE );
		wp_enqueue_script( self::HANDLE );
	}

	/**
	 * The rates the speed menu offers and the control strip's words.
	 *
	 * @return array{rates: list<float>, i18n: array<string, string>}
	 */
	public static function config(): array {
		return array(
			'rates' => self::rates(),
			'i18n'  => array(
				'play'           => __( 'Play', 'gather-grove-core' ),
				'pause'          => __( 'Pause', 'gather-grove-core' ),
				'back'           => __( 'Back 15 seconds', 'gather-grove-core' ),
				'forward'        => __( 'Forward 15 seconds', 'gather-grove-core' ),
				'seek'           => __( 'Seek', 'gather-grove-core' ),
				'mute'           => __( 'Mute', 'gather-grove-core' ),
				'unmute'         => __( 'Unmute', 'gather-grove-core' ),
				'volume'         => __( 'Volume', 'gather-grove-core' ),
				'speed'          => __( 'Playback speed', 'gather-grove-core' ),
				'fullscreen'     => __( 'Full screen', 'gather-grove-core' ),
				'exitFullscreen' => __( 'Exit full screen', 'gather-grove-core' ),
			),
		);
	}

	/**
	 * The speed menu's rates after `gather_grove/player/rates`: numeric,
	 * clamped to what browsers honour (0.25–4), de-duplicated, ascending, and
	 * never empty.
	 *
	 * @return list<float>
	 */
	public static function rates(): array {
		$filtered = apply_filters( self::RATES_FILTER, self::DEFAULT_RATES );

		$rates = array();
		foreach ( (array) $filtered as $rate ) {
			if ( ! is_numeric( $rate ) ) {
				continue;
			}
			$rate = round( (float) $rate, 2 );
			if ( $rate >= 0.25 && $rate <= 4.0 ) {
				$rates[] = $rate;
			}
		}

		$rates = array_values( array_unique( $rates, SORT_REGULAR ) );
		sort( $rates );

		return array() !== $rates ? $rates : self::DEFAULT_RATES;
	}
}
