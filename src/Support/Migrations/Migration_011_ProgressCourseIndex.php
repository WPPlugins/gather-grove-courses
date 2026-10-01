<?php
/**
 * Migration 011 — the index the two hottest progress reads were missing.
 *
 * @package GatherGrove\Courses\Support\Migrations
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Support\Migrations;

use GatherGrove\Courses\Support\MigrationInterface;

defined( 'ABSPATH' ) || exit;

// phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps -- Migration filenames follow Migration_NNN_*.

/**
 * `KEY member_course_state_idx (member_id, course_id, state)` on
 * `wp_gg_courses_progress`.
 *
 * ## 🚨 Why
 *
 * The table shipped with `member_lesson_uq (member_id, lesson_id)`,
 * `member_completed_idx (member_id, completed_at)` and `course_idx
 * (course_id)`. The two reads that actually run on every page filter on
 * neither pair:
 *
 *   - `completed_lesson_map()` / `completed_count()` —
 *     `WHERE member_id = ? AND course_id = ? AND state = 'completed'`
 *   - `completion_summary()` — `WHERE member_id = ? AND state = ? GROUP BY
 *     course_id`
 *
 * MySQL could use only the `member_id` prefix and then filtered the rest in
 * the engine. On its own that is modest — an active member has at most a few
 * hundred rows — but the library page ran forty of these back to back before
 * they were batched, and on a million-row progress table with a cold buffer
 * pool that is forty full member-scans instead of forty short index ranges.
 *
 * ## ⚠ Additive, and that matters
 *
 * `Migration_001` calls the index set for this table locked (§8.2), and
 * CLAUDE.md's first "never do" is widening a frozen column or renaming a
 * table without an ADR. Neither applies: no column changes, no index is
 * dropped or narrowed, and every existing key still exists — an added index
 * cannot change a query's RESULT, only its plan. `data-model.md` §8.2 gets
 * the row.
 *
 * @since 1.29.0
 */
final class Migration_011_ProgressCourseIndex implements MigrationInterface {

	public function version(): int {
		return 11;
	}

	public function description(): string {
		return 'Progress: composite (member_id, course_id, state) index for the player and library reads.';
	}

	public function up(): void {
		global $wpdb;

		$this->add_index_if_absent(
			$wpdb->prefix . 'gg_courses_progress',
			'member_course_state_idx'
		);

		// The lesson table's two reads (`course_outline`, `gate_rows`,
		// `published_lesson_count`, `published_contents`) all filter on course
		// AND status, where the table carries them as two separate keys.
		$this->add_index_if_absent(
			$wpdb->prefix . 'gg_courses_lessons',
			'course_status_idx'
		);
	}

	public function down(): void {
		global $wpdb;

		$this->drop_index_if_present( $wpdb->prefix . 'gg_courses_progress', 'member_course_state_idx' );
		$this->drop_index_if_present( $wpdb->prefix . 'gg_courses_lessons', 'course_status_idx' );
	}

	/**
	 * ⚠ `dbDelta()` is not used here. It compares a full `CREATE TABLE` and is
	 * unreliable for adding a key to an existing table (it silently no-ops on
	 * some MySQL/MariaDB versions), so the migration asks the schema directly —
	 * the same shape `Migration_003` uses to add a column.
	 *
	 * One literal statement per index (the table binds as an identifier
	 * placeholder), because the
	 * wp.org scanner rejects a column list interpolated into the query.
	 */
	private function add_index_if_absent( string $table, string $index ): void {
		global $wpdb;

		if ( $this->has_index( $table, $index ) ) {
			return;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- One-off schema change.
		match ( $index ) {
			'member_course_state_idx' => $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD INDEX member_course_state_idx (member_id, course_id, state)', $table ) ),
			'course_status_idx'       => $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD INDEX course_status_idx (course_id, status)', $table ) ),
			default                   => null,
		};
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
	}

	private function drop_index_if_present( string $table, string $index ): void {
		global $wpdb;

		if ( ! $this->has_index( $table, $index ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One-off schema change.
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX %i', $table, $index ) );

		// The SQLite drop-in does not translate DROP INDEX out of an ALTER, and
		// stores the key under its own prefixed name. Harmless on MySQL, where
		// the statement above already did the work and this one finds nothing.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One-off schema change.
		$wpdb->query( $wpdb->prepare( 'DROP INDEX IF EXISTS %i', $table . '__' . $index ) );
	}

	/**
	 * ⚠ **Both dialects, because the guard is worthless if it cannot see.**
	 * `SHOW INDEX` is the MySQL answer, and under the SQLite drop-in the
	 * integration suite runs on it returns nothing at all — so a MySQL-only
	 * check reports "absent" for an index that exists, `up()` re-issues the
	 * `ALTER` and a second run fails on a duplicate key name. That is not
	 * hypothetical here: `ProgressIndexTest` drops and re-adds the index to
	 * prove `up()` does what it claims, and it caught exactly this.
	 */
	private function has_index( string $table, string $index ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One-off schema probe.
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, $index ) );

		if ( null !== $found ) {
			return true;
		}

		// 🚨 Only on the drop-in: on MySQL `sqlite_master` does not exist, and
		// asking anyway logged a database error for every missing index — two
		// per fresh activation, under WP_DEBUG, where wp.org's review looks.
		if ( ! defined( 'DB_ENGINE' ) || 'sqlite' !== DB_ENGINE ) {
			return false;
		}

		// The SQLite drop-in names each key `<table>__<key>` and keeps them in
		// `sqlite_master`.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One-off schema probe.
		$sqlite = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = %s AND name = %s",
				$table,
				$table . '__' . $index
			)
		);

		return null !== $sqlite;
	}
}
