<?php
/**
 * Form-field style control-builder for Gather Grove Elementor widgets.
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
 * Registers the canonical control set for a **form field** — text inputs,
 * selects, and textareas (e.g. the booking form's `.gg-booking-booking-form__input`,
 * the appointment guest inputs, the payment select). Extracted from
 * BookingFormWidget's hand-rolled "Fields" section (the prototype), so the
 * default `prefix => 'field'` reproduces its exact control keys + selectors —
 * a drop-in migration with zero value loss (it gains a Text Color the old
 * section lacked, which is additive).
 *
 * Controls (rule 117 — "each distinct element gets its own control"):
 *  - Typography, Text Color, Background, Border (a full Border group —
 *    style+width+colour — by default; a bare colour with `with_border=false`),
 *    Border Radius, Padding, optional Placeholder Color.
 *  - Focus state: border (group, matching Normal), background, box-shadow —
 *    deliberate focus visuals (the browser default focus ring is often
 *    understyled).
 *
 * Field WIDTH/positioning is NOT here — that's the form's concern (a Form Max
 * Width in the Layout section; fields are full-width by default). This builder
 * owns field APPEARANCE only (rule 117 — Layout owns positioning).
 *
 * Labels are a separate element — style them in the widget's own section (they
 * vary too much per widget to bundle here).
 *
 * Composed as a trait so the widget stays `final` (rule 145); carries its own
 * uniquely-named selector helper so a widget can `use` it alongside the other
 * Kit traits without a method collision.
 */
trait FieldControls {

	/**
	 * Suffix every comma-separated segment of a selector (field-local copy so
	 * this trait stays collision-free alongside the other Kit traits).
	 */
	private function gg_field_suffix_each( string $selector, string $suffix ): string {
		$out = [];
		foreach ( array_map( 'trim', explode( ',', $selector ) ) as $segment ) {
			if ( '' !== $segment ) {
				$out[] = $segment . $suffix;
			}
		}
		return implode( ', ', $out );
	}

	/**
	 * Editor-only force-state variant of a selector: an ancestor `.gg-force-{state}`
	 * class (added to the widget's inner root in edit mode) makes the element show
	 * the state's styling WITHOUT real interaction — so studios can preview/style
	 * `:focus` etc. in the canvas. Only `{{WRAPPER}}`-scoped segments get a variant
	 * (the force class lives under {{WRAPPER}}). Live pages never carry the class,
	 * so this is inert off the editor. Shared shape across the Kit builders.
	 */
	private function gg_field_force_variant( string $selector, string $state ): string {
		$out = [];
		foreach ( array_map( 'trim', explode( ',', $selector ) ) as $segment ) {
			if ( '' !== $segment && false !== strpos( $segment, '{{WRAPPER}} ' ) ) {
				$out[] = str_replace( '{{WRAPPER}} ', '{{WRAPPER}} .gg-force-' . $state . ' ', $segment );
			}
		}
		return implode( ', ', $out );
	}

	/**
	 * Register the field control group inside the current controls section.
	 *
	 * @param array{
	 *   prefix?:string,
	 *   selector:string,
	 *   focus_selector?:string,
	 *   heading?:string,
	 *   with_border?:bool,
	 *   with_placeholder?:bool
	 * } $args {
	 *   @type string $prefix           Control-name prefix. Default 'field'.
	 *   @type string $selector         Base CSS selector for the field(s) (may be comma-joined). Required.
	 *   @type string $focus_selector   Selector for the :focus state. Default: each $selector segment + ':focus'.
	 *   @type string $heading          Optional HEADING label before the group.
	 *   @type bool   $with_border       Normal + Focus use a full Border group (style+width+colour) instead of a bare border-colour. The Kit standard — default true. Value-safe either way (the group's colour sub-field reuses "{prefix}_border_color" / "{prefix}_focus_border_color").
	 *   @type bool   $with_placeholder  Add a Placeholder Color control. Default false.
	 * }
	 */
	protected function gg_register_field_controls( array $args ): void {
		$args = wp_parse_args(
			$args,
			[
				'prefix'           => 'field',
				'selector'         => '',
				'focus_selector'   => '',
				'heading'          => '',
				'with_border'      => true,
				'with_placeholder' => false,
			]
		);

		$p   = (string) $args['prefix'];
		$sel = (string) $args['selector'];
		if ( '' === $sel ) {
			return;
		}
		$focus = '' !== (string) $args['focus_selector']
			? (string) $args['focus_selector']
			: $this->gg_field_suffix_each( $sel, ':focus' );
		// Pair with the editor force-state variant so the Preview State switcher
		// can show the focus look without real focus.
		$focus_force = $this->gg_field_force_variant( $sel, 'focus' );
		if ( '' !== $focus_force ) {
			$focus .= ', ' . $focus_force;
		}

		if ( '' !== (string) $args['heading'] ) {
			$this->add_control( "{$p}_heading", [
				'label'     => (string) $args['heading'],
				'type'      => Controls_Manager::HEADING,
				'separator' => 'before',
			] );
		}

		$this->add_group_control( Group_Control_Typography::get_type(), [
			'name'     => "{$p}_typography",
			'label'    => esc_html__( 'Typography', 'gather-grove-core' ),
			'selector' => $sel,
		] );

		$this->add_control( "{$p}_text_color", [
			'label'     => esc_html__( 'Text Color', 'gather-grove-core' ),
			'type'      => Controls_Manager::COLOR,
			'selectors' => [ $sel => 'color: {{VALUE}};' ],
		] );

		$this->add_control( "{$p}_background", [
			'label'     => esc_html__( 'Background', 'gather-grove-core' ),
			'type'      => Controls_Manager::COLOR,
			'selectors' => [ $sel => 'background-color: {{VALUE}};' ],
		] );

		if ( $args['with_border'] ) {
			$this->add_group_control( Group_Control_Border::get_type(), [
				'name'     => "{$p}_border",
				'selector' => $sel,
			] );
		} else {
			$this->add_control( "{$p}_border_color", [
				'label'     => esc_html__( 'Border Color', 'gather-grove-core' ),
				'type'      => Controls_Manager::COLOR,
				'selectors' => [ $sel => 'border-color: {{VALUE}};' ],
			] );
		}

		$this->add_responsive_control( "{$p}_border_radius", [
			'label'      => esc_html__( 'Border Radius', 'gather-grove-core' ),
			'type'       => Controls_Manager::DIMENSIONS,
			'size_units' => [ 'px', '%' ],
			'selectors'  => [
				$sel => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
			],
		] );

		$this->add_responsive_control( "{$p}_padding", [
			'label'      => esc_html__( 'Padding', 'gather-grove-core' ),
			'type'       => Controls_Manager::DIMENSIONS,
			'size_units' => [ 'px', 'em' ],
			'selectors'  => [
				$sel => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
			],
		] );

		if ( $args['with_placeholder'] ) {
			$this->add_control( "{$p}_placeholder_color", [
				'label'     => esc_html__( 'Placeholder Color', 'gather-grove-core' ),
				'type'      => Controls_Manager::COLOR,
				'selectors' => [ $this->gg_field_suffix_each( $sel, '::placeholder' ) => 'color: {{VALUE}};' ],
			] );
		}

		// Focus state.
		$this->add_control( "{$p}_focus_heading", [
			'label'     => esc_html__( 'Field Focus State', 'gather-grove-core' ),
			'type'      => Controls_Manager::HEADING,
			'separator' => 'before',
		] );
		if ( $args['with_border'] ) {
			// Full Border group on focus too (style + width + colour) — parity with
			// the Normal border. Value-safe: the group's colour sub-field key is
			// "{$p}_focus_border_color", the same key the bare control used.
			$this->add_group_control( Group_Control_Border::get_type(), [
				'name'     => "{$p}_focus_border",
				'selector' => $focus,
			] );
		} else {
			$this->add_control( "{$p}_focus_border_color", [
				'label'     => esc_html__( 'Focus Border Color', 'gather-grove-core' ),
				'type'      => Controls_Manager::COLOR,
				'selectors' => [ $focus => 'border-color: {{VALUE}};' ],
			] );
		}
		$this->add_control( "{$p}_focus_background", [
			'label'     => esc_html__( 'Focus Background', 'gather-grove-core' ),
			'type'      => Controls_Manager::COLOR,
			'selectors' => [ $focus => 'background-color: {{VALUE}};' ],
		] );
		$this->add_group_control( Group_Control_Box_Shadow::get_type(), [
			'name'     => "{$p}_focus_box_shadow",
			'label'    => esc_html__( 'Focus Box Shadow', 'gather-grove-core' ),
			'selector' => $focus,
		] );
		// Transition is set on the base field (not :focus) so it animates both
		// into AND out of focus.
		$this->add_responsive_control( "{$p}_focus_transition", [
			'label'      => esc_html__( 'Transition Duration', 'gather-grove-core' ),
			'type'       => Controls_Manager::SLIDER,
			'size_units' => [ 'ms' ],
			'range'      => [ 'ms' => [ 'min' => 0, 'max' => 1000, 'step' => 25 ] ],
			'default'    => [ 'unit' => 'ms', 'size' => 150 ],
			'selectors'  => [
				$sel => 'transition: border-color {{SIZE}}{{UNIT}} ease, background-color {{SIZE}}{{UNIT}} ease, box-shadow {{SIZE}}{{UNIT}} ease;',
			],
		] );
	}
}
