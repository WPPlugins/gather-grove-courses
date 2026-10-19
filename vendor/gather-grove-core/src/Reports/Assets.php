<?php
/**
 * `gg-chart` (Chart.js + core's wrapper) and the hub's own script and style.
 *
 * @package GatherGrove\Core\Reports
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Reports;

use GatherGrove\Core\Brand\Admin\BrandSettingsPage;
use GatherGrove\Core\Core;
use GatherGrove\Core\I18n\Translations;

defined( 'ABSPATH' ) || exit;

/**
 * Registered once, from the winning core copy (the Player\Assets pattern):
 *
 *  - `gg-chartjs` — Chart.js 4.5.1 (MIT), moved from Booking to
 *    `assets/js/vendor/chart.js`, byte-identical. Versioned by its own
 *    release so a browser cache survives core updates that do not touch it.
 *  - `gg-chart` — core's wrapper (`window.ggChart`): brand colours from the
 *    design tokens, the hub's number formats on axes and tooltips, the prior
 *    period as a dashed line, PNG export. Any admin screen can depend on it.
 *  - `gg-reports` — the hub: range bar, tooltips, lazy single-flight section
 *    loading (conventions §5.1). Its style reads core tokens, each with a
 *    fallback, light and dark.
 */
final class Assets {

	public const CHARTJS_HANDLE = 'gg-chartjs';
	public const CHART_HANDLE   = 'gg-chart';
	public const HUB_HANDLE     = 'gg-reports';

	/** The bundled Chart.js release. */
	public const CHARTJS_VERSION = '4.5.1';

	private function __construct() {
	}

	/**
	 * Register the chart scripts (no enqueue). Idempotent.
	 */
	public static function register_chart(): void {
		if ( wp_script_is( self::CHART_HANDLE, 'registered' ) ) {
			return;
		}

		wp_register_script( self::CHARTJS_HANDLE, Core::asset_url( 'assets/js/vendor/chart.js' ), array(), self::CHARTJS_VERSION, true );
		wp_register_script( self::CHART_HANDLE, Core::asset_url( 'assets/js/gg-chart.js' ), array( self::CHARTJS_HANDLE ), Core::VERSION, true );
		wp_add_inline_script( self::CHART_HANDLE, 'window.ggChartConfig = ' . wp_json_encode( self::chart_config(), JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}

	/**
	 * Enqueue `gg-chart` for any admin screen that draws one.
	 */
	public static function enqueue_chart(): void {
		self::register_chart();
		wp_enqueue_script( self::CHART_HANDLE );
	}

	/**
	 * Enqueue the hub's script and style (and the chart). Idempotent.
	 */
	public static function enqueue_hub(): void {
		self::register_chart();

		if ( ! wp_script_is( self::HUB_HANDLE, 'registered' ) ) {
			wp_register_style( self::HUB_HANDLE, Core::asset_url( 'assets/admin/css/gg-reports.css' ), array(), Core::VERSION );
			wp_register_script( self::HUB_HANDLE, Core::asset_url( 'assets/admin/js/gg-reports.js' ), array( self::CHART_HANDLE, 'wp-i18n' ), Core::VERSION, true );
			Translations::script( self::HUB_HANDLE );
			wp_add_inline_script( self::HUB_HANDLE, 'window.ggReportsConfig = ' . wp_json_encode( self::hub_config(), JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );

			$color = self::chart_color();
			if ( '' !== $color ) {
				wp_add_inline_style( self::HUB_HANDLE, wp_strip_all_tags( '.gg-reports{--gg-reports-chart-primary:' . $color . ';}' ) );
			}
		}

		wp_enqueue_style( self::HUB_HANDLE );
		wp_enqueue_script( self::HUB_HANDLE );
	}

	/**
	 * What gg-chart reads: the studio's currency and locale, and its words.
	 *
	 * @return array<string, mixed>
	 */
	public static function chart_config(): array {
		$locale = function_exists( 'determine_locale' ) ? determine_locale() : 'en_US';

		return array(
			'currency' => Format::currency_code(),
			'locale'   => str_replace( '_', '-', (string) $locale ),
			'color'    => self::chart_color(),
			'i18n'     => array(
				'prior' => __( 'Comparison', 'gather-grove-core' ),
			),
		);
	}

	/**
	 * What gg-reports reads: the REST root, a nonce, and its words.
	 *
	 * @return array<string, mixed>
	 */
	public static function hub_config(): array {
		return array(
			'restUrl' => esc_url_raw( rest_url( Rest::NAMESPACE . '/' ) ),
			'nonce'   => wp_create_nonce( 'wp_rest' ),
			'i18n'    => array(
				'loading' => __( 'Loading…', 'gather-grove-core' ),
				'error'   => __( 'This report could not load. Try again in a moment.', 'gather-grove-core' ),
				'retry'   => __( 'Try again', 'gather-grove-core' ),
			),
		);
	}

	/**
	 * The studio's chart colour from the brand settings (Booking's
	 * `chart_primary_color` in `gather_grove_branding`), or '' to use the
	 * brand primary.
	 */
	public static function chart_color(): string {
		$branding = get_option( BrandSettingsPage::OPTION_BRANDING, array() );
		$color    = is_array( $branding ) ? (string) ( $branding['chart_primary_color'] ?? '' ) : '';

		return 1 === preg_match( '/^#(?:[0-9a-fA-F]{3}){1,2}$/', $color ) ? $color : '';
	}
}
