<?php
/**
 * Schema v8: move the course post type off the two-character `gg` prefix.
 *
 * @package GatherGrove\Courses\Support\Migrations
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Support\Migrations;

use GatherGrove\Courses\Support\MigrationInterface;

/**
 * A pure **data** migration (no schema change): `gg_course` -> `ggrove_course`.
 *
 * WordPress.org rejected the two-character `gg` prefix over Booking's review
 * rounds. Booking moved its 8 post types and 4 taxonomies in 1.85.0 and the
 * siblings followed — except this one. Courses' 2026-07-29 "sync: follow
 * Booking's CPT + taxonomy keys to the ggrove_ prefix" commit changed a
 * docblock and left `CoursePostType::POST_TYPE` on `gg_course`, so the rename
 * looked done and was not. Courses is queued for .org behind Booking; this is
 * the same rejection waiting to happen.
 *
 * A post type key lives in `wp_posts.post_type` on every course a studio has
 * ever created, so the code rename alone would leave a site with courses it
 * can no longer see — the plugin would register `ggrove_course` and every
 * stored row would still say `gg_course`. The UPDATEs below are what keep the
 * content attached to the plugin that registers it.
 *
 * Deliberately NOT renamed, matching Booking's round-3 posture: post meta
 * (`gg_course_instructor_id`, `gg_course_status`, `gg_course_refund_policy`,
 * `gg_course_prerequisite_course_id`), capabilities, and the
 * `{prefix}gg_courses_*` tables. Those carry studio configuration, the
 * guidelines discourage renames that destroy it, and the reviewer's flagged
 * set was post types and taxonomies. Courses registers no taxonomies, so
 * there is no `term_taxonomy` leg here.
 *
 * What this CANNOT reach, by design: Elementor stores post-type keys inside
 * the serialized `_elementor_data` of Theme Builder conditions and Loop Grid
 * queries, and SEOPress keys some settings by post type. Rewriting another
 * plugin's serialized storage from here is a worse risk than the one it fixes
 * — byte-patching a PHP-serialized string corrupts it when the length prefix
 * no longer matches. Booking surfaces that fallout to the studio via
 * `Admin\Notices\PrefixRenameNotice` and repairs it with
 * `bin/wporg-prefix-rename-fixup.php`. That script drives off Booking's own
 * 12-key map, so `gg_course` was added to it alongside this migration — run
 * it after upgrading any site whose theme templates or SEO settings target
 * courses. Courses ships no equivalent admin notice of its own.
 *
 * Idempotent: each UPDATE matches nothing on a second run, and the runner
 * skips any migration whose version is <= the stored `gather_grove_courses_db_version`.
 * On a fresh install it runs once and moves zero rows, which is the correct
 * no-op — nothing is keyed `gg_course` yet.
 */
// phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps -- Migration filenames follow Migration_NNN_*.
final class Migration_008_CoursePostTypeRename implements MigrationInterface {

	private const OLD_KEY = 'gg_course';

	private const NEW_KEY = 'ggrove_course';

	public function version(): int {
		return 8;
	}

	public function description(): string {
		return 'Rename the gg_course post type to ggrove_course (wp.org prefix compliance).';
	}

	public function up(): void {
		global $wpdb;

		// Posts. Covers every status including trash and auto-drafts — a
		// trashed course the studio later restores must still be a course.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off migration write.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->posts} SET post_type = %s WHERE post_type = %s",
				self::NEW_KEY,
				self::OLD_KEY
			)
		);

		// Nav menu items pointing at the course archive or a single course
		// store the key in `_menu_item_object`. Missed, the menu entry
		// silently stops resolving — a broken link in the site's navigation.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off migration write.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->postmeta} SET meta_value = %s
				 WHERE meta_key = '_menu_item_object' AND meta_value = %s",
				self::NEW_KEY,
				self::OLD_KEY
			)
		);

		// The rows changed underneath WordPress's object cache; stale entries
		// would keep reporting the old post_type for the rest of this request
		// (and, on a persistent cache, well beyond it).
		wp_cache_flush();

		// The CPT registers a `courses` rewrite slug under a key that just
		// changed. Without this, course permalinks 404 until something else
		// happens to flush.
		delete_option( 'rewrite_rules' );
	}

	public function down(): void {
		// No-op: forward-only. Reverting would re-break .org compliance, and a
		// site that has since created courses under the new key would have
		// them silently reassigned to a key nothing registers.
	}
}
