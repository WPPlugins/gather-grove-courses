<?php
/**
 * Widget Kit — Filter Bar field controls.
 *
 * Registers the style controls for a widget's filter-bar FIELDS: the field
 * label (typography + colour) and the field inputs themselves — `<select>`
 * dropdowns and the free-text `<input>` (typography, text colour, background,
 * border, border-radius). Extracted from ScheduleWidget's hand-rolled filter
 * style section (Discovery arc D2) so the Schedule and Discovery filter bars
 * share one definition.
 *
 * Pills are NOT styled here — a tag-pill is a toggle/selectable button, so it
 * uses `gg_register_button_controls()` (button class #3, rule 117) with a
 * Selected tab. This builder owns the dropdown/field half only.
 *
 * Consumers `use` the trait and call `gg_register_filter_controls()` inside a
 * Style section. All selectors are caller-supplied so the builder is
 * widget-agnostic.
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Elementor\Kit;

defined( 'ABSPATH' ) || exit;

use Elementor\Controls_Manager;
use Elementor\Group_Control_Border;
use Elementor\Group_Control_Typography;

trait FilterControls {

	/**
	 * Registers filter-field style controls.
	 *
	 * @param array{
	 *   prefix:string,
	 *   field_selector:string,
	 *   label_selector?:string,
	 *   heading?:string
	 * } $args
	 *   prefix         Control-name prefix (e.g. 'filter').
	 *   field_selector Selector matching the <select> + <input> fields.
	 *   label_selector Selector matching the field label text (optional).
	 *   heading        Optional HEADING label rendered before the controls.
	 */
	protected function gg_register_filter_controls( array $args ): void {
		$prefix         = (string) ( $args['prefix'] ?? 'filter' );
		$field_selector = (string) ( $args['field_selector'] ?? '' );
		$label_selector = (string) ( $args['label_selector'] ?? '' );

		if ( '' === $field_selector ) {
			return;
		}

		if ( ! empty( $args['heading'] ) ) {
			$this->add_control(
				$prefix . '_fields_heading',
				[
					'label'     => (string) $args['heading'],
					'type'      => Controls_Manager::HEADING,
					'separator' => 'before',
				]
			);
		}

		if ( '' !== $label_selector ) {
			$this->add_group_control(
				Group_Control_Typography::get_type(),
				[
					'name'     => $prefix . '_label_typography',
					'label'    => esc_html__( 'Label Typography', 'gather-grove-core' ),
					'selector' => $label_selector,
				]
			);

			$this->add_control(
				$prefix . '_label_color',
				[
					'label'     => esc_html__( 'Label Color', 'gather-grove-core' ),
					'type'      => Controls_Manager::COLOR,
					'selectors' => [
						$label_selector => 'color: {{VALUE}};',
					],
				]
			);
		}

		$this->add_group_control(
			Group_Control_Typography::get_type(),
			[
				'name'     => $prefix . '_field_typography',
				'label'    => esc_html__( 'Field Typography', 'gather-grove-core' ),
				'selector' => $field_selector,
			]
		);

		$this->add_control(
			$prefix . '_field_text_color',
			[
				'label'     => esc_html__( 'Field Text Color', 'gather-grove-core' ),
				'type'      => Controls_Manager::COLOR,
				'selectors' => [
					$field_selector => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			$prefix . '_field_background',
			[
				'label'     => esc_html__( 'Field Background', 'gather-grove-core' ),
				'type'      => Controls_Manager::COLOR,
				'selectors' => [
					$field_selector => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_group_control(
			Group_Control_Border::get_type(),
			[
				'name'     => $prefix . '_field_border',
				'selector' => $field_selector,
			]
		);

		$this->add_responsive_control(
			$prefix . '_field_border_radius',
			[
				'label'      => esc_html__( 'Field Border Radius', 'gather-grove-core' ),
				'type'       => Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', '%' ],
				'selectors'  => [
					$field_selector => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);
	}
}
