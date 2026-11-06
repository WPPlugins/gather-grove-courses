<?php
/**
 * Plugin uninstall lifecycle.
 *
 * @package GatherGrove\Courses
 */

declare(strict_types=1);

namespace GatherGrove\Courses;

use GatherGrove\Courses\Admin\GeneralSettings;
use GatherGrove\Courses\Support\PrefixMigration;

/**
 * Runs when the plugin is uninstalled from the WordPress UI.
 *
 * Default behavior: leave all data in place ("reinstall = restore" pathway).
 * Data destruction is opt-in via the `gather_grove_courses_uninstall_data` option, which
 * the site owner sets in Settings before uninstalling. Booking, Forms, and
 * Notion Sync all follow the same opt-in pattern (ecosystem-conventions.md §3).
 *
 * Note: the gg_course CPT's posts (and their post meta) are WordPress-owned
 * core data, not custom tables. We deliberately do NOT bulk-delete CPT posts
 * here — that is left to the standard WordPress trash flow — so this only
 * tears down the plugin's own custom tables, options, and capabilities.
 */
final class Uninstaller {

	/**
	 * Uninstall entry point.
	 */
	public static function run(): void {
		// Only ever run during an uninstall.
		$uninstalling = defined( 'WP_UNINSTALL_PLUGIN' );
		if ( ! $uninstalling ) {
			return;
		}

		// Opt-in: do nothing unless the site owner explicitly enabled data destruction.
		// The switch is read under its old name too: a site updated while the
		// plugin was inactive never ran PrefixMigration, so its choice is still
		// stored there.
		$opted_in = (bool) get_option( GeneralSettings::OPTION_UNINSTALL_DATA, false )
			|| (bool) get_option( PrefixMigration::legacy( GeneralSettings::OPTION_UNINSTALL_DATA ), false );
		if ( ! $opted_in ) {
			return;
		}

		self::drop_tables();
		self::delete_options();
		self::remove_capabilities();
	}

	/**
	 * Drop every custom table created by the plugin.
	 *
	 * Hardcoded list (not discovered from Migrations) so uninstall works even
	 * if the Migrations class can't be autoloaded — uninstall is the harshest
	 * environment a plugin runs in.
	 */
	private static function drop_tables(): void {
		global $wpdb;

		// 🚨 **Six of twelve.** This list stopped being grown as migrations
		// landed, so `library_grants` (002), `prerequisites` (004), `quizzes` /
		// `questions` / `quiz_attempts` (006) and `certificates` (007) survived
		// an uninstall that had just promised to delete the studio's data.
		// "Delete my data" is the one promise where leftovers are a real
		// complaint and a wp.org review point.
		//
		// ⚠ Still hardcoded, and the docblock's reason still holds — uninstall
		// is the harshest environment a plugin runs in, and it must work when
		// `Migrations` cannot be autoloaded. `UninstallCoverageTest` asserts
		// this list against every `CREATE TABLE` in `src/Support/Migrations/`,
		// so the next table to land arrives as a red test rather than as data
		// nobody can remove.
		$tables = array(
			$wpdb->prefix . 'gg_courses_modules',
			$wpdb->prefix . 'gg_courses_lessons',
			$wpdb->prefix . 'gg_courses_enrollments',
			$wpdb->prefix . 'gg_courses_progress',
			$wpdb->prefix . 'gg_courses_cohorts',
			$wpdb->prefix . 'gg_courses_reflections',
			$wpdb->prefix . 'gg_courses_library_grants',
			$wpdb->prefix . 'gg_courses_prerequisites',
			$wpdb->prefix . 'gg_courses_quizzes',
			$wpdb->prefix . 'gg_courses_questions',
			$wpdb->prefix . 'gg_courses_quiz_attempts',
			$wpdb->prefix . 'gg_courses_certificates',
			$wpdb->prefix . 'gg_courses_watch_state',
			$wpdb->prefix . 'gg_courses_step_checks',
			$wpdb->prefix . 'gg_courses_enrollment_grants',
		);

		foreach ( $tables as $table ) {
			// Table names come from the hardcoded list above and bind as %i.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Uninstall sweep.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
		}
	}

	/**
	 * Delete every option key owned by the plugin.
	 *
	 * Kept hardcoded (not discovered) for the same reason as drop_tables().
	 */
	private static function delete_options(): void {
		$options = array(
			'gather_grove_courses_db_version',
			Plugin::CAPS_VERSION_OPTION,
			GeneralSettings::OPTION_UNINSTALL_DATA,
		);

		foreach ( $options as $option ) {
			delete_option( $option );
			// A site that never ran PrefixMigration still holds the old name.
			delete_option( PrefixMigration::legacy( $option ) );
		}


		// ⚠ The settings group is a PREFIX, not a key. `SettingsManager::for(
		// 'gather_grove_courses' )` writes one option per group under that
		// prefix — the refund policy, the certificate template, the signature,
		// the classroom URL, the two typography defaults — and naming them
		// individually is how this list fell behind in the first place. One
		// LIKE sweep instead, scoped to the plugin's own prefix — and one more
		// for the pre-rename prefix, so a site that never ran PrefixMigration
		// is cleaned up too.
		self::delete_prefixed_options( PrefixMigration::NEW_PREFIX );
		self::delete_prefixed_options( PrefixMigration::legacy( PrefixMigration::NEW_PREFIX ) );
	}

	/**
	 * Delete every option whose key starts with the plugin's prefix.
	 *
	 * @param string $prefix Option-key prefix, e.g. `gather_grove_courses_`.
	 */
	private static function delete_prefixed_options( string $prefix ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Uninstall sweep; the LIKE value is escaped and parameterized.
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( $prefix ) . '%'
			)
		);

		foreach ( (array) $names as $name ) {
			delete_option( (string) $name );
		}
	}

	/**
	 * Remove plugin-owned capabilities from every role that has them.
	 */
	private static function remove_capabilities(): void {
		$caps = Activator::CAPABILITIES;

		$roles = wp_roles()->roles ?? array();
		foreach ( array_keys( $roles ) as $role_name ) {
			$role = get_role( (string) $role_name );
			if ( null === $role ) {
				continue;
			}
			foreach ( $caps as $cap ) {
				$role->remove_cap( $cap );
			}
		}
	}
}
