<?php
/**
 * Initial schema: modules, lessons, enrollments, progress, cohorts.
 *
 * @package GatherGrove\Courses\Support\Migrations
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Support\Migrations;

use GatherGrove\Courses\Support\MigrationInterface;

/**
 * The custom-table half of the Courses entity model (data-model.md §2.5–§2.6;
 * courses-spec-draft.md §2). Course itself is the `gg_course` CPT (see
 * PostTypes\CoursePostType) — open question §10.1 resolved CPT-for-Course,
 * custom-table-for-Lesson because Progress generates millions of rows and the
 * lesson hot path (§8.1) must JOIN, not call WP_Query. `course_id` columns below
 * therefore hold the gg_course post ID.
 *
 * Conventions (ecosystem-conventions.md §4):
 *   - Table prefix:    `wp_gg_courses_`
 *   - Engine:          InnoDB (default; not declared inline)
 *   - Charset:         $wpdb->get_charset_collate()
 *   - Primary key:     BIGINT UNSIGNED AUTO_INCREMENT on every table
 *   - Public id:       UUID v4 as CHAR(36) UNIQUE on externally-addressable tables
 *   - Timestamps:      DATETIME, UTC (not TIMESTAMP — 2038 problem)
 *   - Status enums:    VARCHAR (not MySQL ENUM — painful to alter)
 *   - JSON columns:    LONGTEXT (not MySQL JSON — version-compat floor, may
 *                      migrate at 1.x; always carries an internal "version" key)
 *   - Indexes:         every FK column + the locked hot-path composites (§8.2)
 *
 * Cross-plugin foreign keys (FK by convention — no SQL constraint, the GG
 * pattern):
 *   - `member_id`  → `wp_gg_members.id`  (core-owned; data-model.md §2.1, §6.1).
 *                     Read the table / subscribe to `member.created`; never
 *                     couple to Booking's member service.
 *   - `eligible_class_type_id` → `wp_gg_booking_class_types.id` (Booking-owned).
 *   - `product_id` → `wp_gg_products.id` (core-owned at v2.0; today the
 *                     access_matrix is read off the `product_purchased` event).
 *   - `space_id`   → Communities `wp_gg_communities_spaces.id` (NULL until
 *                     Communities provisions the cohort Space).
 *
 * dbDelta quirks honored throughout:
 *   - Two spaces between `PRIMARY KEY` and `(id)`
 *   - Each CREATE TABLE passed to dbDelta separately
 *   - No `IF NOT EXISTS` (dbDelta handles that)
 *   - Index names explicit (not inline UNIQUE on columns)
 */
// phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps -- Migration filenames follow Migration_NNN_*.
final class Migration_001_InitialSchema implements MigrationInterface {

	public function version(): int {
		return 1;
	}

	public function description(): string {
		return 'Initial schema: modules, lessons, enrollments, progress, cohorts.';
	}

	public function up(): void {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();
		$prefix          = $wpdb->prefix . 'gg_courses_';

		$statements = array(
			$this->modules_table( $prefix, $charset_collate ),
			$this->lessons_table( $prefix, $charset_collate ),
			$this->enrollments_table( $prefix, $charset_collate ),
			$this->progress_table( $prefix, $charset_collate ),
			$this->cohorts_table( $prefix, $charset_collate ),
		);

		// dbDelta() lives in wp-admin/includes/upgrade.php, loaded here beside its call.
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		foreach ( $statements as $sql ) {
			dbDelta( $sql );
		}
	}

	public function down(): void {
		global $wpdb;
		$prefix = $wpdb->prefix . 'gg_courses_';

		// Drop in reverse-dependency order. No SQL FKs declared, but conceptually:
		// progress -> lessons; lessons -> modules; enrollments/cohorts -> course CPT.
		$tables = array( 'progress', 'enrollments', 'lessons', 'modules', 'cohorts' );
		foreach ( $tables as $table ) {
			$full = $prefix . $table;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Rollback of this migration's own tables.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $full ) );
		}
	}

	/**
	 * Modules — a grouping of lessons inside a Course (depth-3 hierarchy, no
	 * nested submodules at MVP — courses-spec §4.1). `course_id` is the
	 * gg_course post ID.
	 */
	private function modules_table( string $prefix, string $charset_collate ): string {
		return "CREATE TABLE {$prefix}modules (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			course_id BIGINT UNSIGNED NOT NULL,
			title VARCHAR(255) NOT NULL,
			position INT NOT NULL DEFAULT 0,
			prerequisite_module_id BIGINT UNSIGNED DEFAULT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'published',
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uuid (uuid),
			KEY course_position_idx (course_id, position),
			KEY status_idx (status)
		) {$charset_collate};";
	}

	/**
	 * Lessons — the atomic learnable unit. The headline Phase-3 table.
	 *
	 * The three handshake columns (`live_session_required`,
	 * `eligible_class_type_id`, `recording_policy`) are the technical surface of
	 * the live-class moat feature (courses-spec §2.2 / §3; data-model §2.5). They
	 * exist from day one so Booking (which already ships the matching
	 * `wp_gg_booking_sessions.course_lesson_id` column) and Courses share a
	 * stable contract — even though the Bridge listener that reads them is wired
	 * lazily (Bridge\AttendanceListener).
	 *
	 * `cohort_position` drives `attendance_relative` drip (§3.4): a lesson with
	 * position N unlocks when the Member attends the cohort session at the same
	 * position.
	 */
	private function lessons_table( string $prefix, string $charset_collate ): string {
		return "CREATE TABLE {$prefix}lessons (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			course_id BIGINT UNSIGNED NOT NULL,
			module_id BIGINT UNSIGNED NOT NULL,
			title VARCHAR(255) NOT NULL,
			position INT NOT NULL DEFAULT 0,
			content_type VARCHAR(20) NOT NULL DEFAULT 'text',
			content_json LONGTEXT,
			estimated_duration_min INT UNSIGNED DEFAULT NULL,
			is_preview TINYINT(1) NOT NULL DEFAULT 0,
			live_session_required TINYINT(1) NOT NULL DEFAULT 0,
			eligible_class_type_id BIGINT UNSIGNED DEFAULT NULL,
			recording_policy VARCHAR(20) NOT NULL DEFAULT 'always_show',
			cohort_position INT UNSIGNED DEFAULT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'published',
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uuid (uuid),
			KEY module_position_idx (module_id, position),
			KEY course_idx (course_id),
			KEY eligible_class_type_idx (eligible_class_type_id),
			KEY status_idx (status)
		) {$charset_collate};";
	}

	/**
	 * Enrollments — Member ↔ Course. `member_id` FKs to the core-owned
	 * `wp_gg_members.id`. `product_id` records the access_matrix Product that
	 * granted the enrollment (read off `gather_grove/product_purchased`);
	 * `cohort_id` is set when the enrollment is cohort-scoped.
	 *
	 * Composite indexes are locked at the 1.0 schema (courses-spec §8.2):
	 * `(member_id, course_id)` for the per-member library, and
	 * `(course_id, status, created_at)` for the course-roster query.
	 */
	private function enrollments_table( string $prefix, string $charset_collate ): string {
		return "CREATE TABLE {$prefix}enrollments (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			member_id BIGINT UNSIGNED NOT NULL,
			course_id BIGINT UNSIGNED NOT NULL,
			cohort_id BIGINT UNSIGNED DEFAULT NULL,
			product_id BIGINT UNSIGNED DEFAULT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'active',
			enrollment_source VARCHAR(40) NOT NULL DEFAULT 'manual',
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uuid (uuid),
			UNIQUE KEY member_course_uq (member_id, course_id),
			KEY course_roster_idx (course_id, status, created_at),
			KEY cohort_idx (cohort_id)
		) {$charset_collate};";
	}

	/**
	 * Progress — Member ↔ Lesson with state. The highest-row-count table; this
	 * is why Lesson is a custom table, not a CPT (§10.1).
	 *
	 * `completion_source` is Courses' internal storage column (`live_session` /
	 * `recording_watched` / `manual`) — distinct from the `completed_via` field
	 * on the `lesson.completed` activity event (activity-events.md §2.1 maps
	 * `live_session → attendance`, `recording_watched → recording`).
	 *
	 * Locked indexes (§8.2): `(member_id, lesson_id)` for the lesson hot path,
	 * `(member_id, completed_at)` for activity/timeline queries.
	 */
	private function progress_table( string $prefix, string $charset_collate ): string {
		return "CREATE TABLE {$prefix}progress (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			member_id BIGINT UNSIGNED NOT NULL,
			lesson_id BIGINT UNSIGNED NOT NULL,
			course_id BIGINT UNSIGNED NOT NULL,
			state VARCHAR(20) NOT NULL DEFAULT 'available',
			completion_source VARCHAR(20) DEFAULT NULL,
			completed_at DATETIME DEFAULT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY member_lesson_uq (member_id, lesson_id),
			KEY member_completed_idx (member_id, completed_at),
			KEY course_idx (course_id)
		) {$charset_collate};";
	}

	/**
	 * Cohorts — a time-boxed group with a curriculum, a session schedule, and a
	 * community Space. First-class entity, not config (data-model §2.6). Booking
	 * reads `session_schedule` (on `gather_grove/cohort_created`) to generate
	 * Sessions; Communities provisions `space_id`.
	 */
	private function cohorts_table( string $prefix, string $charset_collate ): string {
		return "CREATE TABLE {$prefix}cohorts (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			name VARCHAR(200) NOT NULL,
			course_id BIGINT UNSIGNED NOT NULL,
			starts_on DATE DEFAULT NULL,
			ends_on DATE DEFAULT NULL,
			space_id BIGINT UNSIGNED DEFAULT NULL,
			capacity INT UNSIGNED DEFAULT NULL,
			session_schedule LONGTEXT,
			status VARCHAR(20) NOT NULL DEFAULT 'upcoming',
			drip_anchor VARCHAR(20) NOT NULL DEFAULT 'calendar',
			drip_interval_days INT UNSIGNED DEFAULT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uuid (uuid),
			KEY course_status_idx (course_id, status)
		) {$charset_collate};";
	}
}
