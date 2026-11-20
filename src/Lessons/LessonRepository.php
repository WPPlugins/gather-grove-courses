<?php
/**
 * Lesson reads.
 *
 * @package GatherGrove\Courses\Lessons
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Lessons;

use GatherGrove\Courses\Support\IdSet;
use wpdb;

/**
 * Read access to `wp_gg_courses_lessons`. Phase 3 ships the reads the attendance
 * bridge needs; full CRUD lands with the course builder.
 */
final class LessonRepository {

	/**
	 * Fully-qualified table name (`{$wpdb->prefix}gg_courses_lessons`).
	 *
	 * @var string
	 */
	private string $table;

	public function __construct( private readonly wpdb $wpdb ) {
		$this->table = $wpdb->prefix . 'gg_courses_lessons';
	}

	/**
	 * Flat gate-relevant fields for every published lesson in a course, ordered by
	 * module then position. The single batch read behind
	 * {@see \GatherGrove\Courses\Gating\LessonGate::evaluate_course()} — so painting
	 * a whole course's lock state is O(1) queries, not O(lessons).
	 *
	 * `cohort_position` is the drip step (week N); `live_session_required` marks the
	 * live-class anchor whose completion signals the Member "reached" that position
	 * (ADR 0009 §3 — attendance *or* recording-watch both complete it, so both unlock
	 * that week's on-demand siblings, with no second keying mechanism).
	 *
	 * @return list<array{id:int, module_id:int, position:int, is_preview:int, live_session_required:int, cohort_position:?int}>
	 */
	public function gate_rows( int $course_id ): array {
		// 🚨 **One rule for "is this lesson live", in all four readers.**
		// `course_outline()` has always joined module status, so a drafted
		// module's lessons vanished from the player nav — while this method
		// and `published_lesson_count()` kept them, keying off the LESSON's
		// status and the course id only. A studio drafting "Module 4 — coming
		// soon" with three published lessons inside left every member's
		// denominator at 12 with 9 reachable: the ring capped at 75%,
		// `course_completed` never fired and nobody got a certificate. Worse,
		// `LessonGate::module_complete()` still required those three invisible
		// lessons, so any module gated behind Module 4 was locked forever with
		// a message pointing at a module the member cannot see. With the join
		// here, a drafted module has no rows, `module_complete()` finds an
		// empty list and reads it as complete — which is the right answer: a
		// module nobody can reach cannot be a barrier.
		//
		// ⚠ A LEFT JOIN, deliberately. The rule being fixed is about a module
		// that exists and is DRAFTED; a lesson whose module row is missing
		// entirely is a data anomaly, not an authoring decision, and an INNER
		// JOIN would silently drop it from both the gate and the denominator —
		// which for a course made entirely of such lessons means a denominator
		// of zero and completion that can never fire. Narrow the change to the
		// bug.
		$wpdb = $this->wpdb;

		$modules_table = $wpdb->prefix . 'gg_courses_modules';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; tables from a constructor-set property and a trusted internal value; values parameterized.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT l.id, l.module_id, l.position, l.is_preview, l.live_session_required, l.cohort_position'
					. ' FROM %i l LEFT JOIN %i m ON m.id = l.module_id'
					. ' WHERE l.course_id = %d AND l.status = %s'
					. ' AND ( m.id IS NULL OR m.status = %s )'
					. ' ORDER BY l.module_id ASC, l.position ASC, l.id ASC',
				$this->table,
				$modules_table,
				$course_id,
				'published',
				'published'
			),
			ARRAY_A
		);

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'id'                    => (int) $row['id'],
				'module_id'             => (int) $row['module_id'],
				'position'              => (int) $row['position'],
				'is_preview'            => (int) $row['is_preview'],
				'live_session_required' => (int) $row['live_session_required'],
				'cohort_position'       => null === $row['cohort_position'] ? null : (int) $row['cohort_position'],
			);
		}

		return $out;
	}

	/**
	 * Fetch the handshake-relevant fields for a lesson, or null if absent.
	 *
	 * @return array{id:int, course_id:int, live_session_required:int}|null
	 */
	public function find_handshake_fields( int $lesson_id ): ?array {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository wraps direct DB access; table from a constructor-set property; id parameterized.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, course_id, live_session_required FROM %i WHERE id = %d LIMIT 1', $this->table, $lesson_id ), ARRAY_A );

		if ( ! is_array( $row ) ) {
			return null;
		}

		return array(
			'id'                    => (int) $row['id'],
			'course_id'             => (int) $row['course_id'],
			'live_session_required' => (int) $row['live_session_required'],
		);
	}

	/**
	 * Fetch a single published lesson with the columns the player renders. Returns
	 * null for an absent or non-published lesson (the player never renders drafts).
	 *
	 * @return array{id:int, uuid:string, course_id:int, module_id:int, title:string, position:int, content_type:string, content_json:?string, estimated_duration_min:?int, is_preview:int, live_session_required:int, recording_policy:string}|null
	 */
	public function find( int $lesson_id ): ?array {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository wraps direct DB access; table from a constructor-set property; id parameterized.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, uuid, course_id, module_id, title, position, content_type, content_json, estimated_duration_min, is_preview, live_session_required, recording_policy FROM %i WHERE id = %d AND status = %s LIMIT 1', $this->table, $lesson_id, 'published' ), ARRAY_A );

		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	/**
	 * Minimal lesson lookup **regardless of status** — for builder mutations that
	 * must operate on drafts (which the published-only {@see self::find()} hides).
	 *
	 * @return array{id:int, course_id:int, module_id:int, content_type:string, status:string}|null
	 */
	public function find_any_status( int $lesson_id ): ?array {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; id parameterized.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, course_id, module_id, content_type, status FROM %i WHERE id = %d LIMIT 1', $this->table, $lesson_id ), ARRAY_A );

		if ( ! is_array( $row ) ) {
			return null;
		}

		return array(
			'id'           => (int) $row['id'],
			'course_id'    => (int) $row['course_id'],
			'module_id'    => (int) $row['module_id'],
			'content_type' => (string) $row['content_type'],
			'status'       => (string) $row['status'],
		);
	}

	/**
	 * Resolve a published lesson by its public UUID — the player addresses lessons
	 * by UUID in the `?lesson=` query var so internal IDs never leak into URLs.
	 *
	 * @return array{id:int, uuid:string, course_id:int, module_id:int, title:string, position:int, content_type:string, content_json:?string, estimated_duration_min:?int, is_preview:int, live_session_required:int, recording_policy:string}|null
	 */
	public function find_by_uuid( string $uuid ): ?array {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository wraps direct DB access; table from a constructor-set property; uuid parameterized.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, uuid, course_id, module_id, title, position, content_type, content_json, estimated_duration_min, is_preview, live_session_required, recording_policy FROM %i WHERE uuid = %s AND status = %s LIMIT 1', $this->table, $uuid, 'published' ), ARRAY_A );

		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	/**
	 * The ordered course outline the player nav renders: published modules in
	 * `position` order, each with its published lessons in `position` order. Only
	 * the light columns the nav needs — never `content_json` (kept off the outline
	 * query so the sidebar stays cheap; §8.1 lesson-page hot path).
	 *
	 * Two ordered reads (modules, then lessons) stitched in PHP — clearer than a
	 * JOIN with manual de-duplication, and both reads hit the locked composite
	 * indexes (`course_position_idx`, `module_position_idx` — §8.2).
	 *
	 * @return list<array{id:int, uuid:string, title:string, position:int, lessons:list<array{id:int, uuid:string, title:string, position:int, content_type:string, estimated_duration_min:?int, is_preview:int}>}>
	 */
	/**
	 * Outlines for many courses in two queries rather than two per course.
	 *
	 * @param list<int> $course_ids
	 *
	 * @return array<int, list<array<string, mixed>>> course_id => outline.
	 */
	public function course_outlines( array $course_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $course_ids ), static fn ( int $id ): bool => $id > 0 ) ) );
		if ( array() === $ids ) {
			return array();
		}

		$wpdb          = $this->wpdb;
		$modules_table = $wpdb->prefix . 'gg_courses_modules';
		$set           = IdSet::of( $ids );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table is a trusted internal value.
		$module_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, course_id, uuid, title, position FROM %i WHERE course_id BETWEEN %d AND %d AND course_id REGEXP %s AND status = %s ORDER BY course_id ASC, position ASC, id ASC',
				$modules_table,
				$set['min'],
				$set['max'],
				$set['pattern'],
				'published'
			),
			ARRAY_A
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property.
		$lesson_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, uuid, module_id, course_id, title, position, content_type, estimated_duration_min, is_preview FROM %i WHERE course_id BETWEEN %d AND %d AND course_id REGEXP %s AND status = %s ORDER BY module_id ASC, position ASC, id ASC',
				$this->table,
				$set['min'],
				$set['max'],
				$set['pattern'],
				'published'
			),
			ARRAY_A
		);

		$lessons_by_module = array();
		foreach ( is_array( $lesson_rows ) ? $lesson_rows : array() as $row ) {
			$lessons_by_module[ (int) $row['module_id'] ][] = array(
				'id'                     => (int) $row['id'],
				'uuid'                   => (string) $row['uuid'],
				'title'                  => (string) $row['title'],
				'position'               => (int) $row['position'],
				'content_type'           => (string) $row['content_type'],
				'estimated_duration_min' => null !== $row['estimated_duration_min'] ? (int) $row['estimated_duration_min'] : null,
				'is_preview'             => (int) $row['is_preview'],
			);
		}

		$out = array_fill_keys( $ids, array() );
		foreach ( is_array( $module_rows ) ? $module_rows : array() as $module ) {
			$module_id           = (int) $module['id'];
			$course_id           = (int) $module['course_id'];
			$out[ $course_id ][] = array(
				'id'       => $module_id,
				'uuid'     => (string) $module['uuid'],
				'title'    => (string) $module['title'],
				'position' => (int) $module['position'],
				'lessons'  => $lessons_by_module[ $module_id ] ?? array(),
			);
		}

		return $out;
	}

	public function course_outline( int $course_id ): array {
		$wpdb          = $this->wpdb;
		$modules_table = $wpdb->prefix . 'gg_courses_modules';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table is a trusted internal value; values parameterized.
		$module_rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, uuid, title, position FROM %i WHERE course_id = %d AND status = %s ORDER BY position ASC, id ASC', $modules_table, $course_id, 'published' ), ARRAY_A );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; values parameterized.
		$lesson_rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, uuid, module_id, title, position, content_type, estimated_duration_min, is_preview FROM %i WHERE course_id = %d AND status = %s ORDER BY module_id ASC, position ASC, id ASC', $this->table, $course_id, 'published' ), ARRAY_A );

		$lessons_by_module = array();
		foreach ( is_array( $lesson_rows ) ? $lesson_rows : array() as $row ) {
			$lessons_by_module[ (int) $row['module_id'] ][] = array(
				'id'                     => (int) $row['id'],
				'uuid'                   => (string) $row['uuid'],
				'title'                  => (string) $row['title'],
				'position'               => (int) $row['position'],
				'content_type'           => (string) $row['content_type'],
				'estimated_duration_min' => null !== $row['estimated_duration_min'] ? (int) $row['estimated_duration_min'] : null,
				'is_preview'             => (int) $row['is_preview'],
			);
		}

		$outline = array();
		foreach ( is_array( $module_rows ) ? $module_rows : array() as $module ) {
			$module_id = (int) $module['id'];
			$outline[] = array(
				'id'       => $module_id,
				'uuid'     => (string) $module['uuid'],
				'title'    => (string) $module['title'],
				'position' => (int) $module['position'],
				'lessons'  => $lessons_by_module[ $module_id ] ?? array(),
			);
		}

		return $outline;
	}

	/**
	 * All lessons in a course **regardless of status** (drafts included), with full
	 * content — the builder's read. Ordered by module then position so the editor
	 * outline matches the player. The player's `course_outline()` deliberately omits
	 * drafts and content_json; this is the authoring counterpart.
	 *
	 * @return list<array{id:int, uuid:string, course_id:int, module_id:int, title:string, position:int, content_type:string, content_json:?string, estimated_duration_min:?int, is_preview:int, live_session_required:int, recording_policy:string}>
	 */
	public function for_builder( int $course_id ): array {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; value parameterized.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, uuid, course_id, module_id, title, position, content_type, content_json, estimated_duration_min, is_preview, live_session_required, recording_policy, cohort_position FROM %i WHERE course_id = %d ORDER BY module_id ASC, position ASC, id ASC', $this->table, $course_id ), ARRAY_A );

		return array_map( array( $this, 'hydrate' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Raw `content_json` of every published lesson in a course, keyed by lesson
	 * id — the Resource Library's read (1.23.0), which needs each lesson's
	 * file/materials blocks without the rest of the row. Published only: a
	 * draft lesson's handouts are not a member's to see.
	 *
	 * @return array<int, string|null>
	 */
	/**
	 * Might any published lesson in this course carry a lesson file — a
	 * Materials block or a File block (v2 `"type":"file"`, v1 `"file":{…}`)?
	 * Exactly the two block types {@see \GatherGrove\Courses\Resources\ResourceLibrary}
	 * lists when a course includes lesson files.
	 *
	 * 🐛 Until this probed for `"file"` too, a course whose only lesson
	 * downloads were File blocks never showed its Resources tab, although the
	 * library itself listed them.
	 *
	 * 🚨 **A cheap negative, so the expensive read is not the default.**
	 * `published_contents()` pulls every published lesson's `content_json` — a
	 * LONGTEXT column — for the whole course, and the player was calling it on
	 * EVERY lesson view through `ResourceLibrary::for_course()`, only to learn
	 * whether to draw a Resources tab. On a 15-lesson course with 8 KB bodies
	 * that is ~120 KB off the wire and 15 `json_decode` + sanitize passes per
	 * page view; a 60-lesson flagship course with galleries reaches a megabyte.
	 * It was the only part of the player render that scaled with course size,
	 * on the plugin's hottest page.
	 *
	 * ⚠ A `LIKE` on a substring, so it is a FILTER and not an answer. It can
	 * say "maybe" for a lesson that merely mentions the word, and the caller
	 * must still assemble the real library to be sure — but it can never say
	 * "no" when there is something, which is the direction that matters. The
	 * common case (a course with no lesson attachments at all) becomes one
	 * bounded query instead of the whole course's content.
	 */
	public function has_published_lesson_files( int $course_id ): bool {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; values parameterized.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT 1 FROM %i WHERE course_id = %d AND status = %s AND ( content_json LIKE %s OR content_json LIKE %s ) LIMIT 1',
				$this->table,
				$course_id,
				'published',
				'%' . $wpdb->esc_like( 'materials' ) . '%',
				// Quoted, as JSON writes a key or a value — prose saying "file"
				// is stored escaped (\"file\") and does not match.
				'%' . $wpdb->esc_like( '"file"' ) . '%'
			)
		);

		return null !== $found;
	}

	/**
	 * Might any published lesson in this course carry a block marked "Also show
	 * in Resources" (`in_resources`)?
	 *
	 * The same cheap-negative `LIKE` probe as {@see self::has_published_lesson_files()},
	 * for the same reason — and with the same caveat: "maybe" is not "yes", so
	 * the caller still assembles the real library before drawing anything. The
	 * key is matched quoted, as `wp_json_encode()` writes it, so a lesson whose
	 * prose merely says "in resources" does not count.
	 */
	public function has_published_in_resources( int $course_id ): bool {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; values parameterized.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT 1 FROM %i WHERE course_id = %d AND status = %s AND content_json LIKE %s LIMIT 1',
				$this->table,
				$course_id,
				'published',
				'%' . $wpdb->esc_like( '"in_resources"' ) . '%'
			)
		);

		return null !== $found;
	}

	/**
	 * Changes whenever any lesson is added, removed or edited: the cache key
	 * for things derived from every lesson's content ({@see LessonMediaPrivacy}).
	 */
	public function content_stamp(): string {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS n, MAX(updated_at) AS t, MAX(id) AS m FROM %i', $this->table ), ARRAY_A );

		return is_array( $row ) ? (string) $row['n'] . '|' . (string) $row['t'] . '|' . (string) $row['m'] : '';
	}

	/**
	 * Every lesson with a body, across all courses and statuses — the rows
	 * {@see MediaUsage} scans to answer "which lessons use this file?".
	 *
	 * One query per request, however many attachments the Media Library
	 * grid asks about; a studio's lesson table is tens to low hundreds of
	 * rows. Drafts are included on purpose: deleting a file out from under a
	 * lesson that is about to be published breaks it just the same.
	 *
	 * @return list<array{id:int, course_id:int, title:string, status:string, content_json:string}>
	 */
	public function media_scan_rows(): array {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, course_id, title, status, content_json FROM %i WHERE content_json IS NOT NULL ORDER BY course_id ASC, id ASC', $this->table ), ARRAY_A );

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'id'           => (int) $row['id'],
				'course_id'    => (int) $row['course_id'],
				'title'        => (string) $row['title'],
				'status'       => (string) $row['status'],
				'content_json' => (string) $row['content_json'],
			);
		}

		return $out;
	}

	public function published_contents( int $course_id ): array {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; values parameterized.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, content_json FROM %i WHERE course_id = %d AND status = %s', $this->table, $course_id, 'published' ), ARRAY_A );

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (int) $row['id'] ] = null !== $row['content_json'] ? (string) $row['content_json'] : null;
		}

		return $out;
	}

	/**
	 * Count of published lessons in a course — the denominator for the course
	 * progress ring and the course-completion check (CompletionService).
	 */
	/**
	 * Published lesson counts for many courses at once.
	 *
	 * 🚨 **The library ran the single-course version once per card.** Together
	 * with a `get_post()`, a completed count, an outline (two queries) and a
	 * completed map, a course card cost six queries — so a member enrolled in
	 * twelve courses paid ~72 to draw one grid, and an all-access member paid
	 * ~241 for a forty-course catalog, three times over on a page carrying the
	 * hero widget and the dock switcher as well.
	 *
	 * Same rule as {@see published_lesson_count()}: a lesson in a drafted
	 * module is not reachable and must not be counted.
	 *
	 * @param list<int> $course_ids
	 *
	 * @return array<int, int> course_id => count, for courses with any.
	 */
	public function published_lesson_counts( array $course_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $course_ids ), static fn ( int $id ): bool => $id > 0 ) ) );
		if ( array() === $ids ) {
			return array();
		}

		$wpdb          = $this->wpdb;
		$modules_table = $wpdb->prefix . 'gg_courses_modules';
		$set           = IdSet::of( $ids );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; tables from a constructor-set property and a trusted internal value.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT l.course_id, COUNT(*) AS total FROM %i l LEFT JOIN %i m ON m.id = l.module_id WHERE l.course_id BETWEEN %d AND %d AND l.course_id REGEXP %s AND l.status = %s AND ( m.id IS NULL OR m.status = %s ) GROUP BY l.course_id',
				$this->table,
				$modules_table,
				$set['min'],
				$set['max'],
				$set['pattern'],
				'published',
				'published'
			),
			ARRAY_A
		);

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (int) $row['course_id'] ] = (int) $row['total'];
		}

		return $out;
	}

	public function published_lesson_count( int $course_id ): int {
		// The same rule {@see gate_rows()} states: a lesson in a drafted module
		// is not reachable, so it must not sit in the completion denominator.
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; values parameterized.
		$modules_table = $wpdb->prefix . 'gg_courses_modules';

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i l LEFT JOIN %i m ON m.id = l.module_id'
					. ' WHERE l.course_id = %d AND l.status = %s'
					. ' AND ( m.id IS NULL OR m.status = %s )',
				$this->table,
				$modules_table,
				$course_id,
				'published',
				'published'
			)
		);
	}

	/**
	 * Resolve a GG lesson id from the LearnDash lesson/topic it was imported from,
	 * scoped to a course (the `source_ld_id` ledger written at import — Arc 2b).
	 * Returns 0 when no imported lesson carries that source id. Lets the people
	 * backfill map a completed LearnDash step to its GG lesson row.
	 */
	public function find_id_by_source( int $course_id, int $ld_step_id ): int {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; values parameterized.
		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE course_id = %d AND source_ld_id = %d LIMIT 1', $this->table, $course_id, $ld_step_id ) );

		return null === $id ? 0 : (int) $id;
	}

	/**
	 * Create a lesson appended to the end of a module. Returns the new row id, or
	 * 0 on failure. Content is set later via {@see self::update()}.
	 */
	public function create( int $course_id, int $module_id, string $title ): int {
		$wpdb = $this->wpdb;
		$now  = gmdate( 'Y-m-d H:i:s' );

		$ok = $wpdb->insert(
			$this->table,
			array(
				'uuid'         => wp_generate_uuid4(),
				'course_id'    => $course_id,
				'module_id'    => $module_id,
				'title'        => $title,
				'position'     => $this->next_position( $module_id ),
				'content_type' => 'text',
				'status'       => 'published',
				'created_at'   => $now,
				'updated_at'   => $now,
			),
			array( '%s', '%d', '%d', '%s', '%d', '%s', '%s', '%s', '%s' )
		);

		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Update mutable lesson fields. Only the keys present are written — the builder
	 * PATCHes title/content separately from reorder. `content_json` is expected
	 * pre-sanitized (the controller sanitizes per content type before storing).
	 *
	 * @param array{title?:string, content_type?:string, content_json?:?string, estimated_duration_min?:?int, is_preview?:int, live_session_required?:int, recording_policy?:string, position?:int, module_id?:int, status?:string, source_ld_id?:int, cohort_position?:?int} $fields
	 */
	public function update( int $lesson_id, array $fields ): bool {
		$wpdb    = $this->wpdb;
		$columns = array(
			'title'                  => '%s',
			'content_type'           => '%s',
			'content_json'           => '%s',
			'estimated_duration_min' => '%d',
			'is_preview'             => '%d',
			'live_session_required'  => '%d',
			'recording_policy'       => '%s',
			'position'               => '%d',
			'module_id'              => '%d',
			'status'                 => '%s',
			'source_ld_id'           => '%d',
			// The drip step (week N) the gate releases this lesson at (ADR 0009 §3).
			'cohort_position'        => '%d',
		);

		$data    = array();
		$formats = array();
		foreach ( $columns as $key => $format ) {
			if ( array_key_exists( $key, $fields ) ) {
				$data[ $key ] = $fields[ $key ];
				$formats[]    = $format;
			}
		}
		if ( array() === $data ) {
			return false;
		}

		$data['updated_at'] = gmdate( 'Y-m-d H:i:s' );
		$formats[]          = '%s';

		$updated = $wpdb->update( $this->table, $data, array( 'id' => $lesson_id ), $formats, array( '%d' ) );

		return false !== $updated;
	}

	/**
	 * Delete a single lesson row.
	 */
	public function delete( int $lesson_id ): bool {
		$wpdb    = $this->wpdb;
		$deleted = $wpdb->delete( $this->table, array( 'id' => $lesson_id ), array( '%d' ) );

		return is_int( $deleted ) && $deleted > 0;
	}

	/**
	 * Delete every lesson in a module — the cascade the builder runs before
	 * deleting the module itself. Returns the number of rows removed.
	 */
	/**
	 * Every lesson id in a module, whatever its status.
	 *
	 * ⚠ Read BEFORE `delete_for_module()`, by the cascade in
	 * {@see LessonDeleter}. Afterwards nothing can say which lessons the
	 * module held, which is exactly how the orphaned Progress rows that
	 * completed courses early were created.
	 *
	 * @return list<int>
	 */
	public function ids_for_module( int $module_id ): array {
		if ( $module_id <= 0 ) {
			return array();
		}

		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; value parameterized.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE module_id = %d', $this->table, $module_id ) );

		return array_map( 'intval', (array) $ids );
	}

	public function delete_for_module( int $module_id ): int {
		$wpdb    = $this->wpdb;
		$deleted = $wpdb->delete( $this->table, array( 'module_id' => $module_id ), array( '%d' ) );

		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * Persist a new lesson order within a module: array index becomes position,
	 * and each lesson is (re)assigned to the module (supports drag between modules).
	 *
	 * @param list<int> $ordered_ids
	 */
	public function reorder( int $module_id, array $ordered_ids ): void {
		$wpdb = $this->wpdb;
		$now  = gmdate( 'Y-m-d H:i:s' );

		foreach ( array_values( $ordered_ids ) as $position => $lesson_id ) {
			$wpdb->update(
				$this->table,
				array(
					'module_id'  => $module_id,
					'position'   => (int) $position,
					'updated_at' => $now,
				),
				array( 'id' => (int) $lesson_id ),
				array( '%d', '%d', '%s' ),
				array( '%d' )
			);
		}
	}

	/**
	 * Next append position within a module (max + 1, or 0 for the first lesson).
	 */
	private function next_position( int $module_id ): int {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; value parameterized.
		$max = $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(position) FROM %i WHERE module_id = %d', $this->table, $module_id ) );

		return null === $max ? 0 : ( (int) $max ) + 1;
	}

	/**
	 * Normalize a raw lesson row into typed scalars. `cohort_position` is only
	 * SELECTed by the builder read ({@see self::for_builder()}); the player reads
	 * (find / find_by_uuid) omit it, so it is read defensively and reported null
	 * when absent.
	 *
	 * @param array<string, mixed> $row
	 * @return array{id:int, uuid:string, course_id:int, module_id:int, title:string, position:int, content_type:string, content_json:?string, estimated_duration_min:?int, is_preview:int, live_session_required:int, recording_policy:string, cohort_position:?int}
	 */
	private function hydrate( array $row ): array {
		return array(
			'id'                     => (int) $row['id'],
			'uuid'                   => (string) $row['uuid'],
			'course_id'              => (int) $row['course_id'],
			'module_id'              => (int) $row['module_id'],
			'title'                  => (string) $row['title'],
			'position'               => (int) $row['position'],
			'content_type'           => (string) $row['content_type'],
			'content_json'           => null !== $row['content_json'] ? (string) $row['content_json'] : null,
			'estimated_duration_min' => null !== $row['estimated_duration_min'] ? (int) $row['estimated_duration_min'] : null,
			'is_preview'             => (int) $row['is_preview'],
			'live_session_required'  => (int) $row['live_session_required'],
			'recording_policy'       => (string) $row['recording_policy'],
			'cohort_position'        => array_key_exists( 'cohort_position', $row ) && null !== $row['cohort_position'] ? (int) $row['cohort_position'] : null,
		);
	}
}
