<?php
/**
 * Schema v7: issued completion certificates (ADR 0011).
 *
 * @package GatherGrove\Courses\Support\Migrations
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Support\Migrations;

use GatherGrove\Courses\Support\MigrationInterface;

/**
 * The credential schema (ADR 0011 §3). One greenfield table, additive.
 *
 * `wp_gg_courses_certificates` — one row per (Member, course) completion
 * credential. The row IS the credential: `member_name` / `course_title` /
 * `instructor_name` are **snapshotted at issuance** so later renames never
 * rewrite what was attested, and `uuid` is the public verification handle
 * (courses-spec §9 — possession of the unguessable UUID is the access grant).
 * `UNIQUE (member_id, course_id)` makes issuance idempotent: a re-completion
 * returns the existing credential instead of minting a duplicate.
 *
 * `pdf_url` is the reserved seam for a future real PDF pipeline and **stays
 * NULL at 1.0** — certificates render as print-optimized HTML (ADR 0011 §2);
 * frontends must treat it as optional forever.
 *
 * `completed_at` is the course-completion moment (supplied by the completion
 * call); `issued_at` is when the row was minted — identical for live
 * completions, distinct for lazy-backfilled credentials (ADR 0011 open
 * decision 4).
 *
 * The spec-named `wp_gg_courses_cert_templates` table is deliberately NOT
 * created here — it backs the 1.1+ designer editor and lands with the editor
 * that writes it (ADR 0011 §6). At 1.0 `template` is a file slug into
 * `templates/certificates/`.
 *
 * House style mirrors Migration_001/_006: UUID `CHAR(36)` on the
 * externally-addressable table, `VARCHAR` enum-ish columns (never MySQL ENUM),
 * UTC `DATETIME` timestamps, explicit index names, FK by convention (no SQL
 * constraints), two spaces before `PRIMARY KEY (id)`.
 */
// phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps -- Migration filenames follow Migration_NNN_*.
final class Migration_007_CertificateSchema implements MigrationInterface {

	public function version(): int {
		return 7;
	}

	public function description(): string {
		return 'Certificates: issued completion credentials (ADR 0011).';
	}

	public function up(): void {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();
		$prefix          = $wpdb->prefix . 'gg_courses_';

		// dbDelta() lives in wp-admin/includes/upgrade.php, loaded here beside its call.
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $this->certificates_table( $prefix, $charset_collate ) );
	}

	public function down(): void {
		global $wpdb;
		$full = $wpdb->prefix . 'gg_courses_certificates';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $full ) );
	}

	/**
	 * Issued certificates — `member_cert_idx` drives the My Achievements list
	 * (a Member's credentials, newest first).
	 */
	private function certificates_table( string $prefix, string $charset_collate ): string {
		return "CREATE TABLE {$prefix}certificates (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			member_id BIGINT UNSIGNED NOT NULL,
			course_id BIGINT UNSIGNED NOT NULL,
			member_name VARCHAR(190) NOT NULL DEFAULT '',
			course_title VARCHAR(190) NOT NULL DEFAULT '',
			instructor_name VARCHAR(190) NOT NULL DEFAULT '',
			template VARCHAR(40) NOT NULL DEFAULT 'classic',
			completed_at DATETIME NOT NULL,
			issued_at DATETIME NOT NULL,
			pdf_url VARCHAR(255) DEFAULT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uuid (uuid),
			UNIQUE KEY member_course_uq (member_id, course_id),
			KEY member_cert_idx (member_id, issued_at)
		) {$charset_collate};";
	}
}
