<?php
/**
 * Schema v6: the per-lesson quiz layer — quizzes, questions, attempts (ADR 0010).
 *
 * @package GatherGrove\Courses\Support\Migrations
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Support\Migrations;

use GatherGrove\Courses\Support\MigrationInterface;

/**
 * The assessment schema (ADR 0010 §5). Three greenfield tables, all additive —
 * nothing in frozen data-model.md §2.5–§2.6 is touched (the `quiz` value-set
 * extension to `progress.completion_source` needs no column change; it stays
 * `VARCHAR(20)`). A quiz is *attached to* a Lesson (one max), never a Lesson
 * `content_type`: the player renders the lesson body as today and appends the
 * quiz block.
 *
 *   1. `wp_gg_courses_quizzes` — one row per assessed Lesson. `UNIQUE (lesson_id)`
 *      is the spec's "one quiz per Lesson maximum". `pass_threshold` is an integer
 *      percent; `retry_policy` is `unlimited|limited|single` with `max_attempts`
 *      meaningful only for `limited`.
 *
 *   2. `wp_gg_courses_questions` — the ordered questions of a quiz. `options_json`
 *      holds the choices *and their correct flags* — it is **server-side only**;
 *      the correct answers never reach the client (ADR 0010 §4 / §9). `type` is
 *      `multiple_choice|multi_select|true_false|fill_blank|essay`.
 *
 *   3. `wp_gg_courses_quiz_attempts` — one row per (Member, quiz, attempt number).
 *      The `UNIQUE (member_id, quiz_id, attempt_number)` key is the §9 anti-cheat
 *      slot *and* where the LearnDash migrator's imported scores land (one
 *      synthetic `graded` attempt per member/quiz). `answers_json` is the whole
 *      member response set as a versioned blob — the hot path is always
 *      "load/grade one attempt", so answers are not normalized into their own
 *      table (ADR 0010 §5, alternatives).
 *
 * House style mirrors Migration_001: UUID `CHAR(36)` on the externally-addressable
 * tables, `VARCHAR` status/enum columns (never MySQL ENUM), `LONGTEXT` JSON with an
 * internal `version` key, UTC `DATETIME` timestamps, explicit index names, FK by
 * convention (no SQL constraints). Each CREATE TABLE is passed to dbDelta
 * separately; two spaces before `PRIMARY KEY (id)`.
 *
 * `course_id` is denormalized onto every table (it is derivable via the lesson)
 * because grading and the attempt reads route through {@see \GatherGrove\Courses\Progress\CompletionService}
 * which is keyed on `course_id`, and the essay grading queue filters cross-course
 * on it — carrying it avoids a lessons JOIN on the hot path.
 */
// phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps -- Migration filenames follow Migration_NNN_*.
final class Migration_006_QuizSchema implements MigrationInterface {

	public function version(): int {
		return 6;
	}

	public function description(): string {
		return 'Quiz layer: quizzes, questions, quiz_attempts (ADR 0010).';
	}

	public function up(): void {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();
		$prefix          = $wpdb->prefix . 'gg_courses_';

		$statements = array(
			$this->quizzes_table( $prefix, $charset_collate ),
			$this->questions_table( $prefix, $charset_collate ),
			$this->attempts_table( $prefix, $charset_collate ),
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

		// Reverse-dependency order (by convention; no SQL FKs declared):
		// attempts -> quizzes; questions -> quizzes.
		$tables = array( 'quiz_attempts', 'questions', 'quizzes' );
		foreach ( $tables as $table ) {
			$full = $prefix . $table;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Rollback of this migration's own tables.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $full ) );
		}
	}

	/**
	 * Quizzes — one per assessed Lesson (`UNIQUE (lesson_id)` enforces the spec's
	 * one-max). `pass_threshold` is a percent (0–100); `passed = score >= threshold`
	 * is computed at grade time, not stored here. `retry_policy` /`max_attempts`
	 * bound how many attempts a Member may make (ADR 0010 open decision 2).
	 */
	private function quizzes_table( string $prefix, string $charset_collate ): string {
		return "CREATE TABLE {$prefix}quizzes (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			lesson_id BIGINT UNSIGNED NOT NULL,
			course_id BIGINT UNSIGNED NOT NULL,
			title VARCHAR(255) NOT NULL DEFAULT '',
			pass_threshold INT NOT NULL DEFAULT 70,
			retry_policy VARCHAR(20) NOT NULL DEFAULT 'unlimited',
			max_attempts INT UNSIGNED DEFAULT NULL,
			shuffle TINYINT(1) NOT NULL DEFAULT 0,
			status VARCHAR(20) NOT NULL DEFAULT 'published',
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uuid (uuid),
			UNIQUE KEY lesson_uq (lesson_id),
			KEY course_idx (course_id),
			KEY status_idx (status)
		) {$charset_collate};";
	}

	/**
	 * Questions — the ordered items of a quiz. `options_json` carries the choices
	 * and their correct flags and lives **server-side only** — correct answers are
	 * never serialized to the client (ADR 0010 §4). `points` is per-question
	 * (multi-select is all-or-nothing per question at MVP — open decision 1).
	 * `KEY (quiz_id, position)` drives the ordered render/grade read.
	 */
	private function questions_table( string $prefix, string $charset_collate ): string {
		return "CREATE TABLE {$prefix}questions (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			quiz_id BIGINT UNSIGNED NOT NULL,
			type VARCHAR(20) NOT NULL DEFAULT 'multiple_choice',
			prompt TEXT NOT NULL,
			options_json LONGTEXT,
			points INT NOT NULL DEFAULT 1,
			position INT NOT NULL DEFAULT 0,
			status VARCHAR(20) NOT NULL DEFAULT 'published',
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uuid (uuid),
			KEY quiz_position_idx (quiz_id, position)
		) {$charset_collate};";
	}

	/**
	 * Quiz attempts — one row per (Member, quiz, attempt number). The
	 * `UNIQUE (member_id, quiz_id, attempt_number)` key is the §9 anti-cheat slot
	 * and the LearnDash migrator's landing slot. `state` is `graded|pending_review`
	 * (a quiz with any essay question parks in `pending_review` until an instructor
	 * grades it). `answers_json` is the versioned member-response blob.
	 *
	 * `KEY (state, course_id)` drives the cross-course "Needs grading" queue
	 * (ADR 0010 §7); `KEY (member_id, quiz_id)` drives the attempts-list read.
	 */
	private function attempts_table( string $prefix, string $charset_collate ): string {
		return "CREATE TABLE {$prefix}quiz_attempts (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			quiz_id BIGINT UNSIGNED NOT NULL,
			member_id BIGINT UNSIGNED NOT NULL,
			course_id BIGINT UNSIGNED NOT NULL,
			attempt_number INT UNSIGNED NOT NULL DEFAULT 1,
			score INT DEFAULT NULL,
			passed TINYINT(1) NOT NULL DEFAULT 0,
			state VARCHAR(20) NOT NULL DEFAULT 'graded',
			answers_json LONGTEXT,
			started_at DATETIME DEFAULT NULL,
			submitted_at DATETIME DEFAULT NULL,
			graded_at DATETIME DEFAULT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uuid (uuid),
			UNIQUE KEY member_quiz_attempt_uq (member_id, quiz_id, attempt_number),
			KEY grading_queue_idx (state, course_id),
			KEY member_quiz_idx (member_id, quiz_id)
		) {$charset_collate};";
	}
}
