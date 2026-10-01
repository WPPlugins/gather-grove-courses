<?php
/**
 * Image style control-builder for Gather Grove Elementor widgets.
 *
 * @package GatherGrove\Core
 */

declare(strict_types=1);

namespace GatherGrove\Core\Elementor\Kit;

defined( 'ABSPATH' ) || exit;

use Elementor\Controls_Manager;
use Elementor\Group_Control_Box_Shadow;

/**
 * Registers the canonical "Featured Image" style controls (rule 117's
 * six/seven-control image model):
 *
 *   1. Aspect Ratio    — SELECT, options 1/1, 4/3, 16/9, 3/2, 21/9, custom
 *                         (custom maps to `aspect-ratio: auto` via dictionary;
 *                          combined with Custom Height to size freely)
 *   2. Size            — SLIDER %, drives `width` on the <img>
 *   3. Custom Height   — SLIDER px, conditional on aspect_ratio = custom
 *   4. Object Fit      — SELECT cover / contain / fill / none / scale-down
 *   5. Object Position — SELECT 9-cell grid (top-left … bottom-right)
 *   6. Border Radius   — DIMENSIONS
 *   7. Box Shadow      — GROUP (defaults to no shadow; opt-in styling)
 *
 * Positioning lives in Layout, NOT here (rule 117 — "Layout owns ALL
 * positioning, image included"). The Alignment control is therefore OFF by
 * default; the consuming widget registers image alignment as a LayoutControls
 * Element-Alignment item (`mode: 'justify'` on this builder's wrapper). Pass
 * `with_alignment=true` only for a standalone image surface with no Layout
 * section of its own. An Image Padding control (on by default; pass
 * `with_padding=false` to omit) insets the image from its container — full-bleed
 * is simply 0 padding.
 *
 * Defenses baked in (rule 117):
 *   - selector form `img.gg-{view}__img` (0,1,1 specificity) so a theme's
 *     `img { max-width: 100% }` reset can't override the Size control.
 *   - base CSS must set `max-width: none` on the same selector — this
 *     builder generates only the controls; the widget's CSS supplies the
 *     base rule. (The README spells out the convention.)
 *
 * Consumer requirements (see `README.md → Conventions baked in`):
 *   - The image wrapper element (`__img-wrap`) MUST NOT have
 *     `overflow: hidden` — it would clip the Box Shadow control's output.
 *   - The `selector` arg should pair `img.X` (live) with `.X--placeholder`
 *     (editor preview div) so studio changes preview in both contexts.
 *
 * Optional source SELECT (Featured / Flyer / Auto) is gated on
 * `with_source=true`. PackageShop pt.4 ships with this off (no flyer
 * concept for `ggrove_package` today); ClassCardWidget's later sweep will
 * pass `with_source=true` + `ClassMedia::source_options()`.
 *
 * Composed into a widget as a trait so the widget keeps extending
 * `\Elementor\Widget_Base` and stays `final` (rule 145). See
 * `src/Elementor/Kit/README.md`.
 */
trait ImageControls {

	/**
	 * Register the image style control group inside the current controls
	 * section (the caller owns start/end_controls_section).
	 *
	 * @param array{
	 *   prefix?:string,
	 *   selector:string,
	 *   wrapper_selector?:string,
	 *   with_source?:bool,
	 *   source_options?:array<string,string>,
	 *   source_default?:string,
	 *   default_aspect?:string,
	 *   default_size?:int,
	 *   with_alignment?:bool,
	 *   with_padding?:bool
	 * } $args {
	 *   @type string $prefix           Control-name prefix (default `package_image`).
	 *   @type string $selector         `{{WRAPPER}}`-scoped selector targeting the <img>. Required. Specificity should be 0,1,1 (e.g. `img.gg-foo__img`).
	 *   @type string $wrapper_selector `{{WRAPPER}}`-scoped flex wrapper around the <img>; receives the Alignment control's `justify-content`. Defaults to `selector + '-wrap'` heuristic; pass explicitly if your DOM differs.
	 *   @type bool   $with_source      true → render a Source SELECT (Featured / Flyer / Auto). Default false.
	 *   @type array  $source_options   `value => label` map for the Source SELECT. Required when `with_source=true`.
	 *   @type string $source_default   Default value for the Source SELECT.
	 *   @type string $default_aspect   Default aspect-ratio value. Default `'16/9'`.
	 *   @type int    $default_size     Default Size slider %. Default 100.
	 *   @type bool   $with_alignment   true → render the Alignment control here. Default false — Layout owns positioning (register an image item on LayoutControls instead). Use true only for a standalone image surface with no Layout section.
	 *   @type bool   $with_padding     Render an Image Padding (DIMENSIONS) control on the wrapper so the image can inset from its container (full-bleed = 0). Default true — pass false to omit for a surface where padding makes no sense.
	 * }
	 */
	protected function gg_register_image_controls( array $args ): void {
		$args = wp_parse_args(
			$args,
			[
				'prefix'           => 'package_image',
				'selector'         => '',
				'wrapper_selector' => '',
				'with_source'      => false,
				'source_options'   => [],
				'source_default'   => '',
				'default_aspect'   => '16/9',
				'default_size'     => 100,
				'with_alignment'    => false,
				'with_padding'      => true,
				'condition'         => [],
				'default_size_unit' => '%',
			]
		);

		$p   = (string) $args['prefix'];
		$sel = (string) $args['selector'];

		if ( '' === $sel ) {
			return;
		}

		// Optional Elementor condition applied to EVERY control this builder
		// registers — for multi-context image surfaces that should only show in
		// one state (e.g. a Schedule widget's card-view image controls gate on
		// view_mode=card). Empty (the default) means no condition, so existing
		// single-context consumers are unaffected.
		$cond = (array) $args['condition'];

		$wrap = (string) $args['wrapper_selector'];
		if ( '' === $wrap ) {
			// Heuristic fallback — most consumers will pass it explicitly.
			$wrap = $sel . '-wrap';
		}

		if ( $args['with_source'] && ! empty( $args['source_options'] ) ) {
			$this->add_control(
				"{$p}_source",
				[
					'label'   => esc_html__( 'Image Source', 'gather-grove-core' ),
					'type'    => Controls_Manager::SELECT,
					'options' => $args['source_options'],
					'default'   => (string) ( $args['source_default'] ?: array_key_first( $args['source_options'] ) ),
					'condition' => $cond,
				]
			);
		}

		// 1. Aspect Ratio. `custom` → auto so the Custom Height slider can take
		// over; everything else applies a stock `aspect-ratio` value.
		$this->add_responsive_control(
			"{$p}_aspect_ratio",
			[
				'label'                => esc_html__( 'Aspect Ratio', 'gather-grove-core' ),
				'type'                 => Controls_Manager::SELECT,
				'options'              => [
					'1/1'    => esc_html__( '1:1 (Square)', 'gather-grove-core' ),
					'4/3'    => esc_html__( '4:3', 'gather-grove-core' ),
					'16/9'   => esc_html__( '16:9', 'gather-grove-core' ),
					'3/2'    => esc_html__( '3:2', 'gather-grove-core' ),
					'21/9'   => esc_html__( '21:9', 'gather-grove-core' ),
					'custom' => esc_html__( 'Custom', 'gather-grove-core' ),
				],
				'default'              => (string) $args['default_aspect'],
				'selectors_dictionary' => [
					'1/1'    => '1 / 1',
					'4/3'    => '4 / 3',
					'16/9'   => '16 / 9',
					'3/2'    => '3 / 2',
					'21/9'   => '21 / 9',
					'custom' => 'auto',
				],
				'selectors'            => [ $sel => 'aspect-ratio: {{VALUE}};' ],
				'condition'            => $cond,
			]
		);

		// 2. Size — width %.
		$this->add_responsive_control(
			"{$p}_size",
			[
				'label'      => esc_html__( 'Size', 'gather-grove-core' ),
				'type'       => Controls_Manager::SLIDER,
				'size_units' => [ '%', 'px' ],
				'range'      => [
					'%'  => [ 'min' => 10, 'max' => 100, 'step' => 1 ],
					'px' => [ 'min' => 20, 'max' => 600, 'step' => 1 ],
				],
				'default'    => [ 'unit' => (string) $args['default_size_unit'], 'size' => (int) $args['default_size'] ],
				'selectors'  => [ $sel => 'width: {{SIZE}}{{UNIT}};' ],
				'condition'  => $cond,
			]
		);

		// 3. Custom Height — gated on aspect = custom.
		$this->add_responsive_control(
			"{$p}_custom_height",
			[
				'label'      => esc_html__( 'Custom Height', 'gather-grove-core' ),
				'type'       => Controls_Manager::SLIDER,
				'size_units' => [ 'px' ],
				'range'      => [ 'px' => [ 'min' => 50, 'max' => 800, 'step' => 1 ] ],
				'selectors'  => [ $sel => 'height: {{SIZE}}{{UNIT}};' ],
				'condition'  => array_merge( $cond, [ "{$p}_aspect_ratio" => 'custom' ] ),
			]
		);

		// 4. Alignment — flex justify-content on wrapper. OFF by default: per
		// rule 117 the Layout section owns ALL positioning, image included, so
		// the consuming widget registers image alignment as a LayoutControls
		// Element-Alignment item (mode 'justify' on this same wrapper). Pass
		// with_alignment=true only for a standalone image surface that has no
		// Layout section of its own.
		if ( $args['with_alignment'] ) {
			$this->add_responsive_control(
				"{$p}_alignment",
				[
					'label'                => esc_html__( 'Alignment', 'gather-grove-core' ),
					'type'                 => Controls_Manager::CHOOSE,
					'options'              => [
						'left'   => [ 'title' => esc_html__( 'Left', 'gather-grove-core' ), 'icon' => 'eicon-text-align-left' ],
						'center' => [ 'title' => esc_html__( 'Center', 'gather-grove-core' ), 'icon' => 'eicon-text-align-center' ],
						'right'  => [ 'title' => esc_html__( 'Right', 'gather-grove-core' ), 'icon' => 'eicon-text-align-right' ],
					],
					'default'              => 'center',
					'toggle'               => true,
					'selectors_dictionary' => [
						'left'   => 'flex-start',
						'center' => 'center',
						'right'  => 'flex-end',
					],
					'selectors'            => [ $wrap => 'justify-content: {{VALUE}};' ],
					'condition'            => $cond,
				]
			);
		}

		// 4b. Image Padding — OPT-IN appearance control (with_padding=true). Pads
		// the wrapper so the image insets from its container edges; the default
		// (no value) leaves the image full-bleed. This is the elegant way to
		// offer "full-bleed vs inset" for a card image: full-bleed is simply 0
		// padding, and the studio gets continuous per-side control instead of a
		// binary toggle. Lives in the image (appearance) section, mirroring how a
		// card's Content Padding lives in its own section.
		if ( $args['with_padding'] ) {
			$this->add_responsive_control(
				"{$p}_padding",
				[
					'label'       => esc_html__( 'Image Padding', 'gather-grove-core' ),
					'type'        => Controls_Manager::DIMENSIONS,
					'size_units'  => [ 'px', 'em', '%' ],
					'description' => esc_html__( 'Insets the image from the card edges. Leave at 0 for a full-bleed image.', 'gather-grove-core' ),
					'selectors'   => [
						$wrap => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
					],
					'condition'   => $cond,
				]
			);
		}

		// 5. Object Fit.
		$this->add_responsive_control(
			"{$p}_object_fit",
			[
				'label'     => esc_html__( 'Object Fit', 'gather-grove-core' ),
				'type'      => Controls_Manager::SELECT,
				'options'   => [
					'cover'      => esc_html__( 'Cover', 'gather-grove-core' ),
					'contain'    => esc_html__( 'Contain', 'gather-grove-core' ),
					'fill'       => esc_html__( 'Fill', 'gather-grove-core' ),
					'none'       => esc_html__( 'None', 'gather-grove-core' ),
					'scale-down' => esc_html__( 'Scale Down', 'gather-grove-core' ),
				],
				'default'   => 'cover',
				'selectors' => [ $sel => 'object-fit: {{VALUE}};' ],
				'condition' => $cond,
			]
		);

		// 6. Object Position — 9-cell grid (image focus).
		$this->add_responsive_control(
			"{$p}_object_position",
			[
				'label'     => esc_html__( 'Image Focus', 'gather-grove-core' ),
				'type'      => Controls_Manager::SELECT,
				'options'   => [
					'top left'      => esc_html__( 'Top Left', 'gather-grove-core' ),
					'top center'    => esc_html__( 'Top Center', 'gather-grove-core' ),
					'top right'     => esc_html__( 'Top Right', 'gather-grove-core' ),
					'center left'   => esc_html__( 'Center Left', 'gather-grove-core' ),
					'center center' => esc_html__( 'Center', 'gather-grove-core' ),
					'center right'  => esc_html__( 'Center Right', 'gather-grove-core' ),
					'bottom left'   => esc_html__( 'Bottom Left', 'gather-grove-core' ),
					'bottom center' => esc_html__( 'Bottom Center', 'gather-grove-core' ),
					'bottom right'  => esc_html__( 'Bottom Right', 'gather-grove-core' ),
				],
				'default'   => 'center center',
				'selectors' => [ $sel => 'object-position: {{VALUE}};' ],
				'condition' => $cond,
			]
		);

		// 7. Border Radius.
		$this->add_responsive_control(
			"{$p}_border_radius",
			[
				'label'      => esc_html__( 'Border Radius', 'gather-grove-core' ),
				'type'       => Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', '%' ],
				'selectors'  => [
					$sel => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
				'condition'  => $cond,
			]
		);

		// 8. Box Shadow — canonical for every image surface (rule 117). Default
		// is no shadow (no value set), so widgets that don't use it cost nothing
		// in rendered CSS; studios opt in by configuring the group control.
		$this->add_group_control(
			Group_Control_Box_Shadow::get_type(),
			[
				'name'      => "{$p}_box_shadow",
				'selector'  => $sel,
				'condition' => $cond,
			]
		);
	}
}
