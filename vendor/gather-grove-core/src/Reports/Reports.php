<?php
/**
 * The Reports payload's wiring (ADR 0018 phase 2).
 *
 * @package GatherGrove\Core\Reports
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Reports;

defined( 'ABSPATH' ) || exit;

/**
 * Called once from the winning core copy's bootstrap.php, so a site where
 * five plugins vendor core still gets one hub, one set of routes, one export
 * handler and one capability grant. Every hook is dormant until WordPress
 * asks: nothing here runs a section on an ordinary page.
 *
 * The menu entry is not wired here — `Admin\Shell\Menu::build()` adds it
 * right after Dashboard, where it belongs (ADR 0018 point 5).
 */
final class Reports {

	private function __construct() {
	}

	public static function register_hooks(): void {
		Capability::register_hooks();
		Cache::register_hooks();
		Rest::register_hooks();
		Export::register_hooks();
		Hub::register_hooks();
	}
}
