<?php
/**
 * Tab-bar style control-builder for Gather Grove Elementor widgets.
 *
 * @package GatherGrove\Core
 */

declare(strict_types=1);

namespace GatherGrove\Core\Elementor\Kit;

defined( 'ABSPATH' ) || exit;

use Elementor\Controls_Manager;
use Elementor\Group_Control_Typography;

/**
 * Registers the canonical Gather Grove tab-bar style controls — the underline
 * bar, tab spacing/padding, tab typography, the inactive/hover states, and the
 * active-tab indicator. Both dashboard widgets (Client + Instructor) render the
 * same `__tabs` / `__tab` / `__tab--active` structure, so this builder is the
 * one place that pattern is described.
 *
 * The caller passes the three selectors (the bar, a single tab, the active tab);
 * the control keys are a FIXED standard set (`tabs_*` for bar-level controls,
 * `tab_*` for per-tab controls) so a widget that previously hand-rolled the same
 * keys keeps every saved value when it switches to this builder. A widget has at
 * most one tab bar, so fixed keys never collide.
 *
 * Composed into a widget as a trait so the widget stays `final` (rule 145). The
 * caller owns `start_controls_section()` / `end_controls_section()`. See
 * `src/Elementor/Kit/README.md`.
 */
trait TabControls {

	/**
	 * Register the tab-bar style controls inside the current controls section.
	 *
	 * @param array{tabs_selector:string,tab_selector:string,active_selector:string} $args {
	 *   @type string $tabs_selector   The tab bar container (`… .gg-…__tabs`).
	 *   @type string $tab_selector    A single tab (`… .gg-…__tab`).
	 *   @type string $active_selector The active tab (`… .gg-…__tab--active`).
	 * }
	 */
	protected function gg_register_tab_controls( array $args ): void {
		$tabs   = (string) ( $args['tabs_selector'] ?? '' );
		$tab    = (string) ( $args['tab_selector'] ?? '' );
		$active = (string) ( $args['active_selector'] ?? '' );
		if ( '' === $tabs || '' === $tab || '' === $active ) {
			return;
		}

		// ── Tab Bar ──────────────────────────────────────────────────────────

		$this->add_control(
			'tabs_border_color',
			[
				'label'     => esc_html__( 'Tab Bar Underline Color', 'gather-grove-core' ),
				'type'      => Controls_Manager::COLOR,
				'default'   => '',
				'selectors' => [ $tabs => 'border-bottom-color: {{VALUE}};' ],
			]
		);

		$this->add_responsive_control(
			'tabs_border_width',
			[
				'label'      => esc_html__( 'Tab Bar Underline Width', 'gather-grove-core' ),
				'type'       => Controls_Manager::SLIDER,
				'size_units' => [ 'px' ],
				'range'      => [ 'px' => [ 'min' => 1, 'max' => 6 ] ],
				'default'    => [ 'size' => 2, 'unit' => 'px' ],
				'selectors'  => [ $tabs => 'border-bottom-width: {{SIZE}}{{UNIT}};' ],
			]
		);

		$this->add_responsive_control(
			'tabs_bar_gap',
			[
				'label'       => esc_html__( 'Tab Bar Gap', 'gather-grove-core' ),
				'description' => esc_html__( 'Space between the tabs and the underline bar. Positive values push the underline below the tabs; negative values pull it up to run through them.', 'gather-grove-core' ),
				'type'        => Controls_Manager::SLIDER,
				'size_units'  => [ 'px' ],
				'range'       => [ 'px' => [ 'min' => -10, 'max' => 20 ] ],
				'default'     => [ 'size' => 6, 'unit' => 'px' ],
				'selectors'   => [ $tab => 'margin-bottom: {{SIZE}}{{UNIT}};' ],
			]
		);

		$this->add_responsive_control(
			'tabs_gap',
			[
				'label'      => esc_html__( 'Tab Gap', 'gather-grove-core' ),
				'type'       => Controls_Manager::SLIDER,
				'size_units' => [ 'px' ],
				'range'      => [ 'px' => [ 'min' => 0, 'max' => 40 ] ],
				'default'    => [ 'size' => 8, 'unit' => 'px' ],
				'selectors'  => [ $tabs => 'gap: {{SIZE}}{{UNIT}};' ],
			]
		);

		$this->add_responsive_control(
			'tabs_margin_bottom',
			[
				'label'      => esc_html__( 'Space Below Tab Bar', 'gather-grove-core' ),
				'type'       => Controls_Manager::SLIDER,
				'size_units' => [ 'px' ],
				'range'      => [ 'px' => [ 'min' => 0, 'max' => 60 ] ],
				'selectors'  => [ $tabs => 'margin-bottom: {{SIZE}}{{UNIT}};' ],
			]
		);

		// ── Tab Typography ─────────────────────────────────────────────────────

		$this->add_group_control(
			Group_Control_Typography::get_type(),
			[
				'name'     => 'tab_typography',
				'label'    => esc_html__( 'Tab Typography', 'gather-grove-core' ),
				'selector' => $tab,
			]
		);

		// ── Tab Padding ──────────────────────────────────────────────────────

		$this->add_responsive_control(
			'tab_padding_horizontal',
			[
				'label'      => esc_html__( 'Tab Side Padding', 'gather-grove-core' ),
				'type'       => Controls_Manager::SLIDER,
				'size_units' => [ 'px', 'em' ],
				'range'      => [ 'px' => [ 'min' => 0, 'max' => 60 ] ],
				'default'    => [ 'size' => 20, 'unit' => 'px' ],
				'selectors'  => [ $tab => 'padding-left: {{SIZE}}{{UNIT}}; padding-right: {{SIZE}}{{UNIT}};' ],
			]
		);

		$this->add_responsive_control(
			'tab_padding_top',
			[
				'label'      => esc_html__( 'Tab Top Padding', 'gather-grove-core' ),
				'type'       => Controls_Manager::SLIDER,
				'size_units' => [ 'px', 'em' ],
				'range'      => [ 'px' => [ 'min' => 0, 'max' => 40 ] ],
				'default'    => [ 'size' => 10, 'unit' => 'px' ],
				'selectors'  => [ $tab => 'padding-top: {{SIZE}}{{UNIT}};' ],
			]
		);

		$this->add_responsive_control(
			'tab_padding_bottom',
			[
				'label'       => esc_html__( 'Tab Bottom Padding', 'gather-grove-core' ),
				'description' => esc_html__( 'Controls the space between the tab text and the underline.', 'gather-grove-core' ),
				'type'        => Controls_Manager::SLIDER,
				'size_units'  => [ 'px', 'em' ],
				'range'       => [ 'px' => [ 'min' => 0, 'max' => 40 ] ],
				'default'     => [ 'size' => 10, 'unit' => 'px' ],
				'selectors'   => [ $tab => 'padding-bottom: {{SIZE}}{{UNIT}};' ],
			]
		);

		// ── Inactive Tab ─────────────────────────────────────────────────────

		$this->add_control(
			'tab_color',
			[
				'label'     => esc_html__( 'Tab Text Color', 'gather-grove-core' ),
				'type'      => Controls_Manager::COLOR,
				'default'   => '',
				'selectors' => [ $tab => 'color: {{VALUE}};' ],
			]
		);

		$this->add_control(
			'tab_hover_color',
			[
				'label'     => esc_html__( 'Tab Hover Color', 'gather-grove-core' ),
				'type'      => Controls_Manager::COLOR,
				'default'   => '',
				'selectors' => [ $tab . ':hover' => 'color: {{VALUE}};' ],
			]
		);

		// ── Active Tab ───────────────────────────────────────────────────────

		$this->add_control(
			'tab_active_heading',
			[
				'label'     => esc_html__( 'Active Tab Indicator', 'gather-grove-core' ),
				'type'      => Controls_Manager::HEADING,
				'separator' => 'before',
			]
		);

		$this->add_control(
			'tab_active_color',
			[
				'label'     => esc_html__( 'Active Tab Text Color', 'gather-grove-core' ),
				'type'      => Controls_Manager::COLOR,
				'default'   => '',
				'selectors' => [ $active => 'color: {{VALUE}};' ],
			]
		);

		$this->add_control(
			'tab_active_indicator_color',
			[
				'label'     => esc_html__( 'Active Indicator Color', 'gather-grove-core' ),
				'type'      => Controls_Manager::COLOR,
				'default'   => '',
				'selectors' => [ $active => 'border-bottom-color: {{VALUE}};' ],
			]
		);

		$this->add_responsive_control(
			'tab_active_indicator_width',
			[
				'label'      => esc_html__( 'Active Indicator Width', 'gather-grove-core' ),
				'type'       => Controls_Manager::SLIDER,
				'size_units' => [ 'px' ],
				'range'      => [ 'px' => [ 'min' => 1, 'max' => 6 ] ],
				'selectors'  => [ $active => 'border-bottom-width: {{SIZE}}{{UNIT}};' ],
			]
		);

		$this->add_control(
			'tab_active_background',
			[
				'label'     => esc_html__( 'Active Tab Background', 'gather-grove-core' ),
				'type'      => Controls_Manager::COLOR,
				'default'   => '',
				'selectors' => [ $active => 'background-color: {{VALUE}};' ],
			]
		);
	}
}
