<?php
/**
 * Layout / positioning control-builder for Gather Grove Elementor widgets.
 *
 * @package GatherGrove\Core
 */

declare(strict_types=1);

namespace GatherGrove\Core\Elementor\Kit;

defined( 'ABSPATH' ) || exit;

use Elementor\Controls_Manager;

/**
 * Generates the canonical "Layout" section (rule 117 — Layout owns all
 * positioning; appearance stays in per-surface sections). The section holds, in
 * order: an optional whole-widget/container alignment, an "Element Alignment"
 * subsection (one left/center/right control per alignable surface), and any
 * width selects. Appearance (colour/typography/border/shadow/padding) is NOT
 * registered here — it belongs to the per-surface sections.
 *
 * Each alignable surface declares a `mode`, and the builder maps it to the
 * CORRECT CSS mechanism — which is the whole point: it makes the rule-31 and
 * "text-align on a flex container" mistakes structurally impossible.
 *
 *   mode       CSS produced (left / center / right)
 *   ────────   ─────────────────────────────────────────────────────────────
 *   text       text-align: left | center | right          (text containers)
 *   self       align-self: flex-start | center | flex-end  (a flex child, e.g. a button)
 *   justify    justify-content: …                          (flex row, main axis)
 *   items      align-items: …                              (flex column, cross axis)
 *   var        sets a CSS custom property (e.g. --gg-owned-align: flex-start)
 *              on the selector, for a flex container that consumes it elsewhere
 *   margin     margin: 0 auto 0 0 | 0 auto | 0 0 0 auto    (centre a max-width block)
 *
 * Composed into a widget as a trait so the widget stays `final` (rule 145). See
 * `src/Elementor/Kit/README.md`.
 */
trait LayoutControls {

	/**
	 * Register the canonical Layout section's controls inside the current
	 * controls section (the caller owns start/end_controls_section).
	 *
	 * @param array{
	 *   frame?:array|bool,
	 *   container?:array,
	 *   heading?:string,
	 *   items?:array<int,array>,
	 *   widths?:array<int,array>
	 * } $args {
	 *   @type array|bool $frame     Optional universal "frame" pair — a Max Width slider + an Alignment chooser that SIZE and POSITION the widget's outer block (the GG Widget Frame standard). `true` uses the widget-inner defaults (`--gg-widget-max-width` on `{{WRAPPER}} .gg-booking-widget-inner`; Alignment via auto-margins; default Center; no Max Width default so the per-type CSS cap shows). Or pass `{ max_width?:{ key?, label?, selector?, css?, range?, size_units?, default?, description? }, align?:{ key?, label?, selector?, default?, description? } }` so a widget can reuse its own keys / frame element (forms + Appointment do this to stay value-preserving). Renders FIRST, above content alignment.
	 *   @type array      $container Optional CONTENT alignment item (same shape as an `items` entry; aligns content INSIDE the frame). Distinct from $frame's Alignment, which positions the frame itself.
	 *   @type string     $heading   Element-alignment subsection heading. Default "Element Alignment". Pass '' to omit.
	 *   @type array      $items     List of alignable surfaces — each `{ key, label, selector, mode, var?, spread?, description?, default?, dictionary?, condition? }`.
	 *   @type array      $widths    Optional width selects — each `{ key, label, selector, default? }` (Auto / Full Width).
	 * }
	 */
	protected function gg_register_layout_controls( array $args ): void {
		$frame     = $args['frame'] ?? null;
		$container = $args['container'] ?? null;
		$heading   = array_key_exists( 'heading', $args ) ? (string) $args['heading'] : esc_html__( 'Element Alignment', 'gather-grove-core' );
		$items     = $args['items'] ?? [];
		$widths    = $args['widths'] ?? [];

		// ── Frame: Max Width + Alignment ─────────────────────────────────────
		// The universal widget-frame pair (GG Widget Frame standard): Max Width
		// SIZES the outer block, Alignment POSITIONS it in its column. Both are
		// distinct from the Content Alignment ($container / $items) below, which
		// aligns what's INSIDE the block. Renders first so "how wide + where"
		// leads the section, then "how content sits within". Forms + Appointment
		// route their own width/align keys + frame element through here, so the
		// control is identical everywhere while saved values are preserved.
		// Max Width is empty by default (unless a widget passes one), so an
		// untouched widget keeps the per-type cap from the base stylesheet; the
		// slider's (0,2,0) selector then beats that zero-specificity `:where()`
		// default with no !important.
		if ( true === $frame || ( is_array( $frame ) && ! empty( $frame ) ) ) {
			$f  = is_array( $frame ) ? $frame : [];
			$mw = is_array( $f['max_width'] ?? null ) ? $f['max_width'] : [];

			// The element Max Width caps IS the frame element — Alignment positions
			// the SAME element via margin-inline (below), so the two always agree.
			$mw_selector = (string) ( $mw['selector'] ?? '{{WRAPPER}} .gg-booking-widget-inner' );

			$mw_config = [
				'label'       => (string) ( $mw['label'] ?? esc_html__( 'Max Width', 'gather-grove-core' ) ),
				'type'        => Controls_Manager::SLIDER,
				'size_units'  => $mw['size_units'] ?? [ 'px', 'rem', '%' ],
				// px ceiling reaches ultrawide layouts (no artificial cap — a
				// studio on a full-bleed section can size to any width); % goes to
				// 100 for true container-fill. The widget still can't exceed its
				// Elementor column/container — max-width caps, it can't stretch.
				'range'       => $mw['range'] ?? [
					'px'  => [ 'min' => 200, 'max' => 2400, 'step' => 10 ],
					'rem' => [ 'min' => 12, 'max' => 160 ],
					'%'   => [ 'min' => 10, 'max' => 100 ],
				],
				'description' => (string) ( $mw['description'] ?? esc_html__( 'Caps the widget width. Leave empty to use the default for this widget type. Tip: a widget can\'t grow wider than its Elementor container — use % or widen the container for full-bleed.', 'gather-grove-core' ) ),
				'separator'   => 'before',
				'selectors'   => [
					$mw_selector => (string) ( $mw['css'] ?? '--gg-widget-max-width: {{SIZE}}{{UNIT}};' ),
				],
			];
			if ( isset( $mw['default'] ) ) {
				$mw_config['default'] = $mw['default'];
			}
			$this->add_responsive_control( (string) ( $mw['key'] ?? 'widget_max_width' ), $mw_config );

			// Alignment positions the frame element via `margin-inline` on the
			// SAME element Max Width caps. This (not `align-self` on {{WRAPPER}})
			// is what lets Max Width actually SIZE the widget: the widget wrapper
			// is forced to fill its container in the base CSS (see
			// "Frame widgets fill their flex container" — defeats a flex parent's
			// `align-items: center`, which would otherwise shrink the widget to
			// content width and cap Max Width's reach), so the capped inner block
			// then has room to sit left / center / right via auto margins.
			// Selector defaults to the Max Width element so the pair always agree;
			// mode/selector stay overridable but every widget should keep them.
			$al = is_array( $f['align'] ?? null ) ? $f['align'] : [];
			$this->gg_align_control(
				[
					'key'         => (string) ( $al['key'] ?? 'widget_align' ),
					'label'       => (string) ( $al['label'] ?? esc_html__( 'Alignment', 'gather-grove-core' ) ),
					'selector'    => (string) ( $al['selector'] ?? $mw_selector ),
					'mode'        => (string) ( $al['mode'] ?? 'margin' ),
					'default'     => (string) ( $al['default'] ?? 'center' ),
					'description' => (string) ( $al['description'] ?? esc_html__( 'Positions the whole widget in its column when it is narrower than the available width.', 'gather-grove-core' ) ),
				]
			);
		}

		if ( is_array( $container ) && ! empty( $container ) ) {
			$this->gg_align_control( $container );
		}

		if ( ! empty( $items ) ) {
			if ( '' !== $heading ) {
				$this->add_control(
					'heading_element_alignment',
					[
						'label'     => $heading,
						'type'      => Controls_Manager::HEADING,
						'separator' => 'before',
					]
				);
			}
			foreach ( $items as $item ) {
				$this->gg_align_control( (array) $item );
			}
		}

		foreach ( $widths as $w ) {
			$key = (string) ( $w['key'] ?? '' );
			$sel = (string) ( $w['selector'] ?? '' );
			if ( '' === $key || '' === $sel ) {
				continue;
			}
			$this->add_responsive_control(
				$key,
				[
					'label'     => (string) ( $w['label'] ?? esc_html__( 'Width', 'gather-grove-core' ) ),
					'type'      => Controls_Manager::SELECT,
					'options'   => [
						'auto' => esc_html__( 'Auto', 'gather-grove-core' ),
						'100%' => esc_html__( 'Full Width', 'gather-grove-core' ),
					],
					'default'   => (string) ( $w['default'] ?? 'auto' ),
					'selectors' => [ $sel => 'width: {{VALUE}};' ],
				]
			);
		}
	}

	/**
	 * Render one left/center/right alignment control for a single surface,
	 * wiring the selector to the CSS mechanism named by `mode`.
	 *
	 * @param array{key:string,label:string,selector:string,mode:string,var?:string,spread?:bool,description?:string,default?:string,dictionary?:array,condition?:array} $item
	 */
	private function gg_align_control( array $item ): void {
		$key  = (string) ( $item['key'] ?? '' );
		$sel  = (string) ( $item['selector'] ?? '' );
		$mode = (string) ( $item['mode'] ?? 'text' );
		if ( '' === $key || '' === $sel ) {
			return;
		}

		// Shared flex keyword map (used by self / justify / items).
		$flex = [
			'left'   => 'flex-start',
			'center' => 'center',
			'right'  => 'flex-end',
		];

		// Optional fourth "Spread" (space-between) choice. Valid for `justify`
		// (justify-content), `items` (align-content fallback), and `var` (when the
		// consuming CSS feeds the var into a justify-content). For a custom
		// `dictionary` item, supplying a `between` key turns it on automatically.
		$spread = ! empty( $item['spread'] )
			|| ( ! empty( $item['dictionary'] ) && is_array( $item['dictionary'] ) && isset( $item['dictionary']['between'] ) );

		$options = [
			'left'   => [ 'title' => esc_html__( 'Left', 'gather-grove-core' ), 'icon' => 'eicon-text-align-left' ],
			'center' => [ 'title' => esc_html__( 'Center', 'gather-grove-core' ), 'icon' => 'eicon-text-align-center' ],
			'right'  => [ 'title' => esc_html__( 'Right', 'gather-grove-core' ), 'icon' => 'eicon-text-align-right' ],
		];
		if ( $spread ) {
			$options['between'] = [ 'title' => esc_html__( 'Spread', 'gather-grove-core' ), 'icon' => 'eicon-justify-space-between-h' ];
		}

		$config = [
			'label'   => (string) ( $item['label'] ?? '' ),
			'type'    => Controls_Manager::CHOOSE,
			'options' => $options,
			'default' => '',
			'toggle'  => true,
		];

		if ( ! empty( $item['description'] ) ) {
			$config['description'] = (string) $item['description'];
		}

		// Optional Elementor `condition` passthrough — lets a surface's alignment
		// control hide when its element is toggled off (e.g. image alignment only
		// when "Show Class Image" is on).
		if ( ! empty( $item['condition'] ) && is_array( $item['condition'] ) ) {
			$config['condition'] = $item['condition'];
		}

		// Some surfaces aren't a plain default-blank toggle (e.g. a "master"
		// content-alignment that defaults to left).
		if ( isset( $item['default'] ) ) {
			$config['default'] = (string) $item['default'];
		}

		// A caller-supplied dictionary handles compound alignments — a single
		// control emitting more than one declaration (e.g. text-align + a flex
		// var on the same selector). The dictionary value is the full
		// declaration block, so the selector value is just {{VALUE}}
		// (rule 28 / 31 — never a dictionary alongside a property + {{VALUE}}).
		if ( ! empty( $item['dictionary'] ) && is_array( $item['dictionary'] ) ) {
			$config['selectors_dictionary'] = $item['dictionary'];
			$config['selectors']            = [ $sel => '{{VALUE}}' ];
			$this->add_responsive_control( $key, $config );
			return;
		}

		switch ( $mode ) {
			case 'self':
			case 'justify':
			case 'items':
				$prop = [ 'self' => 'align-self', 'justify' => 'justify-content', 'items' => 'align-items' ][ $mode ];
				$map  = $flex;
				if ( $spread && 'self' !== $mode ) {
					$map['between'] = 'space-between';
				}
				$config['selectors_dictionary'] = $map;
				$config['selectors']            = [ $sel => $prop . ': {{VALUE}};' ];
				break;

			case 'var':
				// The dictionary value IS the full declaration, so the selector
				// value is just {{VALUE}} (rule 28 / 31 — never combine a
				// dictionary with a property + {{VALUE}}).
				$var                            = (string) ( $item['var'] ?? '--gg-align' );
				$config['selectors_dictionary'] = [
					'left'   => $var . ': flex-start;',
					'center' => $var . ': center;',
					'right'  => $var . ': flex-end;',
				];
				if ( $spread ) {
					$config['selectors_dictionary']['between'] = $var . ': space-between;';
				}
				$config['selectors']            = [ $sel => '{{VALUE}}' ];
				break;

			case 'margin':
				// Position a max-width block via auto inline margins (the frame
				// element — widget-inner, a form card, etc.). margin-INLINE only,
				// so vertical spacing is untouched. Visible when the block is
				// narrower than its (full-width) wrapper.
				$config['selectors_dictionary'] = [
					'left'   => 'margin-inline: 0 auto;',
					'center' => 'margin-inline: auto;',
					'right'  => 'margin-inline: auto 0;',
				];
				$config['selectors']            = [ $sel => '{{VALUE}}' ];
				break;

			case 'text':
			default:
				$config['selectors'] = [ $sel => 'text-align: {{VALUE}};' ];
				break;
		}

		$this->add_responsive_control( $key, $config );
	}
}
