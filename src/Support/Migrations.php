<?php
/**
 * Versioned migration runner.
 *
 * @package GatherGrove\Courses\Support
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Support;

/**
 * Walks numbered migration files in `src/Support/Migrations/` and applies each
 * unrun one in version order, updating `gather_grove_courses_db_version` after each
 * success.
 *
 * Idempotent: calling `run()` again after a successful run is a no-op (every
 * migration's version is already <= stored version).
 *
 * Discovery is by `glob()` over the `Migrations/` directory — drop a new
 * `Migration_NNN_*.php` file in there and `run()` picks it up on next
 * activation (or on the next request, via Plugin::maybe_upgrade()). No manual
 * list to maintain.
 *
 * Tracks the stored schema version in `wp_options` under `gather_grove_courses_db_version`
 * (`gg_<plugin>_db_version` per ecosystem-conventions.md §3).
 */
final class Migrations {

	/**
	 * Option key where the current schema version is stored.
	 */
	public const VERSION_OPTION = 'gather_grove_courses_db_version';

	/**
	 * Run all unrun migrations in order.
	 */
	public static function run(): void {
		// Activation calls this directly, before Plugin::maybe_upgrade() has
		// had a request: carry a pre-prefix site's schema version across first.
		PrefixMigration::run();

		$current    = (int) get_option( self::VERSION_OPTION, 0 );
		$migrations = self::discover();
		ksort( $migrations, SORT_NUMERIC );

		foreach ( $migrations as $version => $migration ) {
			if ( $version <= $current ) {
				continue;
			}
			$migration->up();
			update_option( self::VERSION_OPTION, $version );
			$current = $version;
		}
	}

	/**
	 * Target version = the highest version of any discovered migration.
	 *
	 * Used by Plugin::maybe_upgrade() (hot-path guard), tests, and diagnostics
	 * to confirm a clean install has the expected schema. Not used by `run()`.
	 */
	public static function target_version(): int {
		$migrations = self::discover();
		if ( array() === $migrations ) {
			return 0;
		}
		return max( array_keys( $migrations ) );
	}

	/**
	 * Discover migration files in this directory's `Migrations/` subdirectory.
	 *
	 * Each `Migration_*.php` file is required (via the autoloader) by referencing
	 * its class name, then instantiated and indexed by version.
	 *
	 * @return array<int, MigrationInterface> Version → migration instance.
	 */
	private static function discover(): array {
		$dir = __DIR__ . '/Migrations';
		if ( ! is_dir( $dir ) ) {
			return array();
		}

		$results = array();
		$pattern = $dir . '/Migration_*.php';

		foreach ( (array) glob( $pattern ) as $file ) {
			$basename = basename( (string) $file, '.php' );
			$class    = __NAMESPACE__ . '\\Migrations\\' . $basename;

			if ( ! class_exists( $class ) ) {
				continue;
			}

			$instance = new $class();
			if ( ! $instance instanceof MigrationInterface ) {
				continue;
			}

			$results[ $instance->version() ] = $instance;
		}

		return $results;
	}
}
