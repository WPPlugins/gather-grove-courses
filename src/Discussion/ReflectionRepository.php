<?php
/**
 * Lesson reflections repository.
 *
 * @package GatherGrove\Courses\Discussion
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Discussion;

use GatherGrove\Courses\Support\IdSet;
use wpdb;

/**
 * Reads and writes `wp_gg_courses_reflections` (Migration_010). A row is a
 * member's own note on a lesson; `shared_post_id` records the Communities
 * post it became when the member also chose to share it.
 *
 * Visibility is a caller concern with exactly two readers: the author
 * ({@see self::for_member_lesson()}) and the course's instructor
 * ({@see self::for_lesson()}). Nothing here is ever public.
 */
final class ReflectionRepository {

	public const MAX_LENGTH = 4000;

	private readonly string $table;

	public function __construct( private readonly wpdb $wpdb ) {
		$this->table = $wpdb->prefix . 'gg_courses_reflections';
	}

	/**
	 * Store a note. Content arrives already sanitized (`wp_kses_post` +
	 * trimmed); an empty note is refused. Returns the new id, 0 on failure.
	 */
	public function create( int $member_id, int $lesson_id, int $course_id, string $content, ?int $shared_post_id = null ): int {
		$wpdb    = $this->wpdb;
		$content = trim( $content );
		if ( $member_id <= 0 || $lesson_id <= 0 || $course_id <= 0 || '' === $content ) {
			return 0;
		}

		$now = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository write.
		$ok = $wpdb->insert(
			$this->table,
			array(
				'member_id'      => $member_id,
				'lesson_id'      => $lesson_id,
				'course_id'      => $course_id,
				'content'        => mb_substr( $content, 0, self::MAX_LENGTH ),
				'shared_post_id' => $shared_post_id,
				'created_at'     => $now,
				'updated_at'     => $now,
			),
			array( '%d', '%d', '%d', '%s', '%d', '%s', '%s' )
		);

		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function find( int $id ): ?array {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; id parameterized.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d LIMIT 1', $this->table, $id ), ARRAY_A );

		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	/**
	 * One member's notes under one lesson, oldest first (a journal reads
	 * forward).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function for_member_lesson( int $member_id, int $lesson_id ): array {
		$wpdb = $this->wpdb;
		if ( $member_id <= 0 || $lesson_id <= 0 ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; values parameterized.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE member_id = %d AND lesson_id = %d ORDER BY created_at ASC, id ASC', $this->table, $member_id, $lesson_id ), ARRAY_A );

		return array_map( array( $this, 'hydrate' ), $rows );
	}

	/**
	 * Every member's notes under one lesson, newest first — the instructor
	 * view. The caller has already decided the viewer may see them.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function for_lesson( int $lesson_id, int $limit = 200 ): array {
		$wpdb = $this->wpdb;
		if ( $lesson_id <= 0 ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; values parameterized.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE lesson_id = %d ORDER BY created_at DESC, id DESC LIMIT %d', $this->table, $lesson_id, max( 1, min( 500, $limit ) ) ), ARRAY_A );

		return array_map( array( $this, 'hydrate' ), $rows );
	}

	/**
	 * Delete one note. The caller has checked ownership; the WHERE repeats
	 * it so a stale id can never remove someone else's row.
	 */
	public function delete_own( int $id, int $member_id ): bool {
		$wpdb = $this->wpdb;
		if ( $id <= 0 || $member_id <= 0 ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository write.
		$deleted = $wpdb->delete(
			$this->table,
			array(
				'id'        => $id,
				'member_id' => $member_id,
			),
			array( '%d', '%d' )
		);

		return is_int( $deleted ) && $deleted > 0;
	}

	/**
	 * Remove every note for a course (the course-deletion sweep).
	 */
	/**
	 * Remove every reflection written on a set of lessons — the lesson-delete
	 * cascade.
	 *
	 * ⚠ A private note is written *about* a lesson and shown *under* it, so
	 * once the lesson is gone there is no surface it can appear on again;
	 * keeping the rows would mean storing members' private writing with no way
	 * for anyone — including them — to read or remove it. A note the member
	 * chose to SHARE also exists in Communities as a post, and that post is
	 * untouched: sharing moved a copy out of this plugin's custody on purpose.
	 *
	 * @param list<int> $lesson_ids
	 *
	 * @return int Rows removed.
	 */
	public function delete_for_lessons( array $lesson_ids ): int {
		$ids = array_values(
			array_filter( array_map( 'intval', $lesson_ids ), static fn ( int $id ): bool => $id > 0 )
		);

		if ( array() === $ids ) {
			return 0;
		}

		$wpdb = $this->wpdb;
		$set  = IdSet::of( $ids );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository write; table from a constructor-set property.
		$deleted = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE lesson_id BETWEEN %d AND %d AND lesson_id REGEXP %s',
				$this->table,
				$set['min'],
				$set['max'],
				$set['pattern']
			)
		);

		return is_int( $deleted ) ? $deleted : 0;
	}

	public function delete_for_course( int $course_id ): int {
		$wpdb = $this->wpdb;
		if ( $course_id <= 0 ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository write.
		$deleted = $wpdb->delete( $this->table, array( 'course_id' => $course_id ), array( '%d' ) );

		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private function hydrate( array $row ): array {
		return array(
			'id'             => (int) $row['id'],
			'member_id'      => (int) $row['member_id'],
			'lesson_id'      => (int) $row['lesson_id'],
			'course_id'      => (int) $row['course_id'],
			'content'        => (string) $row['content'],
			'shared_post_id' => null === $row['shared_post_id'] ? null : (int) $row['shared_post_id'],
			'created_at'     => (string) $row['created_at'],
			'updated_at'     => (string) $row['updated_at'],
		);
	}
}
