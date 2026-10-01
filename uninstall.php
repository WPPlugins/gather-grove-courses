<?php
/**
 * Uninstall handler for the WordPress.org build of Gather Grove Courses.
 *
 * WordPress runs this file when the plugin is deleted from the Plugins screen.
 * Data removal is OPT-IN: by default every table, option and course is left in
 * place, so reinstalling restores the site exactly as it was. Data is wiped
 * only when the site owner enabled the uninstall-data option
 * (`gather_grove_courses_uninstall_data`) before deleting the plugin.
 *
 * Loading the main plugin file gives us the autoloader and the constants
 * without booting the plugin: plugins_loaded has already fired by the time
 * WordPress runs an uninstall, so the add_action() in the main file registers
 * nothing.
 *
 * @package GatherGrove\Courses
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/gather-grove-courses.php';

if ( class_exists( \GatherGrove\Courses\Uninstaller::class ) ) {
	\GatherGrove\Courses\Uninstaller::run();
}
