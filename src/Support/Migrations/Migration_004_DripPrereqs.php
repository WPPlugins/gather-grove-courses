<?php
/**
 * Schema v4: gate layer — course prerequisites, module prerequisites, optional
 * self-paced drip (ADR 0009).
 *
 * @package GatherGrove\Courses\Support\Migrations
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Support\Migrations;

use GatherGrove\Courses\Support\MigrationInterface;

/**
 * The gate-layer schema (ADR 0009 §5). Deliberately small: the drip primitives
 * the layer reads — `cohorts.starts_on`, `cohorts.drip_interval_days`,
 * `lessons.cohort_position` — already exist from Migration_001, and ADR 0009 §1
 * drops the per-lesson `drip_offset_days` override (position × interval is the
 * MVP model). So this migration only adds what is genuinely new:
 *
 *   1. `wp_gg_courses_prerequisites` — course-level prerequisites (N per course).
 *      The *enrollment-eligibility* gate ({@see \GatherGrove\Courses\Gating\EnrollmentEligibility})
 *      reads it: "finish Course A before you may enrol in Course B" blocks the
 *      enrol action, never creating an enrollment row (courses-spec §4.1).
 *      Course-level is a table (not a column) because N prereqs / "paths" are a
 *      real roadmap shape (ADR 0009 §4, alternatives).
 *
 *   2. `modules.prerequisite_module_id` — single nullable column. Module-level
 *      prereqs are *lesson-availability* gates, enforced inside
 *      {@see \GatherGrove\Courses\Gating\LessonGate}: a lesson is locked while its
 *      module's prerequisite module is incomplete for the Member. Single column =
 *      linear "Module 1 → 2 → 3" unlock (ADR 0009 §4 / open decision 3). The
 *      forward path to N-cardinality is additive — a later migration adds a
 *      `module_prerequisites` join table and backfills this column's value as the
 *      first row — so the column does not paint us into a corner.
 *
 *   3. `enrollments.drip_interval_days` — nullable. Powers *optional self-paced
 *      drip* (ADR 0009 open decision 5): a Member enrolled without a cohort gets
 *      everything unlocked by default (NULL), but may opt into a personal
 *      `enrollment_relative` cadence (non-null interval, anchored on
 *      `enrollments.created_at`). Same resolver math as cohort `enrollment_relative`
 *      drip — the anchor source is just the enrollment instead of the cohort — so
 *      the "MindValley daily cadence" is a config-only unlock with no second
 *      migration. The reminder *notifications* are a downstream notification-layer
 *      concern; the gate only produces the `unlocks_at` datetime they read.
 *
 * All three are additive (a new table + two nullable columns), so no frozen
 * §2.5–§2.6 field is touched and no schema ADR beyond 0009 is needed. The new
 * table uses the dbDelta conventions of Migration_001/002; the column adds use the
 * `SHOW COLUMNS` guard + `ALTER TABLE` of Migration_003 (dbDelta is unreliable for
 * ALTER per ecosystem-conventions.md §3).
 */
// phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps -- Migration filenames follow Migration_NNN_*.
final class Migration_004_DripPrereqs implements MigrationInterface {

	public function version(): int {
		return 4;
	}

	public function description(): string {
		return 'Gate layer: course prerequisites table, module prerequisite column, optional self-paced drip interval.';
	}

	public function up(): void {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();
		$prerequisites   = $wpdb->prefix . 'gg_courses_prerequisites';

		// dbDelta() lives in wp-admin/includes/upgrade.php, loaded here beside its call.
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta(
			"CREATE TABLE {$prerequisites} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				course_id BIGINT UNSIGNED NOT NULL,
				required_course_id BIGINT UNSIGNED NOT NULL,
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY course_required_uq (course_id, required_course_id),
				KEY course_idx (course_id),
				KEY required_course_idx (required_course_id)
			) {$charset_collate};"
		);

		$this->add_column_if_absent( $wpdb->prefix . 'gg_courses_modules', 'prerequisite_module_id' );
		$this->add_column_if_absent( $wpdb->prefix . 'gg_courses_enrollments', 'drip_interval_days' );
	}

	public function down(): void {
		global $wpdb;

		$this->drop_column_if_present( $wpdb->prefix . 'gg_courses_enrollments', 'drip_interval_days' );
		$this->drop_column_if_present( $wpdb->prefix . 'gg_courses_modules', 'prerequisite_module_id' );

		$prerequisites = $wpdb->prefix . 'gg_courses_prerequisites';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Rollback of this migration's own table.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $prerequisites ) );
	}

	/**
	 * Idempotently add a column: ALTER only when `SHOW COLUMNS` reports it absent.
	 *
	 * @param string $table      Fully-qualified table name (trusted internal value).
	 * @param string $column Column name (trusted internal value).
	 */
	private function add_column_if_absent( string $table, string $column ): void {
		if ( $this->column_exists( $table, $column ) ) {
			return;
		}

		global $wpdb;

		// One literal statement per column, so the definition is never interpolated.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off schema migration.
		match ( $column ) {
			'prerequisite_module_id' => $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN prerequisite_module_id BIGINT UNSIGNED DEFAULT NULL', $table ) ),
			'drip_interval_days'     => $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN drip_interval_days INT UNSIGNED DEFAULT NULL', $table ) ),
			default                  => null,
		};
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Idempotently drop a column (test teardown only).
	 *
	 * @param string $table  Fully-qualified table name (trusted internal value).
	 * @param string $column Column name (trusted internal value).
	 */
	private function drop_column_if_present( string $table, string $column ): void {
		if ( ! $this->column_exists( $table, $column ) ) {
			return;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off schema migration.
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN %i', $table, $column ) );
	}

	/**
	 * Does a column already exist on a table?
	 *
	 * @param string $table  Fully-qualified table name (trusted internal value).
	 * @param string $column Column name.
	 */
	private function column_exists( string $table, string $column ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off schema probe.
		$found = $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, $column ) );

		return is_array( $found ) && array() !== $found;
	}
}
