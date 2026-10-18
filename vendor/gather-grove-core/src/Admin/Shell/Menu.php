<?php
/**
 * Admin Shell — the unified "Gather Grove" menu builder (Phase B PR3–5).
 *
 * Builds the adaptive-hybrid menu defined by the contract's §13 policy:
 *
 *   - **R1** — the `Gather Grove` parent menu appears only at **2+ registered
 *     plugin modules**. A solo install (Booking alone) shows no parent and keeps
 *     the plugin's own top-level menu. Gated on `Registry::plugins()`, so a
 *     core-owned `settings` tab (Brand) never counts (0.64.0, ADR 0016 §7).
 *     With no parent, the Settings page moves to Settings → Gather Grove while
 *     any `settings` tab is registered, so a core tab is reachable everywhere.
 *   - **R2** — `top_level` modules (Booking, Forms) keep their OWN top-level WP
 *     menu and are skipped here; only `submenu` modules fold under the parent.
 *   - **R3** — Dashboard / Integrations / Settings are unified surfaces every
 *     registered module contributes to regardless of placement (those pages
 *     read the registry directly; this builder just creates the page slots).
 *
 * On top of R1 the builder also gates per-viewer: if the current user can see
 * no registered module, the parent is not created at all. admin_menu fires
 * per-request with the current user resolved, so per-user gating at registration
 * time IS the security boundary — WP blocks access to pages it never registered.
 *
 * Test seam: `build()` takes the WP registrar functions + a capability checker
 * as injectable callables, so unit tests drive it with recorders instead of
 * touching WP globals. The same pattern the previous `render_modules()` used.
 *
 * Contract reference: admin-shell-contract.md §8 (menu children) + §13 (policy).
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Admin\Shell;

use GatherGrove\Core\Core;

defined( 'ABSPATH' ) || exit;

final class Menu {

	/** The shell's own top-level menu slug + the Dashboard landing page. */
	public const PARENT_SLUG = 'gather-grove';

	/** Integrations sub-page slug. */
	public const SLUG_INTEGRATIONS = 'gather-grove-integrations';

	/** Settings sub-page slug. */
	public const SLUG_SETTINGS = 'gather-grove-settings';

	/**
	 * Minimum registered-module count for the parent menu to appear (R1).
	 */
	public const MIN_MODULES = 2;

	/** Filter: where the Settings page lives when there is no parent menu. */
	public const FILTER_FALLBACK_PARENT = 'gather_grove/admin_shell/settings_fallback_parent';

	/**
	 * Builds the unified Gather Grove menu from the assembled registry.
	 *
	 * No-ops (creates nothing) when either gate fails:
	 *   - fewer than {@see MIN_MODULES} modules registered (R1), or
	 *   - the current viewer can see none of them.
	 *
	 * @param Registry      $registry         The assembled shell registry.
	 * @param callable|null $add_menu_page    Override for `add_menu_page`.
	 * @param callable|null $add_submenu_page Override for `add_submenu_page`.
	 * @param callable|null $can              Capability checker `fn(string):bool`;
	 *                                        defaults to `current_user_can`.
	 */
	public static function build(
		Registry $registry,
		?callable $add_menu_page = null,
		?callable $add_submenu_page = null,
		?callable $can = null
	): void {
		$modules = $registry->all();

		$can           = $can ?? '\\current_user_can';
		$add_menu      = $add_menu_page ?? '\\add_menu_page';
		$add_submenu   = $add_submenu_page ?? '\\add_submenu_page';

		// R1 + the per-viewer gate (see renders_parent()).
		if ( ! self::renders_parent( $registry, $can ) ) {
			self::add_settings_fallback( $registry, $add_submenu, $can );
			return;
		}

		$attention = self::attention_count( $registry, $can );

		// The parent. Capability is 'read' — the viewer already cleared the
		// visible-module gate above, and each sub-page re-gates on its own cap.
		$add_menu(
			__( 'Gather Grove', 'gather-grove-core' ),
			self::with_count( __( 'Gather Grove', 'gather-grove-core' ), $attention ),
			'read',
			self::PARENT_SLUG,
			[ DashboardShellPage::class, 'render' ],
			self::menu_icon(),
			3
		);

		// Dashboard — replaces the auto-created first child (same slug as parent).
		$add_submenu(
			self::PARENT_SLUG,
			__( 'Dashboard', 'gather-grove-core' ),
			__( 'Dashboard', 'gather-grove-core' ),
			'read',
			self::PARENT_SLUG,
			[ DashboardShellPage::class, 'render' ]
		);

		// Reports (0.76.0, ADR 0018 point 5) — right after Dashboard, and only
		// when a module declares report_sections and the viewer may open it.
		\GatherGrove\Core\Reports\Hub::add_to_parent( $registry, $add_submenu, $can );

		// Team (team-and-roles spec T1+T2, 0.77.0) — core chrome, never a
		// registered module (§10 Q1). Only when a sibling declares roles; its
		// own capability, gg_manage_team.
		if ( [] !== \GatherGrove\Core\Admin\Team\RoleRegistry::assignable() && $can( \GatherGrove\Core\Admin\Team\Capability::CAP ) ) {
			$add_submenu(
				self::PARENT_SLUG,
				__( 'Team', 'gather-grove-core' ),
				__( 'Team', 'gather-grove-core' ),
				\GatherGrove\Core\Admin\Team\Capability::CAP,
				\GatherGrove\Core\Admin\Team\Page::SLUG,
				[ \GatherGrove\Core\Admin\Team\Page::class, 'render' ]
			);
		}

		// Integrations — one tile per registered module (§8 item 4).
		$add_submenu(
			self::PARENT_SLUG,
			__( 'Integrations', 'gather-grove-core' ),
			__( 'Integrations', 'gather-grove-core' ),
			'read',
			self::SLUG_INTEGRATIONS,
			[ IntegrationsPage::class, 'render' ]
		);

		// Folded `submenu`-placement modules (§8 item 5; R2). `top_level`
		// modules keep their own menu and are skipped. Filter by the viewer's
		// per-module capability and pass that cap to WP as a second layer.
		// Ordered by the module's `order` weight (default 50) so e.g. an Account
		// page (order 90) sits at the bottom of the group rather than wherever it
		// happened to register; PHP's stable sort keeps registration order for
		// equal weights.
		$folded = [];
		foreach ( $modules as $module ) {
			if ( ( $module['placement'] ?? '' ) !== Contract::PLACEMENT_SUBMENU ) {
				continue;
			}

			$capability = (string) ( $module['capability'] ?? 'manage_options' );
			if ( ! $can( $capability ) ) {
				continue;
			}

			$folded[] = $module;
		}

		usort(
			$folded,
			static fn( array $a, array $b ): int =>
				( (int) ( $a['order'] ?? Contract::DEFAULT_ORDER ) ) <=> ( (int) ( $b['order'] ?? Contract::DEFAULT_ORDER ) )
		);

		foreach ( $folded as $module ) {
			$add_submenu(
				self::PARENT_SLUG,
				Contract::resolve( $module['label'] ?? '' ),
				Contract::resolve( $module['label'] ?? '' ),
				(string) ( $module['capability'] ?? 'manage_options' ),
				self::menu_slug_for( (string) $module['id'] ),
				$module['menu_callback']
			);
		}

		// Settings — tabbed page, one tab per module with a settings_tab (§8 item 6).
		$add_submenu(
			self::PARENT_SLUG,
			__( 'Settings', 'gather-grove-core' ),
			self::with_count( __( 'Settings', 'gather-grove-core' ), $attention ),
			'read',
			self::SLUG_SETTINGS,
			[ SettingsPage::class, 'render' ]
		);
	}

	/**
	 * Whether {@see build()} creates the `Gather Grove` parent for this viewer.
	 *
	 * Both gates in one place so a page that wants to live UNDER the parent
	 * (core's Wording screen, 0.63.0) can ask the same question the builder
	 * does and fall back somewhere sensible when the answer is no:
	 *   - R1: at least {@see MIN_MODULES} registered modules, and
	 *   - the viewer can see at least one of them.
	 *
	 * @param Registry      $registry The assembled shell registry.
	 * @param callable|null $can      Capability checker; defaults to `current_user_can`.
	 */
	public static function renders_parent( Registry $registry, ?callable $can = null ): bool {
		if ( count( $registry->plugins() ) < self::MIN_MODULES ) {
			return false;
		}

		return self::viewer_has_visible_module( $registry, $can ?? '\\current_user_can' );
	}

	/**
	 * With no parent menu, puts the Settings page under WordPress's Settings
	 * menu (same slug, so `admin.php?page=gather-grove-settings&tab=<id>` works
	 * on every site), but only when a core `settings` tab the viewer can see is
	 * registered. A plugin's own tab never needs this: the plugin keeps its
	 * own menu. The Notion Sync solo-install fix, generalised.
	 *
	 * @param callable $add_submenu The `add_submenu_page` registrar.
	 * @param callable $can         Capability checker.
	 * @return string The parent slug used, or '' when nothing was added.
	 */
	private static function add_settings_fallback( Registry $registry, callable $add_submenu, callable $can ): string {
		$visible = false;
		foreach ( $registry->all() as $module ) {
			if ( Contract::PLACEMENT_SETTINGS === ( $module['placement'] ?? '' ) && $can( (string) $module['capability'] ) ) {
				$visible = true;
				break;
			}
		}
		if ( ! $visible ) {
			return '';
		}

		/**
		 * Where the Gather Grove Settings page lives when there is no Gather
		 * Grove parent menu (a single-plugin install).
		 *
		 * @param string $parent Parent menu slug. Default 'options-general.php'.
		 */
		$parent = (string) apply_filters( self::FILTER_FALLBACK_PARENT, 'options-general.php' );

		$add_submenu(
			$parent,
			__( 'Gather Grove', 'gather-grove-core' ),
			self::with_count( __( 'Gather Grove', 'gather-grove-core' ), self::attention_count( $registry, $can ) ),
			'read',
			self::SLUG_SETTINGS,
			array( SettingsPage::class, 'render' )
		);

		return $parent;
	}

	/**
	 * Problems the viewer should see, summed over the modules they can open.
	 *
	 * 🔑 A module reports through its optional `attention` callable (an int).
	 * Email delivery is the first: a studio whose mail has quietly stopped is
	 * not on the Settings page, so the count has to reach the menu they do
	 * see — the same bubble WordPress puts on Plugins and Updates (§3.3).
	 *
	 * ⚠ A module the viewer cannot open never contributes: a bubble that
	 * leads to a page they are refused would be worse than none.
	 */
	public static function attention_count( Registry $registry, ?callable $can = null ): int {
		$can   = $can ?? '\\current_user_can';
		$total = 0;

		foreach ( $registry->all() as $module ) {
			$attention = $module['attention'] ?? null;

			if ( ! is_callable( $attention ) || ! $can( (string) ( $module['capability'] ?? 'manage_options' ) ) ) {
				continue;
			}

			$total += max( 0, (int) $attention() );
		}

		return $total;
	}

	/**
	 * A menu label with WordPress's count bubble, or the label alone at zero.
	 */
	public static function with_count( string $label, int $count ): string {
		if ( $count <= 0 ) {
			return $label;
		}

		return sprintf(
			'%1$s <span class="awaiting-mod count-%2$d"><span class="pending-count">%2$d</span></span>',
			$label,
			$count
		);
	}

	/**
	 * Enqueues the standalone shell stylesheet on the shell's own admin pages.
	 *
	 * The shell pages live under the `gather-grove` slug, which does NOT match
	 * the `gg-` gate Admin::enqueue_assets() uses — so the plugin's token sheet
	 * never loads here. The self-contained `gather-grove-admin-shell.css`
	 * (already used by the dashboard widget on index.php) carries these pages.
	 *
	 * Called on admin_enqueue_scripts from Bootstrap.
	 */
	public static function enqueue_assets( string $hook ): void {
		if ( false === strpos( $hook, self::PARENT_SLUG ) ) {
			return;
		}

		// The canonical token sheet + shared admin chrome (0.22.0). Until now
		// the shell pages carried only the self-contained shell CSS, whose
		// var(--gg-color-primary*) references resolved solely when a studio
		// had set a brand — on a fresh install the shell ignored the Grove
		// defaults every sibling screen showed, and it never tracked accent /
		// background / text tokens at all. Loading tokens.css gives every
		// var() a real value; admin-chrome.css re-themes the WP-blue chrome
		// the same way sibling plugins do (scoped to body.gg-admin, which
		// add_body_class() now sets on shell-owned screens).
		wp_enqueue_style(
			'gg-tokens',
			Core::asset_url( 'tokens/tokens.css' ),
			[],
			Core::VERSION
		);
		wp_enqueue_style(
			'gg-admin-chrome',
			Core::asset_url( 'assets/css/components/admin-chrome.css' ),
			[ 'gg-tokens' ],
			Core::VERSION
		);

		wp_enqueue_style(
			'gg-admin-shell',
			Core::asset_url( 'assets/admin/css/gather-grove-admin-shell.css' ),
			[ 'gg-tokens' ],
			Core::VERSION
		);

		// Studio brand cascade, ADMIN-SAFE variant.
		//
		// 🚨 This used to call `inline_css()` — the studio's FRONT-END palette —
		// which put `--gg-color-text` / `--gg-color-surface` at `:root` inside
		// wp-admin. On a light brand that was invisible; on the suite's first
		// DARK brand it painted cream text on WP's #f0f0f1 chrome (1.01:1) and
		// every secondary button dark-on-dark (2.30:1). wp-admin chrome is
		// permanently light and is not the studio's to re-theme, so the substrate
		// tokens must not cross this boundary at all.
		//
		// `admin_css()` drops them and contrast-clamps the identity hues that DO
		// cross, so the shell is legible for any brand a studio can pick. It is
		// unconditional — an unbranded studio still needs the guarded accent
		// layer, which is what makes the admin correct out of the box.
		wp_add_inline_style(
			'gg-admin-shell',
			wp_strip_all_tags( ( new \GatherGrove\Core\Brand\StyleBridge() )->admin_css() )
		);
	}

	/**
	 * Adds the `gg-admin` body class on shell-owned screens (0.22.0).
	 *
	 * Covers the shell's own three pages (`toplevel_page_gather-grove`,
	 * `gather-grove_page_gather-grove-integrations`, `…-settings`) AND every
	 * folded module page (`gather-grove_page_gg-<module>`, e.g. Companion's
	 * app panel) — the folded pages previously had no body class because the
	 * owning plugin's own filter matched its standalone slugs, not the
	 * shell-hosted hook. Scoped by prefix, not substring, so sibling
	 * top-levels like `gather-grove-courses` (which add the class
	 * themselves) are not double-handled. Convention:
	 * ecosystem-conventions.md §7; wired from Bootstrap::boot().
	 */
	public static function add_body_class( string $classes ): string {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = $screen ? (string) $screen->id : '';

		// The Settings page's single-plugin fallback ends in the same slug
		// under any parent (`settings_page_gather-grove-settings`).
		$owns = 'toplevel_page_' . self::PARENT_SLUG === $id
			|| 0 === strncmp( $id, self::PARENT_SLUG . '_page_', strlen( self::PARENT_SLUG . '_page_' ) )
			|| str_ends_with( $id, '_page_' . self::SLUG_SETTINGS );

		if ( $owns && false === strpos( ' ' . $classes . ' ', ' gg-admin ' ) ) {
			$classes .= ' gg-admin';
		}

		return $classes;
	}

	/**
	 * Computes the WP `menu_slug` for a folded module by its id.
	 *
	 * Prefixed `gg-` so collisions with other plugins remain unlikely, and
	 * stable across registrations so deep links via `admin.php?page=gg-…`
	 * stay valid.
	 */
	public static function menu_slug_for( string $module_id ): string {
		return 'gg-' . $module_id;
	}

	/**
	 * Whether the current user can see at least one registered module. Mirrors
	 * the dashboard-widget + REST coarse gates so every shell surface agrees on
	 * visibility. A module with an empty capability is visible to any logged-in
	 * user.
	 *
	 * @param callable $can Capability checker `fn(string):bool`.
	 */
	private static function viewer_has_visible_module( Registry $registry, callable $can ): bool {
		foreach ( $registry->all() as $module ) {
			$capability = (string) ( $module['capability'] ?? '' );

			if ( '' === $capability ? is_user_logged_in() : $can( $capability ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The Gather Grove suite menu icon as a base64 SVG data URI (rule 70).
	 *
	 * A triple-leaf mandala — three of the studio's existing leaf-drop brand mark
	 * in 120° radial symmetry around a center seed. It echoes the gathergrove.io
	 * single leaf-drop (so the plugin reads as the same brand) while the trio
	 * signals the gathered *suite*: one drop = one product, three gathered = the
	 * grove. Deliberately DISTINCT from Booking's calendar icon so the parent
	 * reads as the brand, not a function. Fills are `#000` so WP's admin CSS mask
	 * recolors them to the active color scheme.
	 */
	private static function menu_icon(): string {
		$leaf = 'M10 8.2 C 7.8 6.5 7.8 3.1 10 1.5 C 12.2 3.1 12.2 6.5 10 8.2 Z';
		$svg  = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20">'
			. '<path d="' . $leaf . '" fill="#000"/>'
			. '<path transform="rotate(120 10 10)" d="' . $leaf . '" fill="#000"/>'
			. '<path transform="rotate(240 10 10)" d="' . $leaf . '" fill="#000"/>'
			. '<circle cx="10" cy="10" r="1.15" fill="#000"/>'
			. '</svg>';

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		return 'data:image/svg+xml;base64,' . base64_encode( $svg );
	}
}
