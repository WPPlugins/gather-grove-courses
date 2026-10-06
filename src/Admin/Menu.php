<?php
/**
 * Admin menu registration.
 *
 * @package GatherGrove\Courses\Admin
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Admin;

use GatherGrove\Core\Brand\StyleBridge;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the "Gather Grove Courses" top-level menu and its submenus, and owns
 * the always-on asset / body-class hooks.
 *
 * Courses is a `top_level` module (admin-shell-contract.md §6, §13.4): it keeps
 * its own top-level menu whether or not the Admin Shell is present, because the
 * shell's menu builder deliberately skips top-level modules. This class is the
 * shared menu builder both admin bootstraps drive.
 */
final class Menu {

	public const SLUG_TOP      = 'gather-grove-courses';
	public const SLUG_ALL      = 'gather-grove-courses';
	public const SLUG_SETTINGS = 'gather-grove-courses-settings';
	public const SLUG_IMPORT   = 'gather-grove-courses-import';
	public const SLUG_MEMBERS  = 'gather-grove-courses-members';

	public const HANDLE_TOKENS = 'gather-grove-courses-tokens';
	public const HANDLE_ADMIN  = 'gather-grove-courses-admin';

	/**
	 * @param CourseBuilderPage     $builder_page  The course builder.
	 * @param SettingsPage          $settings_page Settings.
	 * @param ImportPage            $import_page   LearnDash import.
	 * @param StyleBridge           $style_bridge  Brand tokens.
	 */
	public function __construct(
		private readonly CourseBuilderPage $builder_page,
		private readonly SettingsPage $settings_page,
		private readonly ImportPage $import_page,
		private readonly StyleBridge $style_bridge,
	) {}

	/**
	 * Hook the top-level menu build. Driven by whichever bootstrap owns the menu
	 * this request — StandaloneBootstrap when the shell is absent,
	 * ModularBootstrap when it's present (Courses keeps its own menu either way).
	 */
	public function register_menu_hook(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
	}

	/**
	 * Hook the asset + body-class wiring. These run on every admin request
	 * regardless of shell presence — Courses' pages render under its own
	 * top-level menu either way, so they always need the GG chrome.
	 */
	public function register_asset_hooks(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_shell_assets' ) );
		add_filter( 'admin_body_class', array( $this, 'filter_admin_body_class' ) );
	}

	/**
	 * Appends the generic `gg-admin` body class on Gather Grove Courses admin
	 * screens so the shared WP-chrome theming sweep (admin-chrome.css, vendored
	 * from core per ecosystem-conventions §7) scopes to GG pages only.
	 *
	 * @param string $classes Space-separated body classes assembled by WP.
	 */
	public function filter_admin_body_class( string $classes ): string {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return $classes;
		}

		$id = (string) ( $screen->id ?? '' );
		if ( false !== strpos( $id, self::SLUG_TOP )
			|| false !== strpos( $id, \GatherGrove\Courses\PostTypes\CoursePostType::POST_TYPE ) ) {
			return trim( $classes . ' gg-admin' );
		}

		return $classes;
	}

	/**
	 * Core's component layer — one registered handle per file core ships in
	 * `assets/css/components/`.
	 *
	 * 🚨 **Registered handles, not copied files.** Courses used to keep its
	 * own mirror of these five under `assets/css/components/` and enqueue
	 * that. The copies drift silently: at the 0.53.0 re-vendor four were
	 * still byte-identical and `admin-chrome.css` was 232 diff lines stale,
	 * so these screens were styled by a substrate the shipped core had
	 * already replaced with the `--gg-admin-*` layer. A handle resolves
	 * through `Core::asset_url()` to whichever copy of core won arbitration,
	 * the browser fetches the sheets in parallel, and a missing one is a 404
	 * in the network panel rather than a file nobody noticed was old.
	 *
	 * {@see \GatherGrove\Courses\Tests\Unit\AdminComponentParityTest}
	 * asserts this list against the directory core actually ships, so a
	 * component core adds arrives as a red test rather than as a screen that
	 * quietly does not use it.
	 *
	 * @var array<string, string>
	 */
	public const COMPONENTS = array(
		'gg-component-admin-chrome' => 'admin-chrome.css',
		'gg-component-badges'       => 'badges.css',
		'gg-component-banners'      => 'banners.css',
		'gg-component-cards'        => 'cards.css',
		'gg-component-empty-state'  => 'empty-state.css',
		'gg-component-swatches'     => 'swatches.css',
	);

	/**
	 * The component handles that actually registered, for a stylesheet to
	 * depend on. Empty when core is absent, which is a survivable state.
	 *
	 * @return array<int, string>
	 */
	public static function component_handles(): array {
		return array_values(
			array_filter(
				array_keys( self::COMPONENTS ),
				static fn ( string $handle ): bool => wp_style_is( $handle, 'registered' )
			)
		);
	}

	/**
	 * Load tokens + the admin-safe studio palette + core's component layer on
	 * every Gather Grove Courses admin page (the four-tier cascade,
	 * ecosystem-conventions §7).
	 *
	 * @param string $hook_suffix The current admin page's hook suffix.
	 */
	public function enqueue_shell_assets( string $hook_suffix ): void {
		// Every submenu slug starts with SLUG_TOP, so this one test covers the
		
		// or SLUG_GRADING here: the free build strips both constants, and
		// naming them fatals every admin page of that build.
		$is_gg_page = false !== strpos( $hook_suffix, self::SLUG_TOP );

		// ⚠ The course editor too. `filter_admin_body_class()` has always put
		// `gg-admin` on this screen — the course settings meta box lives here —
		// but the assets that class scopes were never enqueued for it, so the
		// meta box was the one Courses surface getting the body class and none
		// of the CSS. Its own hook suffix is `post.php` / `post-new.php`, which
		// matches no slug above, so it has to be asked for by screen.
		if ( ! $is_gg_page && function_exists( 'get_current_screen' ) ) {
			$screen     = get_current_screen();
			$is_gg_page = null !== $screen
				&& \GatherGrove\Courses\PostTypes\CoursePostType::POST_TYPE === (string) ( $screen->post_type ?? '' );
		}

		if ( ! $is_gg_page ) {
			return;
		}

		$plugin_root  = dirname( __DIR__, 2 );
		$plugin_entry = $plugin_root . '/gather-grove-courses.php';
		$tokens_file  = $plugin_root . '/assets/css/tokens/tokens.css';

		if ( ! is_readable( $tokens_file ) ) {
			return;
		}

		// Tier 3 of the cascade — canonical GG defaults at :root.
		wp_enqueue_style(
			self::HANDLE_TOKENS,
			plugins_url( 'assets/css/tokens/tokens.css', $plugin_entry ),
			array(),
			(string) filemtime( $tokens_file )
		);

		// 🚨 Tier 1 — the ADMIN palette, not the front-end one.
		//
		// This used to inline `StyleBridge::inline_css()`: the resolved
		// FRONT-END brand, which describes the studio's own pages. wp-admin's
		// ground is WordPress's and permanently light, so on a dark-brand
		// studio (`--gg-color-text: #F2F1ED` at :root) every heading on these
		// screens measured about 1:1 against #f0f0f0 — cream on cream.
		// Communities 1.60.0 and Companion 0.14.0 shipped this same fix;
		// `admin_css()` (core 0.47.0) drops the substrate tokens outright and
		// contrast-clamps only the identity hues that may cross, at
		// `body.wp-admin` so it wins the cascade rather than sitting in it.
		$admin_overrides = $this->style_bridge->admin_css();
		if ( '' !== $admin_overrides ) {
			wp_add_inline_style( self::HANDLE_TOKENS, wp_strip_all_tags( $admin_overrides ) );
		}

		// Core's shared components, each depending on the tokens it reads.
		if ( class_exists( '\\GatherGrove\\Core\\Core' ) ) {
			foreach ( self::COMPONENTS as $handle => $file ) {
				if ( ! wp_style_is( $handle, 'registered' ) ) {
					wp_register_style(
						$handle,
						\GatherGrove\Core\Core::asset_url( 'assets/css/components/' . $file ),
						array( self::HANDLE_TOKENS ),
						\GatherGrove\Core\Core::VERSION
					);
				}

				wp_enqueue_style( $handle );
			}
		}

		// The plugin's own admin sheet, built on the primitives above — so it
		// must load after them, hence naming them as dependencies.
		$admin_css = $plugin_root . '/assets/css/admin/admin.css';
		if ( is_readable( $admin_css ) ) {
			wp_enqueue_style(
				self::HANDLE_ADMIN,
				plugins_url( 'assets/css/admin/admin.css', $plugin_entry ),
				array_merge( array( self::HANDLE_TOKENS ), self::component_handles() ),
				(string) filemtime( $admin_css )
			);
		}
	}

	public function register_menu(): void {
		add_menu_page(
			__( 'Gather Grove Courses', 'gather-grove-courses' ),
			__( 'Gather Grove Courses', 'gather-grove-courses' ),
			'gg_manage_courses',
			self::SLUG_TOP,
			array( $this->builder_page, 'render' ),
			'dashicons-welcome-learn-more',
			31
		);

		add_submenu_page(
			self::SLUG_TOP,
			__( 'All Courses', 'gather-grove-courses' ),
			__( 'All Courses', 'gather-grove-courses' ),
			'gg_manage_courses',
			self::SLUG_ALL,
			array( $this->builder_page, 'render' )
		);

		// Course members, for anyone who may manage enrollments: a course list
		// that opens each course's Members panel and nothing else. Staff also
		// have that panel in the builder; this is the quick way to it. For a
		// role holding `gg_manage_enrollments` without `gg_manage_courses` it
		// is the only way in — the menu above and the builder both need the
		// courses capability — and WordPress then points the top-level item
		// here, because it is the first submenu they can open. Staff keep
		// "All Courses" as the top-level target: it is registered first.
		add_submenu_page(
			self::SLUG_TOP,
			__( 'Course members', 'gather-grove-courses' ),
			__( 'Members', 'gather-grove-courses' ),
			'gg_manage_enrollments',
			self::SLUG_MEMBERS,
			array( $this->builder_page, 'render_members_page' )
		);

		

		add_submenu_page(
			self::SLUG_TOP,
			__( 'Import from LearnDash', 'gather-grove-courses' ),
			__( 'Import', 'gather-grove-courses' ),
			'gg_manage_courses',
			self::SLUG_IMPORT,
			array( $this->import_page, 'render_page' )
		);

		add_submenu_page(
			self::SLUG_TOP,
			__( 'Settings', 'gather-grove-courses' ),
			__( 'Settings', 'gather-grove-courses' ),
			'gg_manage_courses',
			self::SLUG_SETTINGS,
			array( $this->settings_page, 'render_page' )
		);
	}
}
