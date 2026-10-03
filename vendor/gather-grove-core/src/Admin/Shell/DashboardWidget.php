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

	/** Script handle. */
	private const ASSET_HANDLE = 'gg-admin-shell';

	/**
	 * Style handle — the widget's own scoped sheet. Distinct from the shell
	 * pages' `gg-admin-shell` style so the two never share inline CSS.
	 */
	public const STYLE_HANDLE = 'gg-dashboard-widget';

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

		// 🚨 Nothing at `:root` / `body` on the WordPress Dashboard (0.71.1,
		// wp.org review). This used to enqueue tokens.css and the studio's
		// FRONT-END palette (StyleBridge::inline_css()) here, which declared
		// `--gg-*` on `:root` for a screen Gather Grove does not own. The widget
		// now carries its own sheet with every selector under the widget's
		// postbox id, and the studio accent — the admin-safe, contrast-clamped
		// identity layer (StyleBridge::admin_vars()) — is declared on that same
		// id, so it inherits into the widget and nowhere else.
		wp_enqueue_style(
			self::STYLE_HANDLE,
			Core::asset_url( 'assets/admin/css/gg-dashboard-widget.css' ),
			[],
			Core::VERSION
		);

		$accent = self::scoped_accent_css( ( new \GatherGrove\Core\Brand\StyleBridge() )->admin_vars() );
		if ( '' !== $accent ) {
			wp_add_inline_style( self::STYLE_HANDLE, wp_strip_all_tags( $accent ) );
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
	 * The admin accent declarations wrapped in the widget's own postbox id.
	 *
	 * Custom properties inherit, so declaring them on `#<widget id>` reaches
	 * every rule in gg-dashboard-widget.css and nothing outside the widget.
	 *
	 * @param string $declarations `--gg-*: value;` pairs, no selector.
	 * @return string A single `#gg_admin_shell_dashboard { … }` block, or ''.
	 */
	public static function scoped_accent_css( string $declarations ): string {
		$declarations = trim( $declarations );
		if ( '' === $declarations || false !== strpbrk( $declarations, '{}<>' ) ) {
			return '';
		}

		return '#' . self::WIDGET_ID . ' { ' . $declarations . ' }';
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
