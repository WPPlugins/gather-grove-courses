<?php
/**
 * Editor-preview controls for Gather Grove Elementor widgets.
 *
 * @package GatherGrove\Core
 */

declare(strict_types=1);

namespace GatherGrove\Core\Elementor\Kit;

defined( 'ABSPATH' ) || exit;

use Elementor\Controls_Manager;

/**
 * "Live Data Preview" — lets a widget render the studio's REAL data in the
 * Elementor editor canvas instead of a dummy placeholder, so studios can style
 * against their actual content without bouncing between edit and live views
 * (the Loop-Grid "query source" idea). The Elementor editor preview iframe is a
 * frontend request, so a widget's real render path can run there — it just
 * normally short-circuits to a placeholder on `is_edit_mode()`.
 *
 * Two controls (the second optional):
 *   - "Preview in editor" : Sample data (default) | Real data.
 *   - "Preview state"     : when the widget passes `states`, a SELECT choosing
 *                           which SAMPLE state the placeholder shows (e.g. a
 *                           card with/without an upcoming session). Hidden in
 *                           Real-data mode. Generalises the hand-rolled
 *                           BookingForm preview-state switcher (rule 117).
 *
 * Default is Sample data — preserving the "style every state even with no data"
 * benefit and adding zero query load unless a studio opts in. Consumers must
 * fall back to the placeholder when real data can't be resolved (no item
 * picked, empty result, no page context inside the editor).
 *
 * Composed into a widget as a trait so the widget stays `final` (rule 145). See
 * `src/Elementor/Kit/README.md`.
 */
trait EditorPreviewControls {

	/**
	 * Register the editor-preview controls inside the current controls section
	 * (the caller owns start/end_controls_section — typically a dedicated
	 * Content → "Editor Preview" section).
	 *
	 * @param array{
	 *   states?:array<string,string>,
	 *   default_state?:string,
	 *   real_data_description?:string,
	 *   with_real_data?:bool
	 * } $args {
	 *   @type array  $states                Optional `value => label` sample states. Omit for widgets with a single sample state.
	 *   @type string $default_state         Default selected state key. Default 'default'.
	 *   @type string $real_data_description Override the "Preview in editor" description (e.g. note a per-widget edge like auto-mode).
	 *   @type bool   $with_real_data        Whether to offer the Sample/Real source toggle. Default true. Pass false for request-driven widgets where real data can't resolve in the editor (e.g. BookingForm — no session context; Stripe-mounted) — only the sample-state SELECT is registered, and `gg_preview_real_data()` always returns false.
	 * }
	 */
	protected function gg_register_editor_preview_controls( array $args = [] ): void {
		$states         = (array) ( $args['states'] ?? [] );
		$default_state  = (string) ( $args['default_state'] ?? 'default' );
		$real_desc      = (string) ( $args['real_data_description'] ?? '' );
		$with_real_data = (bool) ( $args['with_real_data'] ?? true );

		if ( $with_real_data ) {
			$this->add_control(
				'gg_editor_preview_source',
				[
					'label'       => esc_html__( 'Preview in editor', 'gather-grove-core' ),
					'type'        => Controls_Manager::SELECT,
					'options'     => [
						'sample' => esc_html__( 'Sample data', 'gather-grove-core' ),
						'real'   => esc_html__( 'Real data', 'gather-grove-core' ),
					],
					'default'     => 'sample',
					'description' => '' !== $real_desc
						? $real_desc
						: esc_html__( 'Sample data shows a styleable placeholder. Real data renders your studio\'s actual content in the editor canvas. No effect on the live page.', 'gather-grove-core' ),
				]
			);
		}

		if ( ! empty( $states ) ) {
			$state_args = [
				'label'       => esc_html__( 'Preview state', 'gather-grove-core' ),
				'type'        => Controls_Manager::SELECT,
				'options'     => $states,
				'default'     => $default_state,
				'description' => esc_html__( 'Which sample state to show while styling. No effect on the live page.', 'gather-grove-core' ),
			];
			// Only gate the state SELECT on the source toggle when that toggle
			// exists (i.e. real-data is offered); otherwise it's always shown.
			if ( $with_real_data ) {
				$state_args['condition'] = [ 'gg_editor_preview_source' => 'sample' ];
			}
			$this->add_control( 'gg_editor_preview_state', $state_args );
		}
	}

	/**
	 * Whether the widget should render REAL data in the editor canvas right now:
	 * true only inside the editor AND when the studio set "Preview in editor" to
	 * Real data. Always false on the live front end (the widget renders real data
	 * there regardless — this guards the editor-only branch).
	 *
	 * @param array<string,mixed>|null $settings Optional pre-fetched settings.
	 */
	protected function gg_preview_real_data( ?array $settings = null ): bool {
		if ( ! \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			return false;
		}
		if ( null === $settings ) {
			$settings = $this->get_settings_for_display();
		}
		return 'real' === ( $settings['gg_editor_preview_source'] ?? 'sample' );
	}

	/**
	 * The selected sample preview state (the placeholder reads this to choose
	 * which state to mock). Defaults to 'default'.
	 *
	 * @param array<string,mixed>|null $settings Optional pre-fetched settings.
	 */
	protected function gg_preview_state( ?array $settings = null ): string {
		if ( null === $settings ) {
			$settings = $this->get_settings_for_display();
		}
		return (string) ( $settings['gg_editor_preview_state'] ?? 'default' );
	}

	/**
	 * Register the editor-only "Preview Interactive State" SELECT (Normal / Hover
	 * / Focus / Selected). The widget reads it via gg_interactive_state_class()
	 * and adds the returned `gg-force-*` class to its inner root IN THE EDITOR
	 * ONLY; the Kit builders pair their hover/focus/selected selectors with a
	 * matching `.gg-force-*` ancestor variant, so the state's styling shows in the
	 * canvas without real interaction. No effect on the live page.
	 *
	 * @param array{states?:string[]} $args `states` limits which options show
	 *        (subset of hover/focus/selected) — e.g. a form widget with no toggle
	 *        passes ['hover','focus']. Default all three.
	 */
	protected function gg_register_interactive_state_control( array $args = [] ): void {
		$all = [
			'hover'    => esc_html__( 'Hover', 'gather-grove-core' ),
			'focus'    => esc_html__( 'Focus', 'gather-grove-core' ),
			'selected' => esc_html__( 'Selected', 'gather-grove-core' ),
		];
		$wanted  = (array) ( $args['states'] ?? array_keys( $all ) );
		$options = [ '' => esc_html__( 'Normal', 'gather-grove-core' ) ];
		foreach ( $wanted as $state ) {
			if ( isset( $all[ $state ] ) ) {
				$options[ $state ] = $all[ $state ];
			}
		}

		$this->add_control( 'gg_preview_interactive_state', [
			'label'       => esc_html__( 'Preview: Interactive State', 'gather-grove-core' ),
			'type'        => \Elementor\Controls_Manager::SELECT,
			'default'     => '',
			'options'     => $options,
			'description' => esc_html__( 'Editor only — force the hover / focus / selected look so you can style it without interacting. No effect on the live page.', 'gather-grove-core' ),
		] );
	}

	/**
	 * The `gg-force-{state}` class for the chosen interactive-state preview, or ''
	 * for Normal. Returns '' outside the editor so the class never reaches the
	 * live page. Add it to the widget's inner root in the render.
	 */
	protected function gg_interactive_state_class( ?array $settings = null ): string {
		if ( ! \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			return '';
		}
		if ( null === $settings ) {
			$settings = $this->get_settings_for_display();
		}
		$state = (string) ( $settings['gg_preview_interactive_state'] ?? '' );
		return in_array( $state, [ 'hover', 'focus', 'selected' ], true ) ? 'gg-force-' . $state : '';
	}
}
