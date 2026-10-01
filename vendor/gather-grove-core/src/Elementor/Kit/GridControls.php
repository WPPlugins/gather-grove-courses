<?php
/**
 * Card-grid layout control-builder for Gather Grove Elementor widgets.
 *
 * @package GatherGrove\Core
 */

declare(strict_types=1);

namespace GatherGrove\Core\Elementor\Kit;

defined( 'ABSPATH' ) || exit;

use Elementor\Controls_Manager;

/**
 * Generates the canonical card-grid columns control (rule 117 — one control
 * for the property it drives). Every card-grid widget (PackageShop,
 * ServicesShowcase, SessionsList card view, Schedule card view) lays its cards
 * out on a CSS grid; studios need to choose between a responsive Auto layout
 * (consistent-width cards that fold across rows) and a fixed column count. This
 * builder is the single source of that choice so it behaves identically across
 * widgets.
 *
 * The control is ONE columns SELECT whose first option is `auto` (the new
 * beautiful-by-default), followed by 1…N fixed counts. The value IS the mode:
 *
 *   value    grid-template-columns produced
 *   ──────   ──────────────────────────────────────────────────────────────
 *   auto     repeat(<fit>, minmax(min(100%, var(--gg-grid-card-width, Wpx)), var(--gg-grid-card-width, Wpx)))
 *            + justify-content: var(--gg-grid-justify, center)
 *   1…N      repeat(N, minmax(0, 1fr))
 *
 * Auto = FIXED-width cards (a Card Width slider, `auto-fit` so empty tracks
 * collapse): cards render at Card Width, the row holds as many as fit, the rest
 * FOLD to new rows, and the leftover space is positioned by the grid's
 * `justify-content` — which reads `--gg-grid-justify` from the widget's master
 * **Content Alignment** control (the container-alignment model, NOT per-element;
 * a card's internal alignment is a separate per-element control). `min(100%, W)`
 * keeps a single card from overflowing a narrow viewport. No card ever stretches
 * full-bleed.
 *
 * **Value-preservation by construction.** Reuse the widget's EXISTING columns
 * control key (e.g. `grid_columns` / `columns`). Placed widgets that saved a
 * concrete count (e.g. `3`) keep rendering that count — the `auto` default
 * only applies to brand-new instances and to widgets that never touched the
 * control. No `_elementor_data` migration is needed.
 *
 * For the pack to align, the widget's `content_alignment` dictionary must set
 * `--gg-grid-justify` (flex-start / center / flex-end) on an ANCESTOR of the
 * grid (or on the grid element itself); see the consumers for the wiring.
 *
 * Composed into a widget as a trait so the widget stays `final` (rule 145). See
 * `src/Elementor/Kit/README.md`.
 */
trait GridControls {

	/**
	 * Register the card-grid columns control (+ conditional Card Width
	 * slider) inside the current controls section (the caller owns
	 * start/end_controls_section).
	 *
	 * @param array{
	 *   selector:string,
	 *   key?:string,
	 *   width_key?:string,
	 *   width_var?:string,
	 *   align_var?:string,
	 *   fit?:string,
	 *   max_columns?:int,
	 *   default?:string,
	 *   tablet_default?:string,
	 *   mobile_default?:string,
	 *   width_default?:int,
	 *   width_min?:int,
	 *   width_max?:int,
	 *   columns_label?:string,
	 *   auto_label?:string,
	 *   width_label?:string,
	 *   condition?:array
	 * } $args {
	 *   @type string $selector       REQUIRED. The grid container selector (e.g. '.gg-booking-sessions-grid'). Auto-scoped with {{WRAPPER}}.
	 *   @type string $key            Columns control key. Default 'grid_columns'. Reuse the widget's existing key to preserve saved values.
	 *   @type string $width_key      Card Width slider key. Default "{$key}_card_width".
	 *   @type string $width_var      CSS custom property the slider sets + the auto track reads. Default '--gg-grid-card-width'.
	 *   @type string $align_var      CSS custom property the grid's justify-content reads (set by the widget's Content Alignment). Default '--gg-grid-justify'.
	 *   @type string $fit            'auto-fit' (default) or 'auto-fill'. auto-fit collapses empty tracks so the pack can be aligned.
	 *   @type int    $max_columns    Highest fixed count offered. Default 4.
	 *   @type string $default        Desktop default value. Default 'auto'. Pass a count (e.g. '3') only to keep a legacy widget fixed-by-default.
	 *   @type string $tablet_default Tablet default. Default '' (inherit desktop — auto is already responsive).
	 *   @type string $mobile_default Mobile default. Default '' (inherit desktop).
	 *   @type int    $width_default  Card Width default in px. Default 320.
	 *   @type int    $width_min      Slider min px. Default 200.
	 *   @type int    $width_max      Slider max px. Default 560.
	 *   @type string $columns_label  Columns control label. Default 'Columns'.
	 *   @type string $auto_label     First-option label. Default 'Auto'.
	 *   @type string $width_label    Slider label. Default 'Card Width'.
	 *   @type array  $condition      Optional Elementor condition applied to BOTH controls (e.g. hide on calendar view).
	 * }
	 */
	protected function gg_register_grid_controls( array $args ): void {
		$selector = (string) ( $args['selector'] ?? '' );
		if ( '' === $selector ) {
			return;
		}

		$key           = (string) ( $args['key'] ?? 'grid_columns' );
		$width_key     = (string) ( $args['width_key'] ?? $key . '_card_width' );
		$width_var     = (string) ( $args['width_var'] ?? '--gg-grid-card-width' );
		// Pack alignment (which way leftover row space distributes) follows the
		// widget's master Content Alignment via this var — the container-alignment
		// model (NOT per-element). The widget's content_alignment dictionary sets
		// `--gg-grid-justify` on an ancestor of the grid; absent that, the row
		// packs centred. Cards are a fixed width (below), so this only positions
		// the pack, never stretches a card.
		$align_var     = (string) ( $args['align_var'] ?? '--gg-grid-justify' );
		// auto-fit (not auto-fill): empty tracks collapse so the pack can be
		// positioned by justify-content. With the FIXED card-width track below,
		// cards stay a consistent width, fold to new rows, and the leftover is
		// aligned — never stretched full-bleed.
		$fit           = 'auto-fill' === ( $args['fit'] ?? '' ) ? 'auto-fill' : 'auto-fit';
		$max_columns   = max( 1, (int) ( $args['max_columns'] ?? 4 ) );
		$default       = (string) ( $args['default'] ?? 'auto' );
		$width_default = (int) ( $args['width_default'] ?? 320 );
		$width_min     = (int) ( $args['width_min'] ?? 200 );
		$width_max     = (int) ( $args['width_max'] ?? 560 );
		$columns_label = (string) ( $args['columns_label'] ?? esc_html__( 'Columns', 'gather-grove-core' ) );
		$auto_label    = (string) ( $args['auto_label'] ?? esc_html__( 'Auto', 'gather-grove-core' ) );
		$width_label   = (string) ( $args['width_label'] ?? esc_html__( 'Card Width', 'gather-grove-core' ) );
		$condition     = ( ! empty( $args['condition'] ) && is_array( $args['condition'] ) ) ? $args['condition'] : [];
		$scoped        = '{{WRAPPER}} ' . $selector;

		// Option list: Auto first, then 1…N. The auto track is a FIXED card width
		// (`minmax(W, W)`): cards render at Card Width, the row holds as many as
		// fit, the rest fold to new rows, and `justify-content` (from the widget's
		// Content Alignment) positions the leftover. `min(100%, W)` stops overflow
		// on viewports narrower than one card. The width var carries the slider's
		// px fallback so the control is the single source of truth (rule 117) yet
		// the untouched default renders beautifully. The dictionary values ARE
		// full declarations, so the selector value is just {{VALUE}} (rule 28 / 31
		// — never combine a dictionary with a property + {{VALUE}}).
		$options    = [ 'auto' => $auto_label ];
		$dictionary = [
			'auto' => sprintf(
				'grid-template-columns: repeat(%1$s, minmax(min(100%%, var(%2$s, %3$dpx)), var(%2$s, %3$dpx))); justify-content: var(%4$s, center);',
				$fit,
				$width_var,
				$width_default,
				$align_var
			),
		];
		for ( $n = 1; $n <= $max_columns; $n++ ) {
			$options[ (string) $n ]    = (string) $n;
			$dictionary[ (string) $n ] = sprintf( 'grid-template-columns: repeat(%d, minmax(0, 1fr));', $n );
		}

		$columns_config = [
			'label'                => $columns_label,
			'type'                 => Controls_Manager::SELECT,
			'options'              => $options,
			'default'              => $default,
			'selectors_dictionary' => $dictionary,
			'selectors'            => [ $scoped => '{{VALUE}}' ],
		];
		if ( isset( $args['tablet_default'] ) && '' !== (string) $args['tablet_default'] ) {
			$columns_config['tablet_default'] = (string) $args['tablet_default'];
		}
		if ( isset( $args['mobile_default'] ) && '' !== (string) $args['mobile_default'] ) {
			$columns_config['mobile_default'] = (string) $args['mobile_default'];
		}
		if ( $condition ) {
			$columns_config['condition'] = $condition;
		}
		$this->add_responsive_control( $key, $columns_config );

		// Card Width — only meaningful in Auto mode. Sets the fixed card-track
		// width var; cards render at this width, fold to new rows, and the pack
		// aligns by Content Alignment. The px fallback in the dictionary covers an
		// untouched slider so the default render is already beautiful.
		$width_config = [
			'label'      => $width_label,
			'type'       => Controls_Manager::SLIDER,
			'size_units' => [ 'px' ],
			'range'      => [
				'px' => [
					'min'  => $width_min,
					'max'  => $width_max,
					'step' => 10,
				],
			],
			'default'    => [
				'unit' => 'px',
				'size' => $width_default,
			],
			'selectors'  => [ $scoped => $width_var . ': {{SIZE}}{{UNIT}};' ],
			'condition'  => array_merge( $condition, [ $key => 'auto' ] ),
		];
		$this->add_responsive_control( $width_key, $width_config );
	}
}
