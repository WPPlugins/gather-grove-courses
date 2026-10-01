<?php
/**
 * Schema v3: LearnDash source-id ledger columns.
 *
 * @package GatherGrove\Courses\Support\Migrations
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Support\Migrations;

use GatherGrove\Courses\Support\MigrationInterface;

/**
 * Adds the per-row LearnDash source ledger the migrator's people/progress
 * backfill (Arc 2b) needs:
 *
 *   - `lessons.source_ld_id` — the LearnDash lesson/topic post id a GG lesson
 *     was imported from. Mirrors the course-level `_gg_ld_source_id` post meta,
 *     so a completed LearnDash step resolves to the GG lesson row it became
 *     ({@see \GatherGrove\Courses\Lessons\LessonRepository::find_id_by_source}).
 *   - `cohorts.source_ld_group_id` — the LearnDash group id a Cohort was created
 *     from, so re-running an import finds the existing Cohort instead of
 *     duplicating it ({@see \GatherGrove\Courses\Enrollment\CohortRepository::find_id_by_source}).
 *
 * Both columns are nullable and purely additive — null on every non-imported
 * row, so this changes no existing behaviour.
 *
 * Column adds use the `SHOW COLUMNS` guard + `ALTER TABLE` (per
 * MigrationInterface / ecosystem-conventions.md §3 — `dbDelta` is unreliable for
 * ALTER). No dedicated index: both columns are read only during a one-off admin
 * import, scoped by `course_id` (already indexed), so a migration-scale scan is
 * fine and a portable cross-engine index-add isn't worth the fragility.
 */
// phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps -- Migration filenames follow Migration_NNN_*.
final class Migration_003_LearnDashSourceLedger implements MigrationInterface {

	public function version(): int {
		return 3;
	}

	public function description(): string {
		return 'LearnDash source-id ledger columns (lessons.source_ld_id, cohorts.source_ld_group_id).';
	}

	public function up(): void {
		global $wpdb;

		$this->add_column_if_absent( $wpdb->prefix . 'gg_courses_lessons', 'source_ld_id' );
		$this->add_column_if_absent( $wpdb->prefix . 'gg_courses_cohorts', 'source_ld_group_id' );
	}

	public function down(): void {
		global $wpdb;

		$this->drop_column_if_present( $wpdb->prefix . 'gg_courses_lessons', 'source_ld_id' );
		$this->drop_column_if_present( $wpdb->prefix . 'gg_courses_cohorts', 'source_ld_group_id' );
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

		// One literal per column type: both ledger columns are nullable BIGINTs.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off schema migration.
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN %i BIGINT UNSIGNED DEFAULT NULL', $table, $column ) );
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
