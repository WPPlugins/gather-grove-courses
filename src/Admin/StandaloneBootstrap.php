<?php
/**
 * Standalone admin bootstrap — the path that runs when no Admin Shell is present.
 *
 * Builds Courses' own top-level "Gather Grove Courses" menu via the shared
 * {@see Menu} builder. This is the WordPress.org standalone path — Courses is a
 * self-contained product when no other Gather Grove plugin is installed.
 *
 * Per admin-shell-contract.md §6 the asset / body-class hooks register
 * unconditionally (Courses keeps its own top-level menu even when the shell IS
 * present — it's a `top_level` module, §13.4 — so its pages always need the GG
 * chrome). Only the menu *build* is gated: when the shell is available,
 * ModularBootstrap owns the menu instead, so registering it here too would list
 * Courses twice.
 *
 * @package GatherGrove\Courses\Admin
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Admin;

defined( 'ABSPATH' ) || exit;

final class StandaloneBootstrap {

	public function __construct(
		private readonly Menu $menu
	) {}

	public function boot(): void {
		// Courses is a `top_level` module (§13.4): the shell's menu builder skips
		// top-level modules, so Courses ALWAYS owns its own menu — shell present
		// or not. This path is the single owner of the menu build and registers it
		// unconditionally, which also keeps menu ownership independent of when the
		// core shell host boots (ModularBootstrap only contributes Courses' module
		// to the unified surfaces; it never builds the menu).
		$this->menu->register_menu_hook();

		// Always wired — Courses' pages render under its own top-level menu in
		// both the standalone and shell-present cases.
		$this->menu->register_asset_hooks();
	}
}
