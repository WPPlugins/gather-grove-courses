<?php
/**
 * Schema v2: all-access library grants.
 *
 * @package GatherGrove\Courses\Support\Migrations
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Support\Migrations;

use GatherGrove\Courses\Support\MigrationInterface;

/**
 * Adds `wp_gg_courses_library_grants` — the materialized record of a Member's
 * `library_full` all-access entitlement (Appendix A.3).
 *
 * The all-access tier grants the **whole** library with **no per-course
 * enrollment rows**; it is resolved at read time off the Member's active
 * Products. Courses can't query Booking's product storage (decoupling), so it
 * projects the grant from the `access_matrix` it already receives on the
 * `gather_grove/product_purchased` event (ADR 0003 §2 — depend on the JSON
 * contract, never the storage) and clears it when the purchase's access ends
 * (`gather_grove/product/access_ended`; `product_refunded` on older Booking).
 * This table is that projection; `AccessPolicy` / `LibraryService` read it via
 * the `gather_grove/courses/member_has_library_access` resolver.
 *
 * Keyed by `(member_id, product_id)` so multiple all-access Products are tracked
 * independently — refunding one doesn't revoke access another still grants. This
 * is purely additive to the 1.0 schema (a new table, not a change to a frozen
 * one), so it needs no schema ADR.
 *
 * dbDelta conventions match Migration_001 (two spaces before `(id)`, explicit
 * index names, charset_collate, UTC DATETIME).
 */
// phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps -- Migration filenames follow Migration_NNN_*.
final class Migration_002_LibraryGrants implements MigrationInterface {

	public function version(): int {
		return 2;
	}

	public function description(): string {
		return 'All-access library grants table (library_full tier projection).';
	}

	public function up(): void {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();
		$table           = $wpdb->prefix . 'gg_courses_library_grants';

		// dbDelta() lives in wp-admin/includes/upgrade.php, loaded here beside its call.
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta(
			"CREATE TABLE {$table} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				member_id BIGINT UNSIGNED NOT NULL,
				product_id BIGINT UNSIGNED NOT NULL,
				status VARCHAR(20) NOT NULL DEFAULT 'active',
				created_at DATETIME NOT NULL,
				updated_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY member_product_uq (member_id, product_id),
				KEY member_status_idx (member_id, status)
			) {$charset_collate};"
		);
	}

	public function down(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'gg_courses_library_grants';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
	}
}
