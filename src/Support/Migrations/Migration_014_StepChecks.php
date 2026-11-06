<?php
/**
 * Migration 014 — per-member step check-offs (one per video inside a lesson).
 *
 * @package GatherGrove\Courses\Support\Migrations
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Support\Migrations;

use GatherGrove\Courses\Support\MigrationInterface;

defined( 'ABSPATH' ) || exit;

// phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps -- Migration filenames follow Migration_NNN_*.

/**
 * `wp_gg_courses_step_checks` — for one member, one lesson, one media block:
 * the member ticked it off as done. A row exists while it is ticked and is
 * deleted when they untick it; there is no history and no "unchecked" state.
 *
 * ## Why its own table
 *
 * Not `wp_gg_courses_watch_state`: that table holds exactly two facts per
 * block (satisfied, position) and its docs make that the privacy boundary.
 * A tick is a third fact, asserted by the member rather than measured, and it
 * exists on provider embeds that never carry watch state.
 *
 * Not `wp_gg_courses_progress`: that is the completion ledger, one row per
 * (member, lesson), and a step is not a lesson.
 *
 * `course_id` is denormalized (the lesson already knows its course) so the
 * course-wide partial-credit read is one indexed query by
 * `member_course_idx`, without a join, on every player and library render.
 * `member_lesson_block_uq` serves the per-lesson read and the toggle;
 * `lesson_idx` serves the lesson-delete cascade.
 */
final class Migration_014_StepChecks implements MigrationInterface {

	public function version(): int {
		return 14;
	}

	public function description(): string {
		return 'Step checks: per-member ticks on the videos inside a lesson.';
	}

	public function up(): void {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();
		$prefix          = $wpdb->prefix . 'gg_courses_';

		// dbDelta() lives in wp-admin/includes/upgrade.php, loaded here beside its call.
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $this->step_checks_table( $prefix, $charset_collate ) );
	}

	public function down(): void {
		global $wpdb;
		$full = $wpdb->prefix . 'gg_courses_step_checks';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $full ) );
	}

	/**
	 * `block_id` is VARCHAR(40): the sanitizer constrains block ids to
	 * `[A-Za-z0-9_-]`, at most 40 characters.
	 */
	private function step_checks_table( string $prefix, string $charset_collate ): string {
		return "CREATE TABLE {$prefix}step_checks (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			member_id BIGINT UNSIGNED NOT NULL,
			lesson_id BIGINT UNSIGNED NOT NULL,
			course_id BIGINT UNSIGNED NOT NULL,
			block_id VARCHAR(40) NOT NULL,
			checked_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY member_lesson_block_uq (member_id, lesson_id, block_id),
			KEY member_course_idx (member_id, course_id),
			KEY lesson_idx (lesson_id)
		) {$charset_collate};";
	}
}
