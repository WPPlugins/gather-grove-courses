<?php
/**
 * Admin Shell — the unified Gather Grove → Settings page.
 *
 * Phase B (PR3). A tabbed page with one tab per registered module that exposes
 * a `settings_tab` callback, filtered to the tabs the current viewer can see
 * (per-module capability, R3). The shell owns tab navigation; each module
 * outputs its own tab body.
 *
 * Centralized save: a module's tab form POSTs to admin-post.php with the
 * shell's {@see Bootstrap::SAVE_SETTINGS_ACTION} action, a `tab` field, and a
 * nonce from `settings_nonce_action()`. {@see handle_save()} verifies the nonce
 * + the module's capability, then dispatches to that module's
 * `save_settings_tab` callback. Modules that own a full settings screen of their
 * own (Booking) just link out from their tab and never POST here.
 *
 * Contract reference: admin-shell-contract.md §4.2 + §8 item 6.
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Admin\Shell;

defined( 'ABSPATH' ) || exit;

final class SettingsPage {

	/**
	 * Renders the unified Settings page: tab nav + the active module's body.
	 */
	public static function render(): void {
		$registry = Bootstrap::registry();
		$tabs     = self::visible_tabs( $registry );

		echo '<div class="wrap gg-shell-page gg-shell-settings">';
		printf( '<h1>%s</h1>', esc_html__( 'Gather Grove Settings', 'gather-grove-core' ) );

		if ( empty( $tabs ) ) {
			printf(
				'<p class="gg-shell-empty">%s</p>',
				esc_html__( 'No plugin settings are available to you yet.', 'gather-grove-core' )
			);
			echo '</div>';
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab selection.
		$requested = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		$active    = isset( $tabs[ $requested ] ) ? $requested : (string) array_key_first( $tabs );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- post-save redirect flag only.
		if ( isset( $_GET['updated'] ) ) {
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html__( 'Settings saved.', 'gather-grove-core' )
			);
		}

		echo '<nav class="nav-tab-wrapper gg-shell-tabs">';
		foreach ( $tabs as $id => $module ) {
			printf(
				'<a href="%s" class="nav-tab%s">%s</a>',
				esc_url( add_query_arg(
					[ 'page' => Menu::SLUG_SETTINGS, 'tab' => $id ],
					admin_url( 'admin.php' )
				) ),
				$id === $active ? ' nav-tab-active' : '',
				wp_kses(
					Menu::with_count(
						esc_html( Contract::resolve( $module['label'] ?? $id ) ),
						is_callable( $module['attention'] ?? null ) ? (int) call_user_func( $module['attention'] ) : 0
					),
					array( 'span' => array( 'class' => true ) )
				)
			);
		}
		echo '</nav>';

		echo '<div class="gg-shell-settings__body">';
		$callback = $tabs[ $active ]['settings_tab'] ?? null;
		if ( is_callable( $callback ) ) {
			call_user_func( $callback );
		}
		echo '</div>';

		echo '</div>';
	}

	/**
	 * The nonce action a module's centralized-save form must use for a tab.
	 * Bound to the module id so a stale nonce can't cross-save another module.
	 */
	public static function settings_nonce_action( string $module_id ): string {
		return 'gather_grove_shell_settings_' . $module_id;
	}

	/**
	 * Centralized save dispatcher (admin-post handler).
	 *
	 * Resolves the POSTed `tab` to a registered module, verifies the per-module
	 * nonce + capability, dispatches to its `save_settings_tab`, then redirects
	 * back to the tab with a success flag. Bails via wp_die() on any failure so
	 * a bad POST never silently no-ops.
	 */
	public static function handle_save( Registry $registry ): void {
		$tab    = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : '';
		$module = '' !== $tab ? $registry->get( $tab ) : null;

		if ( null === $module ) {
			wp_die( esc_html__( 'Unknown settings tab.', 'gather-grove-core' ), '', [ 'response' => 400 ] );
		}

		check_admin_referer( self::settings_nonce_action( $tab ) );

		$capability = (string) ( $module['capability'] ?? 'manage_options' );
		if ( ! current_user_can( $capability ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'gather-grove-core' ), '', [ 'response' => 403 ] );
		}

		$callback = $module['save_settings_tab'] ?? null;
		if ( is_callable( $callback ) ) {
			call_user_func( $callback );
		}

		wp_safe_redirect( add_query_arg(
			[ 'page' => Menu::SLUG_SETTINGS, 'tab' => $tab, 'updated' => '1' ],
			admin_url( 'admin.php' )
		) );
		exit;
	}

	/**
	 * Registered modules the viewer can see that expose a settings_tab, keyed
	 * by id, ordered by `order` (0.64.0: core's Brand tab, order 10, leads);
	 * equal weights keep registration order.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function visible_tabs( Registry $registry ): array {
		$tabs = [];

		foreach ( $registry->all() as $id => $module ) {
			if ( ! is_callable( $module['settings_tab'] ?? null ) ) {
				continue;
			}

			$capability = (string) ( $module['capability'] ?? '' );
			$visible    = '' === $capability ? is_user_logged_in() : current_user_can( $capability );
			if ( $visible ) {
				$tabs[ (string) $id ] = $module;
			}
		}

		uasort(
			$tabs,
			static fn( array $a, array $b ): int =>
				( (int) ( $a['order'] ?? Contract::DEFAULT_ORDER ) ) <=> ( (int) ( $b['order'] ?? Contract::DEFAULT_ORDER ) )
		);

		return $tabs;
	}
}
