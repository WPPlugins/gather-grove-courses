<?php
/**
 * Admin Shell — bootstrap wiring (the host, owned by gather-grove-core).
 *
 * Owns the plugins_loaded lifecycle of the shell host:
 *   - priority 30 — Registry::add() listener that collects sibling module
 *     registrations (siblings fire gather_grove/register_module at
 *     plugins_loaded@20)
 *   - priority 31 — dispatches gather_grove/admin_shell_ready with the registry
 *
 * Plus the admin-surface wiring that reads the assembled registry: the unified
 * menu (admin_menu@9), the dashboard widget + its REST feed (PR2), the shell
 * page stylesheet, and the centralized settings-save endpoint.
 *
 * The host does NOT register any specific plugin's module — each consumer
 * (Booking, Forms, Companion, …) self-registers by firing
 * gather_grove/register_module from its own code at plugins_loaded@20.
 *
 * The assembled Registry is kept on a static so the page render callbacks
 * (DashboardShellPage / IntegrationsPage / SettingsPage), which run on a later
 * hook than boot()'s closures, can read the same instance.
 *
 * boot() wires the lifecycle directly so it can be driven in a test without a
 * full WordPress admin request.
 *
 * Contract reference: gather-grove-core/docs/admin-shell-contract.md §§7, 8, 13.
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Admin\Shell;

defined( 'ABSPATH' ) || exit;

final class Bootstrap {

	/** admin-post action for the unified Settings page's centralized save. */
	public const SAVE_SETTINGS_ACTION = 'gather_grove_shell_save_settings';

	/** The registry assembled this request. Shared with the page callbacks. */
	private static ?Registry $registry = null;

	/**
	 * Whether boot() has wired the shell host this request ({@see is_booted()}).
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Has the Admin Shell host booted this request?
	 *
	 * The canonical "is a shell host active" signal for consumers. Since core's
	 * bootstrap.php wires {@see boot()} at plugins_loaded priority 10
	 * (Contract::PRIORITY_HOST_BOOT) whenever the winning core copy loads, the
	 * shell host is always core and this is true by the time siblings register
	 * at priority 20.
	 *
	 * Consumers MUST detect the host with this, NOT `class_exists( Registry )`:
	 * the Registry class now ships in every plugin's vendored core copy, so its
	 * mere presence no longer means a host is active (admin-shell-contract.md §7).
	 * Returns false before boot() runs and after {@see reset()}.
	 */
	public static function is_booted(): bool {
		return self::$booted;
	}

	/**
	 * Reset the host state — drops the booted flag and the assembled registry.
	 *
	 * For tests (so a "host not booted" case is reproducible without process
	 * isolation, now that the Registry class is always autoloadable) and any
	 * deliberate re-boot. Not used on a normal request.
	 */
	public static function reset(): void {
		self::$booted   = false;
		self::$registry = null;
	}

	/**
	 * Wires the shell lifecycle on plugins_loaded.
	 *
	 * Safe to call at any point during or before plugins_loaded firing. In
	 * production core's bootstrap.php calls this at plugins_loaded priority 10
	 * (Contract::PRIORITY_HOST_BOOT), so sibling priority-20 registrations run
	 * in the same pass.
	 */
	public static function boot(): void {
		self::$booted   = true;
		$registry       = new Registry();
		self::$registry = $registry;

		// Sibling registrations land here. Priority 30 on the register_module
		// hook itself — siblings fire at plugins_loaded@20, which means the
		// registrations arrive before priority 30 of plugins_loaded.
		add_action(
			Contract::HOOK_REGISTER_MODULE,
			static function ( array $module ) use ( $registry ): void {
				$registry->add( $module );
			},
			Contract::PRIORITY_REGISTRATION_CLOSE
		);

		// Registration window closes; broadcast the assembled registry.
		add_action(
			'plugins_loaded',
			static function () use ( $registry ): void {
				do_action( Contract::HOOK_ADMIN_SHELL_READY, $registry );
			},
			Contract::PRIORITY_SHELL_READY
		);

		// The unified Gather Grove menu (PR3–5). Builds the parent + Dashboard /
		// Integrations / Settings + folded submenu modules — but only at 2+
		// registered modules (R1) and only for a viewer who can see one. A solo
		// Booking install shows no parent; Booking keeps its own top-level menu.
		add_action(
			'admin_menu',
			static function () use ( $registry ): void {
				Menu::build( $registry );
			},
			Contract::PRIORITY_ADMIN_MENU
		);

		// Centralized Settings save — modules that define save_settings_tab
		// POST their tab form here; SettingsPage dispatches by tab (nonce + cap
		// checked there). Always wired so a module's centralized save is ready.
		add_action(
			'admin_post_' . self::SAVE_SETTINGS_ACTION,
			static function () use ( $registry ): void {
				SettingsPage::handle_save( $registry );
			}
		);

		// Phase B (PR2) — the cross-plugin dashboard widget + its lazy REST feed.
		// All close over the same $registry the lifecycle assembles above; each
		// hook fires after plugins_loaded, so the registry is fully populated by
		// the time any of them runs.
		add_action(
			'rest_api_init',
			static function () use ( $registry ): void {
				( new Rest\DashboardController( $registry ) )->register_routes();
			},
			Contract::PRIORITY_REST_INIT
		);

		add_action(
			'wp_dashboard_setup',
			static function () use ( $registry ): void {
				DashboardWidget::register( $registry );
			},
			Contract::PRIORITY_DASHBOARD_SETUP
		);

		add_action(
			'admin_enqueue_scripts',
			static function ( $hook ) use ( $registry ): void {
				DashboardWidget::enqueue( (string) $hook, $registry );
				Menu::enqueue_assets( (string) $hook );
			}
		);

		// Shared admin chrome on shell-owned screens (0.22.0) — the shell's
		// three pages plus every folded module page get body.gg-admin, the
		// same convention each plugin applies to its own screens.
		add_filter( 'admin_body_class', [ Menu::class, 'add_body_class' ] );

		// Keep every Gather Grove top-level menu together in the sidebar,
		// whatever positions the plugins registered at (MenuOrder docblock).
		MenuOrder::register();
	}

	/**
	 * The registry assembled this request. Read by the shell page callbacks,
	 * which run later than boot()'s closures and so can't capture the local.
	 *
	 * Defensive lazy-init: returns an empty Registry if boot() somehow never
	 * ran, so a stray page hit can't fatal.
	 */
	public static function registry(): Registry {
		if ( null === self::$registry ) {
			self::$registry = new Registry();
		}

		return self::$registry;
	}

}
