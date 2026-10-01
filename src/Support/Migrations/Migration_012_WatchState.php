<?php
/**
 * Migration 012 — per-member watch state (cross-device watch progress).
 *
 * @package GatherGrove\Courses\Support\Migrations
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Support\Migrations;

use GatherGrove\Courses\Support\MigrationInterface;

defined( 'ABSPATH' ) || exit;

// phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps -- Migration filenames follow Migration_NNN_*.

/**
 * `wp_gg_courses_watch_state` — for one member, one lesson, one media block:
 * whether the block's watch gate has been satisfied, and the last playback
 * position. Nothing else (kickoff D13, which supersedes D5 and narrows D7).
 *
 * ## Why its own table
 *
 * D5 said it outright: if cross-device resume is ever wanted "it lands as its
 * own table … never as a column" on `wp_gg_courses_progress`. That table is the
 * completion ledger — one row per (member, lesson), read on every player render
 * — and a position saved every ~15 seconds of playback would make it write-hot.
 * Here the write is a single-row upsert on its own unique key and the ledger is
 * never touched.
 *
 * Not user meta either: every other per-member row in this plugin keys on
 * `member_id` (the core Member, through `Support\MemberContext`), and user
 * meta would key on a WP user id — exactly the coupling ADR 0004 keeps out of
 * call sites. It would also be an unbounded pile of meta rows per user with no
 * way to cascade a lesson delete.
 *
 * ## What is deliberately NOT here
 *
 * No timeline, no heartbeat log, no per-second coverage, no "watched at" history
 * — one row per block, overwritten in place. `satisfied` is sticky (a later
 * save never clears it); `position_seconds` 0 means "start from the top".
 *
 * `member_lesson_block_uq` serves the player read (every block of one lesson
 * for one member — its prefix), the upsert, and the privacy eraser/exporter
 * (its `member_id` prefix); `lesson_idx` serves the lesson-delete cascade.
 */
final class Migration_012_WatchState implements MigrationInterface {

	public function version(): int {
		return 12;
	}

	public function description(): string {
		return 'Watch state: per-member satisfied flag + last position per media block (D13).';
	}

	public function up(): void {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();
		$prefix          = $wpdb->prefix . 'gg_courses_';

		// dbDelta() lives in wp-admin/includes/upgrade.php, loaded here beside its call.
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $this->watch_state_table( $prefix, $charset_collate ) );
	}

	public function down(): void {
		global $wpdb;
		$full = $wpdb->prefix . 'gg_courses_watch_state';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $full ) );
	}

	/**
	 * `block_id` is VARCHAR(40): the sanitizer constrains block ids to
	 * `[A-Za-z0-9_-]`, at most 40 characters.
	 */
	private function watch_state_table( string $prefix, string $charset_collate ): string {
		return "CREATE TABLE {$prefix}watch_state (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			member_id BIGINT UNSIGNED NOT NULL,
			lesson_id BIGINT UNSIGNED NOT NULL,
			block_id VARCHAR(40) NOT NULL,
			satisfied TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
			position_seconds INT UNSIGNED NOT NULL DEFAULT 0,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY member_lesson_block_uq (member_id, lesson_id, block_id),
			KEY lesson_idx (lesson_id)
		) {$charset_collate};";
	}
}
