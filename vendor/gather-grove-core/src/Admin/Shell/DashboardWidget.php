<?php
/**
 * Admin Shell — cross-plugin Gather Grove dashboard widget.
 *
 * Phase B (PR2). Adds a single "Gather Grove" widget to wp-admin/index.php that
 * shows an at-a-glance card per registered module. The widget body is lazy —
 * it renders an empty container and a small script fetches
 * DashboardController's `/dashboard` feed once the dashboard has painted, so
 * panel queries never block page load (contract §4.3).
 *
 * Registration + asset enqueue are both gated on the viewer being able to see
 * at least one module (R3): a user with no module capability gets no widget and
 * no script.
 *
 * Wired from Bootstrap::boot() (wp_dashboard_setup + admin_enqueue_scripts),
 * which captures the assembled Registry.
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Admin\Shell;

use GatherGrove\Core\Admin\Shell\Rest\DashboardController;
use GatherGrove\Core\Core;

defined( 'ABSPATH' ) || exit;

final class DashboardWidget {

	/** WP dashboard widget id. */
	public const WIDGET_ID = 'gg_admin_shell_dashboard';

	/** Script + style handle. */
	private const ASSET_HANDLE = 'gg-admin-shell';

	/**
	 * Registers the dashboard widget. Called on wp_dashboard_setup.
	 *
	 * Skips entirely when the viewer can't see any module — no empty widget.
	 */
	public static function register( Registry $registry ): void {
		if ( ! self::viewer_has_visible_module( $registry ) ) {
			return;
		}

		wp_add_dashboard_widget(
			self::WIDGET_ID,
			__( 'Gather Grove', 'gather-grove-core' ),
			[ self::class, 'render' ]
		);
	}

	/**
	 * Widget body — an empty container the script fills via REST. Markup only;
	 * no data lookups here (this runs during page render, not the lazy fetch).
	 */
	public static function render(): void {
		printf(
			'<div class="gg-admin-shell-dashboard" data-gg-admin-dashboard><p class="gg-admin-shell-dashboard__loading">%s</p></div>',
			esc_html__( 'Loading…', 'gather-grove-core' )
		);
	}

	/**
	 * Enqueues the widget's script + style on the dashboard screen only, and
	 * only for viewers who get the widget. Called on admin_enqueue_scripts.
	 */
	public static function enqueue( string $hook, Registry $registry ): void {
		if ( 'index.php' !== $hook ) {
			return;
		}

		if ( ! self::viewer_has_visible_module( $registry ) ) {
			return;
		}

		// Tokens first (0.22.0) so the widget's var(--gg-color-*) references
		// resolve to the Grove defaults even before a studio sets a brand —
		// matching what every sibling admin screen already shows.
		wp_enqueue_style(
			'gg-tokens',
			Core::asset_url( 'tokens/tokens.css' ),
			[],
			Core::VERSION
		);

		wp_enqueue_style(
			self::ASSET_HANDLE,
			Core::asset_url( 'assets/admin/css/gather-grove-admin-shell.css' ),
			[ 'gg-tokens' ],
			Core::VERSION
		);

		// Studio brand cascade for the at-a-glance widget on index.php — emit the
		// `:root { --gg-color-* }` overrides the studio set so the widget's accents
		// track the chosen palette. Empty when nothing is set (forest fallbacks in
		// the CSS stand). (ADR 0001 payload 3a — StyleBridge is core now.)
		$brand = ( new \GatherGrove\Core\Brand\StyleBridge() )->inline_css();
		if ( '' !== $brand ) {
			wp_add_inline_style( self::ASSET_HANDLE, wp_strip_all_tags( $brand ) );
		}

		wp_enqueue_script(
			self::ASSET_HANDLE,
			Core::asset_url( 'assets/admin/js/gather-grove-admin-shell.js' ),
			[],
			Core::VERSION,
			true
		);

		wp_localize_script(
			self::ASSET_HANDLE,
			'gatherGroveAdminShell',
			[
				'restUrl'   => esc_url_raw( rest_url( DashboardController::NAMESPACE . '/dashboard' ) ),
				'nonce'     => wp_create_nonce( 'wp_rest' ),
				'emptyText' => __( 'No studio activity to show yet.', 'gather-grove-core' ),
				'errorText' => __( 'Could not load dashboard data.', 'gather-grove-core' ),
			]
		);
	}

	/**
	 * Whether the current user can see at least one registered module. Mirrors
	 * the REST coarse gate so widget visibility and feed access stay in lockstep.
	 */
	private static function viewer_has_visible_module( Registry $registry ): bool {
		foreach ( $registry->all() as $module ) {
			$capability = (string) ( $module['capability'] ?? '' );

			if ( '' === $capability ? is_user_logged_in() : current_user_can( $capability ) ) {
				return true;
			}
		}

		return false;
	}
}
