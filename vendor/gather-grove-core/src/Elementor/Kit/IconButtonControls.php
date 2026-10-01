<?php
/**
 * Icon-button style control-builder for Gather Grove Elementor widgets.
 *
 * @package GatherGrove\Core
 */

declare(strict_types=1);

namespace GatherGrove\Core\Elementor\Kit;

defined( 'ABSPATH' ) || exit;

use Elementor\Controls_Manager;
use Elementor\Group_Control_Border;
use Elementor\Group_Control_Box_Shadow;

/**
 * Registers the canonical control set for an **icon button** — a button whose
 * label is a glyph / icon rather than text (e.g. the calendar popover close
 * "×"). Distinct element class from the text buttons in {@see ButtonControls}:
 * the size control drives `font-size` (the glyph size) rather than typography,
 * and there is no text-typography group.
 *
 * Controls (rule 117 — "each distinct element gets its own control of the right
 * type"):
 *  - Icon Size (font-size), Padding, Border Radius.
 *  - Normal / Hover state tabs: colour, background, border colour (or a full
 *    Border group via `with_border`), box-shadow; Hover adds a transition.
 *
 * "Beautiful by default, fully customizable": leave a control unset and the
 * widget's base CSS default applies; set it and the direct property wins.
 *
 * Multi-surface / body-mounted selectors are supported the same way as
 * {@see ButtonControls} — pass a comma-joined selector and pseudo-classes are
 * appended per segment. (The calendar popover is body-mounted, so its selector
 * is intentionally unscoped — the rule 117 popover exception.)
 *
 * Self-contained: carries its own uniquely-named selector helper so a widget
 * can `use` both this trait and {@see ButtonControls} without a method
 * collision. Composed as a trait so the widget stays `final` (rule 145).
 */
trait IconButtonControls {

	/**
	 * Suffix every comma-separated segment of a selector with each suffix.
	 * (Icon-button-local copy so this trait stays collision-free alongside
	 * {@see ButtonControls::gg_suffix_each()}.)
	 *
	 * @param string    $selector  One or more comma-separated CSS selectors.
	 * @param string ...$suffixes  Suffixes to append to each segment.
	 */
	private function gg_icon_suffix_each( string $selector, string ...$suffixes ): string {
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
	 * Editor-only force-state variant — see ButtonControls::gg_force_variant().
	 */
	private function gg_icon_force_variant( string $selector, string $state ): string {
		$out = [];
		foreach ( array_map( 'trim', explode( ',', $selector ) ) as $segment ) {
			if ( '' !== $segment && false !== strpos( $segment, '{{WRAPPER}} ' ) ) {
				$out[] = str_replace( '{{WRAPPER}} ', '{{WRAPPER}} .gg-force-' . $state . ' ', $segment );
			}
		}
		return implode( ', ', $out );
	}

	/**
	 * Register the icon-button control group inside the current controls section.
	 *
	 * @param array{
	 *   prefix?:string,
	 *   selector:string,
	 *   heading?:string,
	 *   with_border?:bool
	 * } $args {
	 *   @type string $prefix       Control-name prefix (e.g. 'popover_close'). Default 'icon_button'.
	 *   @type string $selector     Base CSS selector for the icon button (may be comma-joined / unscoped). Required.
	 *   @type string $heading      Optional HEADING label before the group.
	 *   @type bool   $with_border  Normal tab uses a full Border group instead of a bare border-colour control. Default false.
	 * }
	 */
	protected function gg_register_icon_button_controls( array $args ): void {
		$args = wp_parse_args(
			$args,
			[
				'prefix'      => 'icon_button',
				'selector'    => '',
				'heading'     => '',
				'with_border' => true,
			]
		);

		$p   = (string) $args['prefix'];
		$sel = (string) $args['selector'];

		if ( '' === $sel ) {
			return;
		}

		$hover_sel = $this->gg_icon_suffix_each( $sel, ':hover', ':focus' );
		$hover_force = $this->gg_icon_force_variant( $sel, 'hover' );
		if ( '' !== $hover_force ) {
			$hover_sel .= ', ' . $hover_force;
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

		$this->add_responsive_control(
			"{$p}_icon_size",
			[
				'label'      => esc_html__( 'Icon Size', 'gather-grove-core' ),
				'type'       => Controls_Manager::SLIDER,
				'size_units' => [ 'px', 'em', 'rem' ],
				'range'      => [
					'px'  => [ 'min' => 8, 'max' => 48 ],
					'em'  => [ 'min' => 0.5, 'max' => 4, 'step' => 0.1 ],
					'rem' => [ 'min' => 0.5, 'max' => 4, 'step' => 0.1 ],
				],
				'selectors'  => [
					$sel => 'font-size: {{SIZE}}{{UNIT}};',
				],
			]
		);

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

		$this->start_controls_tabs( "{$p}_state_tabs" );

		// --- Normal ---
		$this->start_controls_tab( "{$p}_state_normal", [ 'label' => esc_html__( 'Normal', 'gather-grove-core' ) ] );

		$this->add_control(
			"{$p}_color",
			[
				'label'     => esc_html__( 'Icon Color', 'gather-grove-core' ),
				'type'      => Controls_Manager::COLOR,
				'selectors' => [ $sel => 'color: {{VALUE}};' ],
			]
		);
		$this->add_control(
			"{$p}_background",
			[
				'label'     => esc_html__( 'Background', 'gather-grove-core' ),
				'type'      => Controls_Manager::COLOR,
				'selectors' => [ $sel => 'background-color: {{VALUE}};' ],
			]
		);

		if ( $args['with_border'] ) {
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
			"{$p}_hover_color",
			[
				'label'     => esc_html__( 'Icon Color', 'gather-grove-core' ),
				'type'      => Controls_Manager::COLOR,
				'selectors' => [ $hover_sel => 'color: {{VALUE}};' ],
			]
		);
		$this->add_control(
			"{$p}_hover_background",
			[
				'label'     => esc_html__( 'Background', 'gather-grove-core' ),
				'type'      => Controls_Manager::COLOR,
				'selectors' => [ $hover_sel => 'background-color: {{VALUE}};' ],
			]
		);
		if ( $args['with_border'] ) {
			// Full Border group on hover too (colour sub-key "{$p}_hover_border_color"
			// preserved — value-safe). Kit standard, matches ButtonControls.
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
					$sel => 'transition: background-color {{SIZE}}{{UNIT}} ease, color {{SIZE}}{{UNIT}} ease, border-color {{SIZE}}{{UNIT}} ease, box-shadow {{SIZE}}{{UNIT}} ease;',
				],
			]
		);

		$this->end_controls_tab();

		$this->end_controls_tabs();
	}
}
