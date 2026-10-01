<?php
/**
 * Modular admin bootstrap — lights up when the Admin Shell is present.
 *
 * When Gather Grove's Admin Shell Registry is present, Courses registers itself
 * into the unified admin via the `gather_grove/register_module` action at
 * plugins_loaded priority 20 (admin-shell-contract.md §2, §7).
 *
 * Courses is a `top_level` module (§13.4): it KEEPS its own top-level menu under
 * the shell, because the shell's menu builder deliberately skips top-level
 * modules. So this bootstrap (1) builds Courses' own menu via the shared builder
 * when the shell is present — StandaloneBootstrap stands down on the menu then,
 * so no double-menu — and (2) hands the shell Courses' settings_tab +
 * dashboard_panel so Courses contributes to the unified Settings page and
 * Dashboard regardless of placement (§13.3 R3).
 *
 * When the shell is absent this is wholly inert; StandaloneBootstrap runs.
 *
 * @package GatherGrove\Courses\Admin
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Admin;

defined( 'ABSPATH' ) || exit;

final class ModularBootstrap {

	/** Priority on the `plugins_loaded` hook for sibling registration (contract §7). */
	private const REGISTER_PRIORITY = 20;

	public function __construct(
		private readonly Menu $menu,
		private readonly Module $module
	) {}

	/**
	 * True once the Admin Shell host has booted this request
	 * (`Bootstrap::is_booted()`, core ≥ 0.19.0 — admin-shell-contract §5).
	 *
	 * NOT a `class_exists( Registry )` check: the shell was extracted to
	 * gather-grove-core (which every plugin vendors), so the Registry class
	 * always exists and no longer signals an active host. `is_booted()` is the
	 * authoritative signal — true by the time siblings register at
	 * plugins_loaded priority 20, because core boots the host at priority 10.
	 */
	public static function is_available(): bool {
		return class_exists( 'GatherGrove\\Core\\Admin\\Shell\\Bootstrap' )
			&& \GatherGrove\Core\Admin\Shell\Bootstrap::is_booted();
	}

	public function boot(): void {
		// Register on plugins_loaded priority 20 (the contract's sibling-register
		// window). register_with_shell() runs AFTER core boots the host at
		// priority 10, so is_booted() is reliable there — unlike this boot()
		// itself, which runs at Courses' own plugins_loaded@10, before core's @10.
		// Not gated on is_admin so Courses also registers during the REST request
		// that lazy-loads the dashboard panel (the shell resolves the callbacks).
		add_action( 'plugins_loaded', array( $this, 'register_with_shell' ), self::REGISTER_PRIORITY );

		// NB: Courses' own top-level menu is built unconditionally by
		// StandaloneBootstrap (Courses is a `top_level` module, §13.4 — the shell
		// never builds its menu, so Courses always owns it). This bootstrap only
		// contributes the module registration to the unified shell; it does not
		// touch the menu, so menu ownership never depends on host-boot timing.
	}

	/**
	 * Hands Courses' module shape to the shell. Required fields per
	 * admin-shell-contract.md §3; placement `top_level` per §13.4.
	 */
	public function register_with_shell(): void {
		if ( ! self::is_available() ) {
			return;
		}

		do_action(
			'gather_grove/register_module',
			array(
				'id'              => 'courses',
				// ⚠ Lazy on purpose: this fires on `plugins_loaded` priority 20 —
				// BEFORE `init` — and since WP 6.7 a `__()` that early emits a
				// `_load_textdomain_just_in_time` notice. The shell resolves these
				// through Contract::resolve() at render time (core 0.42.0+).
				'label'           => static fn(): string => __( 'Courses', 'gather-grove-courses' ),
				'version'         => defined( 'GATHER_GROVE_COURSES_VERSION' ) ? GATHER_GROVE_COURSES_VERSION : '0.0.0',
				'capability'      => 'gg_manage_courses',
				'placement'       => 'top_level',
				'icon'            => 'dashicons-welcome-learn-more',
				'order'           => 50,
				'menu_callback'   => array( $this->module, 'render_menu' ),
				'settings_tab'    => array( $this->module, 'render_settings_tab' ),
				'dashboard_panel' => array( $this->module, 'render_dashboard_panel' ),
				'rest_namespace'  => 'gather-grove/courses/v1',
				'description'     => static fn(): string => self::description(),
			)
		);
	}

	/**
	 * The module's one-line description on the shell dashboard.
	 */
	private static function description(): string {
		

		return __( 'Online courses: modules, lessons, and each member\'s progress through them.', 'gather-grove-courses' );
	}
}
