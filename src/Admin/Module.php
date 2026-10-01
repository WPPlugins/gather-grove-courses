<?php
/**
 * Shared render callbacks handed to the Admin Shell.
 *
 * @package GatherGrove\Courses\Admin
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Admin;

use GatherGrove\Courses\PostTypes\CoursePostType;

defined( 'ABSPATH' ) || exit;

/**
 * Holds the render callbacks both admin paths share (admin-shell-contract.md
 * §6). Courses is a `top_level` module: it keeps its own top-level menu, so the
 * shell skips it in the menu builder — `render_menu()` is the
 * contract-required-but-shell-unused menu_callback. The shell does surface
 * Courses' `settings_tab` and `dashboard_panel` (§13.3 R3).
 */
final class Module {

	public function __construct(
		private readonly CourseBuilderPage $builder_page,
		private readonly SettingsPage $settings_page
	) {}

	/**
	 * Contract `menu_callback` (§4.1). Courses is `top_level`, so the shell's
	 * menu builder skips this and Courses' own menu renders the real pages; this
	 * exists to satisfy Contract::REQUIRED_FIELDS and renders the builder if a
	 * future shell surface ever calls it.
	 */
	public function render_menu(): void {
		$this->builder_page->render();
	}

	/**
	 * Contract `settings_tab` (§4.2). Outputs just the tab body — the shell owns
	 * the page chrome and tab navigation.
	 */
	public function render_settings_tab(): void {
		if ( ! current_user_can( 'gg_manage_courses' ) ) {
			return;
		}
		$this->settings_page->render();
	}

	/**
	 * Contract `dashboard_panel` (§4.3). Returns a title/metrics/cta array — it
	 * does NOT echo. The shell lazy-loads this via REST after the dashboard
	 * renders, so it MUST NOT touch the WP screen object.
	 *
	 * @return array{title: string, metrics: list<array{label: string, value: int, href: string}>, cta: array{label: string, href: string}}
	 */
	public function render_dashboard_panel(): array {
		$counts    = wp_count_posts( CoursePostType::POST_TYPE );
		$published = isset( $counts->publish ) ? (int) $counts->publish : 0;

		return array(
			'title'   => __( 'Courses', 'gather-grove-courses' ),
			'metrics' => array(
				array(
					'label' => __( 'Published courses', 'gather-grove-courses' ),
					'value' => $published,
					'href'  => admin_url( 'admin.php?page=' . Menu::SLUG_ALL ),
				),
			),
			'cta'     => array(
				'label' => __( 'Add New', 'gather-grove-courses' ),
				'href'  => admin_url( 'post-new.php?post_type=' . CoursePostType::POST_TYPE ),
			),
		);
	}
}
