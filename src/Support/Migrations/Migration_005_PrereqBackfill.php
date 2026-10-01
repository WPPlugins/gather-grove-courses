<?php
/**
 * Schema v5: backfill the orphaned single-prerequisite post meta into the
 * gate's prerequisites table (ADR 0009).
 *
 * @package GatherGrove\Courses\Support\Migrations
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Support\Migrations;

use GatherGrove\Courses\Support\MigrationInterface;

/**
 * A pure **data** migration (no schema change): it reconciles a real disconnect
 * shipped in 0.5.0. The course-settings box wrote a single course prerequisite to
 * the `gg_course_prerequisite_course_id` post meta, but the gate
 * ({@see \GatherGrove\Courses\Gating\EnrollmentEligibility}) only ever read the
 * `wp_gg_courses_prerequisites` table — which nothing wrote to. So every
 * configured course prerequisite was silently ignored.
 *
 * From 0.6 the box reads/writes the table directly (and supports N prerequisites).
 * This migration carries any pre-existing single-prereq value over so a studio's
 * setting starts being *enforced* on upgrade instead of quietly disappearing.
 *
 * Idempotent: it `INSERT IGNORE`s against the table's `(course_id,
 * required_course_id)` unique key, so re-running adds nothing. The legacy post
 * meta is intentionally left in place — removing user data in a migration is not
 * worth the rollback risk, and nothing reads it any more (a later cleanup can
 * drop it). Runs after Migration_004, which creates the table.
 */
// phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps -- Migration filenames follow Migration_NNN_*.
final class Migration_005_PrereqBackfill implements MigrationInterface {

	public function version(): int {
		return 5;
	}

	public function description(): string {
		return 'Backfill orphaned single-prerequisite post meta into the gate prerequisites table.';
	}

	public function up(): void {
		global $wpdb;

		$prerequisites = $wpdb->prefix . 'gg_courses_prerequisites';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off migration read of the legacy meta key.
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", 'gg_course_prerequisite_course_id' ),
			ARRAY_A
		);

		$now = gmdate( 'Y-m-d H:i:s' );

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$course_id   = (int) $row['post_id'];
			$required_id = (int) $row['meta_value'];

			// Skip empties and the self-edge the unique key would reject anyway.
			if ( $course_id <= 0 || $required_id <= 0 || $course_id === $required_id ) {
				continue;
			}

			$wpdb->query(
				$wpdb->prepare(
					'INSERT IGNORE INTO %i (course_id, required_course_id, created_at) VALUES (%d, %d, %s)',
					$prerequisites,
					$course_id,
					$required_id,
					$now
				)
			);
		}
	}

	public function down(): void {
		// No-op: the backfilled rows are indistinguishable from rows a studio has
		// since added through the (now table-backed) settings box, so a blind
		// teardown would destroy legitimate data. The migration is forward-only.
	}
}
