<?php
/**
 * Course-prerequisite persistence.
 *
 * @package GatherGrove\Courses\Gating
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Gating;

use wpdb;

/**
 * CRUD for `wp_gg_courses_prerequisites` (ADR 0009 §4) — the course-level
 * "finish Course A before you may enrol in Course B" edges. N prerequisites per
 * course (a table, not a column) so the shape is forward-compatible with learning
 * "paths". Read by {@see EnrollmentEligibility}; written by the builder's course
 * settings.
 *
 * `course_id` and `required_course_id` are both `gg_course` post IDs. `$wpdb` is
 * injected so the repository stays unit-testable (ecosystem-conventions §3).
 */
final class PrerequisiteRepository {

	/**
	 * Fully-qualified table name (`{$wpdb->prefix}gg_courses_prerequisites`).
	 *
	 * @var string
	 */
	private string $table;

	public function __construct( private readonly wpdb $wpdb ) {
		$this->table = $wpdb->prefix . 'gg_courses_prerequisites';
	}

	/**
	 * The course IDs a Member must complete before enrolling in `$course_id`.
	 *
	 * @return list<int>
	 */
	public function required_course_ids( int $course_id ): array {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; value parameterized.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT required_course_id FROM %i WHERE course_id = %d ORDER BY id ASC', $this->table, $course_id ) );

		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * Replace a course's entire prerequisite set with `$required_ids` (the course
	 * settings box's "save" semantics). Adds the edges that are newly present and
	 * removes the ones that were dropped, so the stored set ends up exactly the
	 * desired set. Self-edges and non-positive ids are filtered out (mirrors
	 * {@see self::add()}); duplicates collapse. A single edge survives the unique
	 * key regardless.
	 *
	 * @param list<int> $required_ids Desired required-course ids.
	 */
	public function set( int $course_id, array $required_ids ): void {
		$desired = array();
		foreach ( $required_ids as $id ) {
			$id = (int) $id;
			if ( $id > 0 && $id !== $course_id ) {
				$desired[ $id ] = true;
			}
		}

		$existing = array();
		foreach ( $this->required_course_ids( $course_id ) as $id ) {
			$existing[ $id ] = true;
		}

		foreach ( array_keys( $desired ) as $id ) {
			if ( ! isset( $existing[ $id ] ) ) {
				$this->add( $course_id, $id );
			}
		}

		foreach ( array_keys( $existing ) as $id ) {
			if ( ! isset( $desired[ $id ] ) ) {
				$this->remove( $course_id, $id );
			}
		}
	}

	/**
	 * Add a prerequisite edge. Idempotent against the `(course_id,
	 * required_course_id)` unique key; a self-edge is rejected (a course can't
	 * require itself). Returns true when the edge exists after the call.
	 */
	public function add( int $course_id, int $required_course_id ): bool {
		$wpdb = $this->wpdb;
		if ( $course_id <= 0 || $required_course_id <= 0 || $course_id === $required_course_id ) {
			return false;
		}

		$ok = $wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository write; table from a constructor-set property; values parameterized.
				'INSERT IGNORE INTO %i (course_id, required_course_id, created_at) VALUES (%d, %d, %s)',
				$this->table,
				$course_id,
				$required_course_id,
				gmdate( 'Y-m-d H:i:s' )
			)
		);

		return false !== $ok;
	}

	/**
	 * Remove a single prerequisite edge. Returns true when a row was deleted.
	 */
	public function remove( int $course_id, int $required_course_id ): bool {
		$wpdb    = $this->wpdb;
		$deleted = $wpdb->delete(
			$this->table,
			array(
				'course_id'          => $course_id,
				'required_course_id' => $required_course_id,
			),
			array( '%d', '%d' )
		);

		return is_int( $deleted ) && $deleted > 0;
	}

	/**
	 * Remove every prerequisite edge that mentions a course — both the edges it
	 * owns and the edges that point *to* it — when the course is deleted or its
	 * import is rolled back. Returns the rows removed.
	 */
	public function delete_for_course( int $course_id ): int {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository write; table from a constructor-set property; values parameterized.
		$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE course_id = %d OR required_course_id = %d', $this->table, $course_id, $course_id ) );

		return is_int( $deleted ) ? $deleted : 0;
	}
}
