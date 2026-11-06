<?php
/**
 * Per-member step check-off persistence.
 *
 * @package GatherGrove\Courses\Progress
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Progress;

use wpdb;

/**
 * CRUD for `wp_gg_courses_step_checks` (Migration_014): which media blocks a
 * member has ticked off inside a lesson. A row exists while the block is
 * ticked; unticking deletes it.
 *
 * Kept apart from {@see ProgressRepository} (the completion ledger) and
 * {@see WatchStateRepository} (two measured facts per block, nothing else) on
 * purpose — see the migration for why.
 */
final class StepCheckRepository {

	private readonly string $table;

	public function __construct( private readonly wpdb $wpdb ) {
		$this->table = $wpdb->prefix . 'gg_courses_step_checks';
	}

	/**
	 * The block ids this member has ticked in one lesson.
	 *
	 * @return list<string>
	 */
	public function for_lesson( int $member_id, int $lesson_id ): array {
		if ( $member_id <= 0 || $lesson_id <= 0 ) {
			return array();
		}

		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; values parameterized.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT block_id FROM %i WHERE member_id = %d AND lesson_id = %d ORDER BY id ASC', $this->table, $member_id, $lesson_id ) );

		return array_map( 'strval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * Every tick a member has in one course, grouped by lesson — the single
	 * read behind partial credit and the nav's "3/8".
	 *
	 * @return array<int, list<string>> lesson_id => block ids.
	 */
	public function for_course( int $member_id, int $course_id ): array {
		if ( $member_id <= 0 || $course_id <= 0 ) {
			return array();
		}

		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; values parameterized.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT lesson_id, block_id FROM %i WHERE member_id = %d AND course_id = %d ORDER BY id ASC', $this->table, $member_id, $course_id ), ARRAY_A );

		$out = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['lesson_id'] ][] = (string) $row['block_id'];
		}

		return $out;
	}

	/**
	 * Tick or untick one block. Idempotent both ways.
	 */
	public function set( int $member_id, int $lesson_id, int $course_id, string $block_id, bool $done ): bool {
		if ( $member_id <= 0 || $lesson_id <= 0 || $course_id <= 0 || '' === $block_id ) {
			return false;
		}

		$wpdb = $this->wpdb;

		if ( ! $done ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository write.
			$deleted = $wpdb->delete(
				$this->table,
				array(
					'member_id' => $member_id,
					'lesson_id' => $lesson_id,
					'block_id'  => $block_id,
				),
				array( '%d', '%d', '%s' )
			);

			return false !== $deleted;
		}

		if ( $this->is_checked( $member_id, $lesson_id, $block_id ) ) {
			return true;
		}

		// ⚠ Two tabs can race to the same tick. The unique key makes the
		// loser's INSERT fail rather than duplicate the row, which is the
		// outcome wanted — so the error is expected and must not be logged.
		$suppressed = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository write.
		$wpdb->insert(
			$this->table,
			array(
				'member_id'  => $member_id,
				'lesson_id'  => $lesson_id,
				'course_id'  => $course_id,
				'block_id'   => $block_id,
				'checked_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%d', '%d', '%d', '%s', '%s' )
		);
		$wpdb->suppress_errors( $suppressed );

		return $this->is_checked( $member_id, $lesson_id, $block_id );
	}

	public function is_checked( int $member_id, int $lesson_id, string $block_id ): bool {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; values parameterized.
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE member_id = %d AND lesson_id = %d AND block_id = %s LIMIT 1', $this->table, $member_id, $lesson_id, $block_id ) );
	}

	/**
	 * Erase every row a member has (the privacy eraser).
	 *
	 * @return int Rows removed.
	 */
	public function delete_for_member( int $member_id ): int {
		if ( $member_id <= 0 ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository write.
		$deleted = $this->wpdb->delete( $this->table, array( 'member_id' => $member_id ), array( '%d' ) );

		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * Drop the ticks of deleted lessons (the lesson-delete cascade).
	 *
	 * @param list<int> $lesson_ids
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

		// The IN list is built inline from array_fill() so the wp.org scanner
		// (which ignores annotations) can see it is placeholders only.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository write; every value parameterized.
		$deleted = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE lesson_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')',
				array_merge( array( $this->table ), $ids )
			)
		);

		return is_int( $deleted ) ? $deleted : 0;
	}
}
