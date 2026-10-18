<?php
/**
 * Migration 013 — which purchase granted an enrollment (access & money B3).
 *
 * @package GatherGrove\Courses\Support\Migrations
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Support\Migrations;

use GatherGrove\Courses\Support\MigrationInterface;

defined( 'ABSPATH' ) || exit;

// phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps -- Migration filenames follow Migration_NNN_*.

/**
 * `wp_gg_courses_enrollment_grants` — one row per (enrollment, purchase): the
 * Booking purchase (`gg_client_packages.id`, the `client_package_id` of
 * `gather_grove/product/access_ended`) that gave a member their place.
 *
 * ## Why a table, not a column on enrollments
 *
 * `member_course_uq` allows ONE enrollment row per member and course, but a
 * member can hold that course through several purchases at once: the same
 * pack bought twice, or two packs that both include it. Ending one purchase
 * must leave the place standing while another still grants it (access & money
 * spec $-15), so the link is many-to-one. Purely additive — a new table, no
 * frozen column touched.
 *
 * No `member_id` column: a grant hangs off its enrollment, so a member merge
 * that moves the enrollment carries its grants with it. `status` is `active`
 * until the purchase's access ends, then `ended`; the row is kept as history.
 * Rows written before 1.48.4 do not exist — RefundListener falls back to the
 * product the enrollment names for those.
 */
final class Migration_013_EnrollmentGrants implements MigrationInterface {

	public function version(): int {
		return 13;
	}

	public function description(): string {
		return 'Enrollment grants: which Booking purchase granted each enrollment (access & money B3).';
	}

	public function up(): void {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();
		$prefix          = $wpdb->prefix . 'gg_courses_';

		// dbDelta() lives in wp-admin/includes/upgrade.php, loaded here beside its call.
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $this->grants_table( $prefix, $charset_collate ) );
	}

	public function down(): void {
		global $wpdb;
		$full = $wpdb->prefix . 'gg_courses_enrollment_grants';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $full ) );
	}

	private function grants_table( string $prefix, string $charset_collate ): string {
		return "CREATE TABLE {$prefix}enrollment_grants (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			enrollment_id BIGINT UNSIGNED NOT NULL,
			client_package_id BIGINT UNSIGNED NOT NULL,
			product_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			status VARCHAR(20) NOT NULL DEFAULT 'active',
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY enrollment_purchase_uq (enrollment_id, client_package_id),
			KEY purchase_status_idx (client_package_id, status)
		) {$charset_collate};";
	}
}
