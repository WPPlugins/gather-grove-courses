<?php
/**
 * Admin Shell — the Gather Grove → Integrations page.
 *
 * Phase B (PR4). One tile per registered Gather Grove module — the
 * discovery/status surface for the suite (§13.3: the folded plugins live here,
 * not buried in the sidebar). Each tile shows the module's label, description,
 * version, and an Active status, plus a Settings link when the module
 * contributes a settings tab.
 *
 * Scope for v1.1.83: installed + registered modules only. The "available but
 * not installed" cross-sell catalog (a hardcoded GG suite list) is deferred.
 *
 * Contract reference: admin-shell-contract.md §8 item 4 + §13.3.
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Admin\Shell;

defined( 'ABSPATH' ) || exit;

final class IntegrationsPage {

	/**
	 * Renders the Integrations page: a grid of registered-module tiles.
	 */
	public static function render(): void {
		$registry = Bootstrap::registry();
		$modules  = $registry->plugins(); // Core-owned settings tabs aren't plugins.

		echo '<div class="wrap gg-shell-page gg-shell-integrations">';
		printf( '<h1>%s</h1>', esc_html__( 'Integrations', 'gather-grove-core' ) );
		printf(
			'<p class="gg-shell-page__intro">%s</p>',
			esc_html__( 'Gather Grove plugins active on this site.', 'gather-grove-core' )
		);

		echo '<div class="gg-shell-grid gg-shell-grid--tiles">';
		foreach ( $modules as $module ) {
			self::render_tile( $module );
		}
		echo '</div>';

		echo '</div>';
	}

	/**
	 * Renders one module tile.
	 *
	 * @param array<string, mixed> $module
	 */
	private static function render_tile( array $module ): void {
		$id          = (string) ( $module['id'] ?? '' );
		$label       = Contract::resolve( $module['label'] ?? $id );
		$description = Contract::resolve( $module['description'] ?? '' );
		$version     = (string) ( $module['version'] ?? '' );

		echo '<div class="gg-shell-card gg-shell-tile">';

		echo '<div class="gg-shell-tile__head">';
		printf( '<h2 class="gg-shell-card__title">%s</h2>', esc_html( $label ) );
		printf(
			'<span class="gg-shell-tile__status gg-shell-tile__status--active">%s</span>',
			esc_html__( 'Active', 'gather-grove-core' )
		);
		echo '</div>';

		if ( '' !== $description ) {
			printf( '<p class="gg-shell-tile__desc">%s</p>', esc_html( $description ) );
		}

		echo '<p class="gg-shell-tile__meta">';
		if ( '' !== $version ) {
			printf(
				/* translators: %s: plugin version number. */
				esc_html__( 'Version %s', 'gather-grove-core' ),
				esc_html( $version )
			);
		}
		echo '</p>';

		if ( is_callable( $module['settings_tab'] ?? null ) ) {
			printf(
				'<a class="button gg-shell-tile__action" href="%s">%s</a>',
				esc_url( add_query_arg(
					[ 'page' => Menu::SLUG_SETTINGS, 'tab' => $id ],
					admin_url( 'admin.php' )
				) ),
				esc_html__( 'Settings', 'gather-grove-core' )
			);
		}

		echo '</div>';
	}
}
