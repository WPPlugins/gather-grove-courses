<?php
/**
 * Admin Shell — the unified Gather Grove → Dashboard page.
 *
 * Phase B (PR3). The fuller, server-rendered counterpart to the lazy dashboard
 * widget (DashboardWidget): same data — each registered module's
 * `dashboard_panel` — laid out as cards on a full admin page rather than a
 * compact widget. Because this runs on a real admin page (screen object
 * present), the panel callbacks are invoked directly here; no REST round-trip.
 *
 * Panels are filtered by the viewer's per-module capability (R3) so a manager
 * who can't see Bookings never sees that card.
 *
 * (R5 note: the cross-plugin Members/Clients view is meant to be the eventual
 * headline of this page — deferred until `wp_gg_members` lands. For now it's a
 * grid of per-module panels.)
 *
 * Contract reference: admin-shell-contract.md §8 item 1 + §4.3 + §13.3 (R3/R5).
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Admin\Shell;

defined( 'ABSPATH' ) || exit;

final class DashboardShellPage {

	/**
	 * Renders the Gather Grove Dashboard page.
	 *
	 * Pulled from the registry the shell assembled at plugins_loaded — the same
	 * instance the widget + REST controller read, kept on Bootstrap.
	 */
	public static function render(): void {
		$registry = Bootstrap::registry();
		$panels   = self::collect_panels( $registry );

		echo '<div class="wrap gg-shell-page gg-shell-dashboard">';
		printf( '<h1>%s</h1>', esc_html__( 'Gather Grove', 'gather-grove-core' ) );
		printf(
			'<p class="gg-shell-page__intro">%s</p>',
			esc_html__( 'An at-a-glance view across your Gather Grove plugins.', 'gather-grove-core' )
		);

		if ( empty( $panels ) ) {
			printf(
				'<p class="gg-shell-empty">%s</p>',
				esc_html__( 'No studio activity to show yet.', 'gather-grove-core' )
			);
			echo '</div>';
			return;
		}

		echo '<div class="gg-shell-grid">';
		foreach ( $panels as $panel ) {
			self::render_panel( $panel );
		}
		echo '</div>';

		echo '</div>';
	}

	/**
	 * Gathers each visible module's panel data array. A module is included only
	 * when the viewer satisfies its capability and it defines a dashboard_panel.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function collect_panels( Registry $registry ): array {
		$panels = [];

		foreach ( $registry->all() as $id => $module ) {
			$capability = (string) ( $module['capability'] ?? '' );
			$visible    = '' === $capability ? is_user_logged_in() : current_user_can( $capability );
			if ( ! $visible ) {
				continue;
			}

			$callback = $module['dashboard_panel'] ?? null;
			if ( ! is_callable( $callback ) ) {
				continue;
			}

			$panel = Contract::call_dashboard_panel( (string) $id, $callback );
			if ( ! empty( $panel ) ) {
				$panels[] = $panel;
			}
		}

		return $panels;
	}

	/**
	 * Renders one module panel card. Mirrors the markup the widget JS builds, so
	 * the standalone shell CSS styles both surfaces identically.
	 *
	 * @param array<string, mixed> $panel
	 */
	private static function render_panel( array $panel ): void {
		echo '<div class="gg-shell-card">';

		if ( ! empty( $panel['title'] ) ) {
			printf( '<h2 class="gg-shell-card__title">%s</h2>', esc_html( (string) $panel['title'] ) );
		}

		$metrics = ( isset( $panel['metrics'] ) && is_array( $panel['metrics'] ) ) ? $panel['metrics'] : [];
		if ( $metrics ) {
			echo '<ul class="gg-shell-card__metrics">';
			foreach ( $metrics as $metric ) {
				if ( ! is_array( $metric ) ) {
					continue;
				}

				$label = (string) ( $metric['label'] ?? '' );
				$value = (string) ( $metric['value'] ?? '' );
				$href  = (string) ( $metric['href'] ?? '' );

				echo '<li class="gg-shell-card__metric">';
				if ( '' !== $href ) {
					printf(
						'<a class="gg-shell-card__value" href="%s">%s</a>',
						esc_url( $href ),
						esc_html( $value )
					);
				} else {
					printf( '<span class="gg-shell-card__value">%s</span>', esc_html( $value ) );
				}
				printf( '<span class="gg-shell-card__label">%s</span>', esc_html( $label ) );
				echo '</li>';
			}
			echo '</ul>';
		}

		$cta = ( isset( $panel['cta'] ) && is_array( $panel['cta'] ) ) ? $panel['cta'] : [];
		if ( ! empty( $cta['href'] ) && ! empty( $cta['label'] ) ) {
			printf(
				'<a class="button gg-shell-card__cta" href="%s">%s</a>',
				esc_url( (string) $cta['href'] ),
				esc_html( (string) $cta['label'] )
			);
		}

		echo '</div>';
	}
}
