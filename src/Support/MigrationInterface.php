<?php
/**
 * Migration contract.
 *
 * @package GatherGrove\Courses\Support
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Support;

/**
 * One implementation per migration. Files live at
 * `src/Support/Migrations/Migration_NNN_Description.php` with class name
 * matching the filename (e.g., `Migration_001_InitialSchema`).
 *
 * `Migrations::run()` discovers all classes implementing this interface in that
 * directory, sorts them by `version()`, and invokes `up()` on each unrun
 * migration in order — updating the stored version after each.
 *
 * Migrations must be idempotent at the `up()` level: re-running an already-
 * applied migration must be safe. For schema creation, `dbDelta()` provides
 * this; for column adds/alters, use the `SHOW COLUMNS` check pattern
 * (ecosystem-conventions.md §3 — dbDelta is unreliable for ALTER).
 */
interface MigrationInterface {

	/**
	 * Numeric version of this migration. Must be unique across all migrations
	 * in this plugin and greater than every previous migration's version.
	 *
	 * Convention: match the NNN in the filename (e.g., 1 for Migration_001_*).
	 */
	public function version(): int;

	/**
	 * One-line human-readable description. Logged when the migration runs.
	 */
	public function description(): string;

	/**
	 * Apply the migration. Must be idempotent.
	 */
	public function up(): void;

	/**
	 * Reverse the migration. Optional but recommended for testability —
	 * `down()` is what makes a clean teardown possible in integration tests.
	 * Production code should never call `down()` outside of test fixtures.
	 */
	public function down(): void;
}
