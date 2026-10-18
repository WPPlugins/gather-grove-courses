<?php
/**
 * Admin Shell — dashboard panel REST feed.
 *
 * Backs the cross-plugin Gather Grove dashboard widget (DashboardWidget). The
 * widget paints an empty container, then fetches this route once to fill in a
 * card per registered module — keeping wp-admin/index.php fast even with
 * several plugins registered (contract §4.3).
 *
 * Namespace `gather-grove/admin/v1` is the SHELL's own namespace, distinct from
 * each module's `rest_namespace` (e.g. Booking's `gather-grove/v1`). Registered
 * at rest_api_init from Bootstrap::boot(), which captures the assembled Registry.
 *
 * Each module's panel is cached for 60 seconds, per module per user, so a
 * dashboard refresh doesn't re-run every module's panel query (contract §4.3).
 * Panels are filtered by the viewer's per-module capability (R3) — a manager who
 * can't see Bookings never receives that card.
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Admin\Shell\Rest;

use GatherGrove\Core\Admin\Shell\Contract;
use GatherGrove\Core\Admin\Shell\Registry;

defined( 'ABSPATH' ) || exit;

final class DashboardController {

	/** The shell's own REST namespace. Distinct from any module namespace. */
	public const NAMESPACE = 'gather-grove/admin/v1';

	/** Panel cache lifetime, per contract §4.3. */
	private const PANEL_TTL = 60;

	private Registry $registry;

	public function __construct( Registry $registry ) {
		$this->registry = $registry;
	}

	/**
	 * Registers the dashboard feed route. Called from Bootstrap at rest_api_init.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/dashboard',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_dashboard' ],
				// Coarse gate: the viewer must hold the capability of at least one
				// registered module (logged in, for a module that names none).
				'permission_callback' => function (): bool {
					foreach ( $this->registry->all() as $module ) {
						$capability = (string) ( $module['capability'] ?? '' );
						if ( '' === $capability ? is_user_logged_in() : current_user_can( $capability ) ) {
							return true;
						}
					}
					return false;
				},
			]
		);
	}

	/**
	 * Visible to any logged-in user who can see at least one registered module.
	 * Per-module capability is re-checked when assembling panels, so this is the
	 * coarse gate; the fine gate is per card.
	 */
	public function check_permission(): bool {
		foreach ( $this->registry->all() as $module ) {
			if ( $this->user_can_see( $module ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Returns one panel per visible module that defines a dashboard_panel.
	 */
	public function get_dashboard(): \WP_REST_Response {
		$user_id = get_current_user_id();
		$panels  = [];

		foreach ( $this->registry->all() as $id => $module ) {
			if ( ! $this->user_can_see( $module ) ) {
				continue;
			}

			$callback = $module['dashboard_panel'] ?? null;
			if ( ! is_callable( $callback ) ) {
				continue;
			}

			$panels[] = $this->panel_for( (string) $id, $callback, $user_id );
		}

		return new \WP_REST_Response( [ 'panels' => $panels ], 200 );
	}

	/**
	 * Resolves a single module's panel, reading the 60s per-user transient
	 * first and recomputing on miss. The module id is stamped onto the payload
	 * so the frontend can key/sort cards without a second lookup.
	 *
	 * @param callable $callback The module's dashboard_panel callback.
	 * @return array<string, mixed>
	 */
	private function panel_for( string $id, callable $callback, int $user_id ): array {
		$key    = 'gather_grove_admin_dash_panel_' . $id . '_' . $user_id;
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$panel       = self::sanitize_panel( Contract::call_dashboard_panel( $id, $callback ) );
		$panel['id'] = $id;

		set_transient( $key, $panel, self::PANEL_TTL );

		return $panel;
	}

	/**
	 * Every href a panel carries goes through esc_url_raw() before it is
	 * cached or served: the widget script writes them straight into `href`
	 * attributes, and a module is trusted code but not a URL validator.
	 *
	 * @param array<string, mixed> $panel
	 * @return array<string, mixed>
	 */
	private static function sanitize_panel( array $panel ): array {
		if ( isset( $panel['metrics'] ) && is_array( $panel['metrics'] ) ) {
			foreach ( $panel['metrics'] as $i => $metric ) {
				if ( is_array( $metric ) && isset( $metric['href'] ) ) {
					$panel['metrics'][ $i ]['href'] = esc_url_raw( (string) $metric['href'] );
				}
			}
		}

		if ( isset( $panel['cta'] ) && is_array( $panel['cta'] ) && isset( $panel['cta']['href'] ) ) {
			$panel['cta']['href'] = esc_url_raw( (string) $panel['cta']['href'] );
		}

		return $panel;
	}

	/**
	 * Whether the current user satisfies a module's capability gate. A module
	 * with an empty capability is treated as visible to any logged-in user.
	 *
	 * @param array<string, mixed> $module
	 */
	private function user_can_see( array $module ): bool {
		$capability = (string) ( $module['capability'] ?? '' );
		if ( '' === $capability ) {
			return is_user_logged_in();
		}

		return current_user_can( $capability );
	}
}
