<?php
/**
 * Button style control-builder for Gather Grove Elementor widgets.
 *
 * @package GatherGrove\Core
 */

declare(strict_types=1);

namespace GatherGrove\Core\Elementor\Kit;

defined( 'ABSPATH' ) || exit;

use Elementor\Controls_Manager;
use Elementor\Group_Control_Border;
use Elementor\Group_Control_Box_Shadow;
use Elementor\Group_Control_Typography;

/**
 * Registers a consistent button style control group, encoding the canonical
 * Gather Grove button standard (see `src/Elementor/Kit/README.md` → "Button
 * classes" and rule 117 in `src/Elementor/CLAUDE.md`).
 *
 * Three button classes, selected by args:
 *
 *  - **Primary CTA** (`primary => true`, the default). The headline action —
 *    Book, Buy, Submit, gate Log-in, Filter. Normal / Hover state tabs; each
 *    state gets text colour, background, border colour, box-shadow; hover adds
 *    a transition slider. Optional `with_border` swaps the Normal-tab border
 *    *colour* control for a full Border *group* (style + width + colour) so the
 *    border is fully stylable without a colour-vs-colour conflict — Hover /
 *    Selected keep a colour-only override.
 *  - **Secondary** (`primary => false`). Panel-internal buttons — popover close,
 *    cancel, logout, leave-waitlist. The simpler set: base text + border colour
 *    and a single hover (text + background).
 *  - **Toggle / Selectable** (`primary => true` + `with_selected => true` +
 *    `selected_selector`). Buttons that represent a persistent *selected /
 *    current* choice among a set — pagination pages, calendar view toggles,
 *    date-range quick buttons. Adds a third **Selected** tab targeting the
 *    selected-state class (`.is-active` / `--active` / `.fc-button-active`).
 *
 * NOTE: there is intentionally **no press-`:active` tab** — the CSS `:active`
 * pseudo (the momentary mouse-down state) is never seen in our flows and was
 * dropped from the standard. "Selected" above is a *persistent class*, not the
 * `:active` pseudo. (Standard locked 2026-05-29 during the ScheduleWidget Kit
 * migration; the old per-widget `*_active_*` press controls were retired.)
 *
 * `<a>`-based buttons get a theme link-colour text defense via `is_anchor`: a
 * theme's global `a { color }` otherwise overrides button text on a fill.
 * Qualifying the normal text selector with `:link` / `:visited` raises
 * specificity above typical theme link rules so the button text wins without
 * `!important`. `<button>` surfaces pass `is_anchor => false` (the default).
 *
 * Multi-surface buttons (one logical button rendered in several DOM locations,
 * e.g. the schedule Book button across card / list / calendar-popover) pass a
 * comma-joined `selector`; `gg_suffix_each()` appends pseudo-classes per
 * segment, so the derived hover / link / selected selectors are correct for
 * every segment (a naive `"{$sel}:hover"` would qualify only the last one).
 *
 * Composed into a widget as a trait so the widget keeps extending
 * `\Elementor\Widget_Base` and stays `final` (rule 145). The using class must be
 * an Elementor widget. See `src/Elementor/Kit/README.md`.
 */
trait ButtonControls {

	/**
	 * Suffix every comma-separated segment of a selector with each suffix.
	 *
	 * `gg_suffix_each( 'a, b', ':hover', ':focus' )` → `'a:hover, a:focus, b:hover, b:focus'`.
	 * For a single-segment selector this reproduces the legacy
	 * `"{$sel}:hover, {$sel}:focus"` form exactly, so existing single-selector
	 * consumers generate byte-identical CSS.
	 *
	 * @param string    $selector  One or more comma-separated CSS selectors.
	 * @param string ...$suffixes  Suffixes to append to each segment.
	 */
	private function gg_suffix_each( string $selector, string ...$suffixes ): string {
		$segments = array_map( 'trim', explode( ',', $selector ) );
		$out      = [];
		foreach ( $segments as $segment ) {
			if ( '' === $segment ) {
				continue;
			}
			foreach ( $suffixes as $suffix ) {
				$out[] = $segment . $suffix;
			}
		}
		return implode( ', ', $out );
	}

	/**
	 * Editor-only force-state variant: an ancestor `.gg-force-{state}` class
	 * (added to the widget's inner root in edit mode) makes the element show the
	 * state's styling without real interaction, so the Preview State switcher can
	 * show hover/selected in the canvas. Only `{{WRAPPER}}`-scoped segments get a
	 * variant; live pages never carry the class. Shared shape across the Kit.
	 */
	private function gg_force_variant( string $selector, string $state ): string {
		$out = [];
		foreach ( array_map( 'trim', explode( ',', $selector ) ) as $segment ) {
			if ( '' !== $segment && false !== strpos( $segment, '{{WRAPPER}} ' ) ) {
				$out[] = str_replace( '{{WRAPPER}} ', '{{WRAPPER}} .gg-force-' . $state . ' ', $segment );
			}
		}
		return implode( ', ', $out );
	}

	/**
	 * Register the button control group inside the current controls section.
	 *
	 * @param array{
	 *   prefix?:string,
	 *   selector:string,
	 *   selected_selector?:string,
	 *   heading?:string,
	 *   selected_label?:string,
	 *   primary?:bool,
	 *   is_anchor?:bool,
	 *   with_typography?:bool,
	 *   with_dimensions?:bool,
	 *   with_border?:bool,
	 *   with_selected?:bool
	 * } $args {
	 *   @type string $prefix            Control-name prefix, kept unique per button (e.g. 'button', 'filter_button'). Default 'button'.
	 *   @type string $selector          Base `{{WRAPPER}}`-scoped CSS selector (may be comma-joined for multi-surface buttons). Required.
	 *   @type string $bg_selector       Optional selector for the Normal + Hover BACKGROUND only (shared-skin / variant-background pattern). Defaults to $selector (no split).
	 *   @type string $selected_selector Selector for the persistent Selected/Current state class. Required when with_selected is true.
	 *   @type string $heading           Optional HEADING label before the group (for grouping multiple buttons in one section).
	 *   @type string $selected_label    Label for the Selected tab. Default 'Selected'.
	 *   @type bool   $primary           true → Normal/Hover (and optionally Selected) state tabs; false → simple secondary set. Default true.
	 *   @type bool   $is_anchor         true → apply the theme link-colour text defense (use for `<a>` buttons). Default false.
	 *   @type bool   $with_typography   Include the typography group control. Default true.
	 *   @type bool   $with_dimensions   Include border-radius + padding controls. Default true.
	 *   @type bool   $with_border       Every state tab (Normal/Hover/Selected) uses a full Border group (style+width+colour) instead of a bare border-colour control. The Kit standard — default true. Pass false for a colour-only border. Value-safe either way (the group's colour sub-field reuses the "{prefix}_border_color" key).
	 *   @type bool   $with_selected     Add a Selected state tab (toggle/selectable class). Requires selected_selector. Primary only. Default false.
	 * }
	 */
	protected function gg_register_button_controls( array $args ): void {
		$args = wp_parse_args(
			$args,
			[
				'prefix'            => 'button',
				'selector'          => '',
				'bg_selector'       => '',
				'selected_selector' => '',
				'heading'           => '',
				'selected_label'    => esc_html__( 'Selected', 'gather-grove-core' ),
				'primary'           => true,
				'is_anchor'         => false,
				'with_typography'   => true,
				'with_dimensions'   => true,
				'with_border'       => true,
				'with_selected'     => false,
			]
		);

		$p   = (string) $args['prefix'];
		$sel = (string) $args['selector'];

		if ( '' === $sel ) {
			return;
		}

		// Normal text-colour selector. For `<a>` buttons, append the link-state
		// pseudo-classes (per segment) so a theme's global link colour can't
		// darken the button text on its fill. The link pseudos are guarded with
		// `:not(:hover):not(:focus)` so the (higher-specificity) normal link
		// colour does NOT bleed into the hover/focus state — otherwise, because
		// the control CSS loads after the base sheet, a set normal text colour
		// would override the hover text colour and leave dark text on a dark
		// hover fill (the logout-button bug). On hover the link rule drops out
		// and the hover text colour (control or base) takes over.
		$text_sel  = $args['is_anchor']
			? $this->gg_suffix_each( $sel, '', ':link:not(:hover):not(:focus)', ':visited:not(:hover):not(:focus)' )
			: $sel;
		$hover_sel = $this->gg_suffix_each( $sel, ':hover', ':focus' );
		// Editor force-state preview: pair hover with an ancestor .gg-force-hover.
		$hover_force = $this->gg_force_variant( $sel, 'hover' );
		if ( '' !== $hover_force ) {
			$hover_sel .= ', ' . $hover_force;
		}

		// Selected/Current state: target the selected class both at rest and on
		// hover so the selected styling wins over the generic hover styling.
		$selected_raw = (string) $args['selected_selector'];
		$selected_sel = '' !== $selected_raw ? $this->gg_suffix_each( $selected_raw, '', ':hover' ) : '';
		// Editor force-state preview: an ancestor .gg-force-selected forces the
		// base element to its selected look (uses the base $sel, since the live
		// selected class isn't present in the forced preview).
		$selected_force = '' !== $selected_raw ? $this->gg_force_variant( $sel, 'selected' ) : '';
		if ( '' !== $selected_force ) {
			$selected_sel = '' !== $selected_sel ? $selected_sel . ', ' . $selected_force : $selected_force;
		}
		$with_selected = (bool) $args['with_selected'] && '' !== $selected_sel;

		// Optional split-background selector. When set, only the BACKGROUND
		// controls (Normal + Hover) target this instead of $sel — so a button can
		// share one skin (typography / border / radius / padding / text colour)
		// across variants while the background splits per variant (e.g.
		// SessionsList's Book = .gg-booking-btn--primary vs Full/Waitlist =
		// .gg-booking-btn--secondary, both sharing the bare .gg-booking-btn skin).
		// Defaults to $sel (no split). The Selected-state background is unaffected.
		$bg_sel       = '' !== (string) $args['bg_selector'] ? (string) $args['bg_selector'] : $sel;
		$bg_hover_sel = $this->gg_suffix_each( $bg_sel, ':hover', ':focus' );
		$bg_hover_force = $this->gg_force_variant( $bg_sel, 'hover' );
		if ( '' !== $bg_hover_force ) {
			$bg_hover_sel .= ', ' . $bg_hover_force;
		}

		if ( '' !== (string) $args['heading'] ) {
			$this->add_control(
				"{$p}_heading",
				[
					'label'     => (string) $args['heading'],
					'type'      => Controls_Manager::HEADING,
					'separator' => 'before',
				]
			);
		}

		if ( $args['with_typography'] ) {
			$this->add_group_control(
				Group_Control_Typography::get_type(),
				[
					'name'     => "{$p}_typography",
					'selector' => $sel,
				]
			);
		}

		if ( $args['with_dimensions'] ) {
			$this->add_responsive_control(
				"{$p}_border_radius",
				[
					'label'      => esc_html__( 'Border Radius', 'gather-grove-core' ),
					'type'       => Controls_Manager::DIMENSIONS,
					'size_units' => [ 'px', '%' ],
					'selectors'  => [
						$sel => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
					],
				]
			);

			$this->add_responsive_control(
				"{$p}_padding",
				[
					'label'      => esc_html__( 'Padding', 'gather-grove-core' ),
					'type'       => Controls_Manager::DIMENSIONS,
					'size_units' => [ 'px', 'em' ],
					'selectors'  => [
						$sel => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
					],
				]
			);
		}

		if ( ! $args['primary'] ) {
			// Secondary / panel-internal button: Normal / Hover state tabs (same
			// organization as Primary, simpler set). Keys preserved from the
			// pre-v1.1.49 flat layout so saved values survive. Box Shadow (normal
			// + hover) added v1.1.49 — secondary buttons are fully customizable too
			// (default unset → no shadow; the consumer resets native/atomic chrome).
			$this->start_controls_tabs( "{$p}_state_tabs" );

			// --- Normal ---
			$this->start_controls_tab( "{$p}_state_normal", [ 'label' => esc_html__( 'Normal', 'gather-grove-core' ) ] );
			$this->add_control(
				"{$p}_text_color",
				[
					'label'     => esc_html__( 'Text Color', 'gather-grove-core' ),
					'type'      => Controls_Manager::COLOR,
					'selectors' => [ $text_sel => 'color: {{VALUE}};' ],
				]
			);
			if ( $args['with_border'] ) {
				// Full Border group (style + width + colour) — same Kit standard as
				// Primary, on both Normal (here) and Hover (below).
				$this->add_group_control(
					Group_Control_Border::get_type(),
					[
						'name'     => "{$p}_border",
						'selector' => $sel,
					]
				);
			} else {
				$this->add_control(
					"{$p}_border_color",
					[
						'label'     => esc_html__( 'Border Color', 'gather-grove-core' ),
						'type'      => Controls_Manager::COLOR,
						'selectors' => [ $sel => 'border-color: {{VALUE}};' ],
					]
				);
			}
			$this->add_group_control(
				Group_Control_Box_Shadow::get_type(),
				[
					'name'     => "{$p}_box_shadow",
					'selector' => $sel,
				]
			);
			$this->end_controls_tab();

			// --- Hover ---
			$this->start_controls_tab( "{$p}_state_hover", [ 'label' => esc_html__( 'Hover', 'gather-grove-core' ) ] );
			$this->add_control(
				"{$p}_hover_text_color",
				[
					'label'     => esc_html__( 'Text Color', 'gather-grove-core' ),
					'type'      => Controls_Manager::COLOR,
					'selectors' => [ $hover_sel => 'color: {{VALUE}};' ],
				]
			);
			$this->add_control(
				"{$p}_hover_background",
				[
					'label'     => esc_html__( 'Background', 'gather-grove-core' ),
					'type'      => Controls_Manager::COLOR,
					'selectors' => [ $bg_hover_sel => 'background-color: {{VALUE}};' ],
				]
			);
			if ( $args['with_border'] ) {
				// Full Border group on hover (style + width + colour) — same as
				// Primary; colour sub-key "{$p}_hover_border_color" preserved.
				$this->add_group_control(
					Group_Control_Border::get_type(),
					[
						'name'     => "{$p}_hover_border",
						'selector' => $hover_sel,
					]
				);
			} else {
				$this->add_control(
					"{$p}_hover_border_color",
					[
						'label'     => esc_html__( 'Border Color', 'gather-grove-core' ),
						'type'      => Controls_Manager::COLOR,
						'selectors' => [ $hover_sel => 'border-color: {{VALUE}};' ],
					]
				);
			}
			$this->add_group_control(
				Group_Control_Box_Shadow::get_type(),
				[
					'name'     => "{$p}_hover_box_shadow",
					'selector' => $hover_sel,
				]
			);
			$this->end_controls_tab();

			$this->end_controls_tabs();
			return;
		}

		// Primary CTA: Normal / Hover (and optionally Selected) state tabs.
		$this->start_controls_tabs( "{$p}_state_tabs" );

		// --- Normal ---
		$this->start_controls_tab( "{$p}_state_normal", [ 'label' => esc_html__( 'Normal', 'gather-grove-core' ) ] );

		$this->add_control(
			"{$p}_text_color",
			[
				'label'     => esc_html__( 'Text Color', 'gather-grove-core' ),
				'type'      => Controls_Manager::COLOR,
				'selectors' => [ $text_sel => 'color: {{VALUE}};' ],
			]
		);
		$this->add_control(
			"{$p}_background",
			[
				'label'     => esc_html__( 'Background', 'gather-grove-core' ),
				'type'      => Controls_Manager::COLOR,
				'selectors' => [ $bg_sel => 'background-color: {{VALUE}};' ],
			]
		);

		if ( $args['with_border'] ) {
			// Full Border group (style + width + colour) on every state tab —
			// Normal here, Hover + Selected below. Replaces the bare border-colour
			// control so width/style are stylable per state. The Kit standard
			// (with_border defaults true); the colour sub-field reuses the prior
			// "{$p}_border_color" key so the flip is value-safe.
			$this->add_group_control(
				Group_Control_Border::get_type(),
				[
					'name'     => "{$p}_border",
					'selector' => $sel,
				]
			);
		} else {
			$this->add_control(
				"{$p}_border_color",
				[
					'label'     => esc_html__( 'Border Color', 'gather-grove-core' ),
					'type'      => Controls_Manager::COLOR,
					'selectors' => [ $sel => 'border-color: {{VALUE}};' ],
				]
			);
		}

		$this->add_group_control(
			Group_Control_Box_Shadow::get_type(),
			[
				'name'     => "{$p}_box_shadow",
				'selector' => $sel,
			]
		);

		$this->end_controls_tab();

		// --- Hover ---
		$this->start_controls_tab( "{$p}_state_hover", [ 'label' => esc_html__( 'Hover', 'gather-grove-core' ) ] );

		$this->add_control(
			"{$p}_hover_text_color",
			[
				'label'     => esc_html__( 'Text Color', 'gather-grove-core' ),
				'type'      => Controls_Manager::COLOR,
				'selectors' => [ $hover_sel => 'color: {{VALUE}};' ],
			]
		);
		$this->add_control(
			"{$p}_hover_background",
			[
				'label'     => esc_html__( 'Background', 'gather-grove-core' ),
				'type'      => Controls_Manager::COLOR,
				'selectors' => [ $bg_hover_sel => 'background-color: {{VALUE}};' ],
			]
		);
		if ( $args['with_border'] ) {
			// Full Border group on hover too (style + width + colour). Value-safe:
			// the group's colour sub-field key is "{$p}_hover_border_color" — the
			// same key the bare control used — so prior hover-border-colour values
			// carry over and width/style become stylable. border-box keeps the
			// button from reflowing when only the border width changes on hover.
			$this->add_group_control(
				Group_Control_Border::get_type(),
				[
					'name'     => "{$p}_hover_border",
					'selector' => $hover_sel,
				]
			);
		} else {
			$this->add_control(
				"{$p}_hover_border_color",
				[
					'label'     => esc_html__( 'Border Color', 'gather-grove-core' ),
					'type'      => Controls_Manager::COLOR,
					'selectors' => [ $hover_sel => 'border-color: {{VALUE}};' ],
				]
			);
		}
		$this->add_group_control(
			Group_Control_Box_Shadow::get_type(),
			[
				'name'     => "{$p}_hover_box_shadow",
				'selector' => $hover_sel,
			]
		);
		$this->add_responsive_control(
			"{$p}_hover_transition",
			[
				'label'      => esc_html__( 'Transition Duration', 'gather-grove-core' ),
				'type'       => Controls_Manager::SLIDER,
				'size_units' => [ 'ms' ],
				'range'      => [ 'ms' => [ 'min' => 0, 'max' => 1000, 'step' => 25 ] ],
				'default'    => [ 'unit' => 'ms', 'size' => 150 ],
				'selectors'  => [
					// `transform` is included so a Lift-on-Hover (translateY) add-on
					// animates at the chosen duration too. No-op for buttons that
					// never transform (the property only transitions when it changes).
					$sel => 'transition: background-color {{SIZE}}{{UNIT}} ease, color {{SIZE}}{{UNIT}} ease, border-color {{SIZE}}{{UNIT}} ease, box-shadow {{SIZE}}{{UNIT}} ease, transform {{SIZE}}{{UNIT}} ease;',
				],
			]
		);

		$this->end_controls_tab();

		// --- Selected / Current (toggle/selectable class only) ---
		if ( $with_selected ) {
			$this->start_controls_tab( "{$p}_state_selected", [ 'label' => (string) $args['selected_label'] ] );

			$this->add_control(
				"{$p}_selected_text_color",
				[
					'label'     => esc_html__( 'Text Color', 'gather-grove-core' ),
					'type'      => Controls_Manager::COLOR,
					'selectors' => [ $selected_sel => 'color: {{VALUE}};' ],
				]
			);
			$this->add_control(
				"{$p}_selected_background",
				[
					'label'     => esc_html__( 'Background', 'gather-grove-core' ),
					'type'      => Controls_Manager::COLOR,
					'selectors' => [ $selected_sel => 'background-color: {{VALUE}};' ],
				]
			);
			if ( $args['with_border'] ) {
				// Full Border group on the Selected state too (colour sub-key
				// "{$p}_selected_border_color" preserved — value-safe).
				$this->add_group_control(
					Group_Control_Border::get_type(),
					[
						'name'     => "{$p}_selected_border",
						'selector' => $selected_sel,
					]
				);
			} else {
				$this->add_control(
					"{$p}_selected_border_color",
					[
						'label'     => esc_html__( 'Border Color', 'gather-grove-core' ),
						'type'      => Controls_Manager::COLOR,
						'selectors' => [ $selected_sel => 'border-color: {{VALUE}};' ],
					]
				);
			}
			$this->add_group_control(
				Group_Control_Box_Shadow::get_type(),
				[
					'name'     => "{$p}_selected_box_shadow",
					'selector' => $selected_sel,
				]
			);

			$this->end_controls_tab();
		}

		$this->end_controls_tabs();
	}
}
