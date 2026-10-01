<?php
/**
 * Session-meta visibility toggles for Gather Grove Elementor widgets.
 *
 * @package GatherGrove\Core
 */

declare(strict_types=1);

namespace GatherGrove\Core\Elementor\Kit;

defined( 'ABSPATH' ) || exit;

use Elementor\Controls_Manager;

/**
 * Registers the canonical "Show Date / Show Time / Show Duration" content
 * toggles (rule 117 — a content toggle for every renderable element). Every
 * session-rendering widget (ScheduleWidget, SessionsList, ClassSessions,
 * Instructor / Location sessions) shows a session's date · time · duration, and
 * studios need to hide individual parts (e.g. a 5-day camp wants the date range
 * but not the 360-min duration — see first-client feedback #4). This builder is
 * the single source of those three toggles so they behave identically across
 * widgets.
 *
 * All three default to `yes` (back-compat — existing placed widgets render
 * unchanged). The toggle KEYS default to `show_date` / `show_time` /
 * `show_duration`; pass a `prefix` if a widget needs to namespace them.
 *
 * Composed into a widget as a trait so the widget stays `final` (rule 145). See
 * `src/Elementor/Kit/README.md`.
 */
trait SessionMetaControls {

	/**
	 * Register the three session-meta visibility toggles inside the current
	 * controls section (the caller owns start/end_controls_section).
	 *
	 * @param array{
	 *   prefix?:string,
	 *   condition?:array,
	 *   defaults?:array<string,string>
	 * } $args {
	 *   @type string $prefix    Optional key prefix (e.g. 'foo_' → 'foo_show_date'). Default ''.
	 *   @type array  $condition Optional Elementor `condition` applied to all three controls (e.g. hide on calendar view).
	 *   @type array  $defaults  Optional per-part default override keyed by 'date'|'time'|'duration' (value 'yes'|''). Default all 'yes'.
	 * }
	 */
	protected function gg_register_session_meta_controls( array $args = [] ): void {
		$prefix    = isset( $args['prefix'] ) ? (string) $args['prefix'] : '';
		$condition = ( ! empty( $args['condition'] ) && is_array( $args['condition'] ) ) ? $args['condition'] : [];
		$defaults  = (array) ( $args['defaults'] ?? [] );

		$fields = [
			'date'     => [ 'key' => $prefix . 'show_date',     'label' => esc_html__( 'Date', 'gather-grove-core' ) ],
			'time'     => [ 'key' => $prefix . 'show_time',     'label' => esc_html__( 'Time', 'gather-grove-core' ) ],
			'duration' => [ 'key' => $prefix . 'show_duration', 'label' => esc_html__( 'Duration', 'gather-grove-core' ) ],
		];

		foreach ( $fields as $slug => $field ) {
			$config = [
				'label'        => $field['label'],
				'type'         => Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => array_key_exists( $slug, $defaults ) ? (string) $defaults[ $slug ] : 'yes',
			];
			if ( $condition ) {
				$config['condition'] = $condition;
			}
			$this->add_control( $field['key'], $config );
		}
	}
}
