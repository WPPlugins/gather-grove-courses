<?php
/**
 * Migration 010 — lesson reflections (private notes).
 *
 * @package GatherGrove\Courses\Support\Migrations
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Support\Migrations;

use GatherGrove\Courses\Support\MigrationInterface;

defined( 'ABSPATH' ) || exit;

// phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps -- Migration filenames follow Migration_NNN_*.

/**
 * `wp_gg_courses_reflections` — a member's own notes on a lesson
 * (bundle-handshakes §2.14 step 6, the "private journal" half of the
 * in-lesson reflection seam). The SHARED half is not here: a shared
 * reflection is a Communities post, and this row only remembers the
 * post id it became (`shared_post_id`) so the member's own history shows
 * which notes went to the cohort. No feed, no visibility column — a row
 * is readable by its author and by the course's instructor, and that rule
 * lives in `Discussion\ReflectionRepository`, not in the schema.
 *
 * Deliberately Courses-owned rather than a Forms entry (§2.14's optional
 * structured path): the note is one textarea, the failure mode "Forms
 * absent → inline lightweight note" is the design, and a lesson journal
 * has to work on a Courses-only install.
 */
final class Migration_010_Reflections implements MigrationInterface {

	public function version(): int {
		return 10;
	}

	public function description(): string {
		return 'Lesson reflections: private member notes per lesson (§2.14).';
	}

	public function up(): void {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();
		$prefix          = $wpdb->prefix . 'gg_courses_';

		// dbDelta() lives in wp-admin/includes/upgrade.php, loaded here beside its call.
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $this->reflections_table( $prefix, $charset_collate ) );
	}

	public function down(): void {
		global $wpdb;
		$full = $wpdb->prefix . 'gg_courses_reflections';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $full ) );
	}

	/**
	 * `member_lesson_idx` serves the player (a member's notes under one
	 * lesson); `lesson_idx` serves the instructor view (every member's notes
	 * under one lesson, newest first).
	 */
	private function reflections_table( string $prefix, string $charset_collate ): string {
		return "CREATE TABLE {$prefix}reflections (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			member_id BIGINT UNSIGNED NOT NULL,
			lesson_id BIGINT UNSIGNED NOT NULL,
			course_id BIGINT UNSIGNED NOT NULL,
			content TEXT NOT NULL,
			shared_post_id BIGINT UNSIGNED DEFAULT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY member_lesson_idx (member_id, lesson_id, created_at),
			KEY lesson_idx (lesson_id, created_at)
		) {$charset_collate};";
	}
}
