<?php
/**
 * Per-member watch state persistence.
 *
 * @package GatherGrove\Courses\Progress
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Progress;

use wpdb;

/**
 * CRUD for `wp_gg_courses_watch_state` (Migration_012; kickoff D13): for one
 * member, lesson and media block, whether its watch gate is satisfied and the
 * last playback position. One row per block, overwritten in place — this table
 * never grows a history, and nothing here may add one.
 *
 * Kept apart from {@see ProgressRepository} on purpose: that table is the
 * completion ledger, and a position saved every few seconds of playback does
 * not belong on the hot path of every player render (D5).
 */
final class WatchStateRepository {

	private readonly string $table;

	public function __construct( private readonly wpdb $wpdb ) {
		$this->table = $wpdb->prefix . 'gg_courses_watch_state';
	}

	/**
	 * Every stored block for one member in one lesson — the single read the
	 * player makes to seed resume positions and the satisfied set.
	 *
	 * @return array<string, array{satisfied: bool, position: int, updated_at: int}> block_id => state; `updated_at` is a UNIX timestamp.
	 */
	public function for_lesson( int $member_id, int $lesson_id ): array {
		if ( $member_id <= 0 || $lesson_id <= 0 ) {
			return array();
		}

		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; values parameterized.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT block_id, satisfied, position_seconds, updated_at FROM %i WHERE member_id = %d AND lesson_id = %d', $this->table, $member_id, $lesson_id ), ARRAY_A );

		$state = array();
		foreach ( $rows as $row ) {
			$state[ (string) $row['block_id'] ] = self::hydrate( $row );
		}

		return $state;
	}

	/**
	 * The block ids this member has satisfied in this lesson, on any device.
	 *
	 * @return list<string>
	 */
	public function satisfied_blocks( int $member_id, int $lesson_id ): array {
		$satisfied = array();
		foreach ( $this->for_lesson( $member_id, $lesson_id ) as $block_id => $state ) {
			if ( $state['satisfied'] ) {
				$satisfied[] = (string) $block_id;
			}
		}

		return $satisfied;
	}

	/**
	 * Record a position and/or the satisfied flag for one block.
	 *
	 * `satisfied` is **sticky**: passing false never clears a stored true. The
	 * gate is a one-way door, and a stale tab saving its position must not undo
	 * what another device already earned. A null `$position` leaves the stored
	 * position untouched.
	 *
	 * @return array{satisfied: bool, position: int, updated_at: int}|null The stored state, or null on failure.
	 */
	public function save( int $member_id, int $lesson_id, string $block_id, ?int $position, bool $satisfied ): ?array {
		if ( $member_id <= 0 || $lesson_id <= 0 || '' === $block_id ) {
			return null;
		}

		$now      = gmdate( 'Y-m-d H:i:s' );
		$existing = $this->find( $member_id, $lesson_id, $block_id );

		if ( null === $existing ) {
			$wpdb = $this->wpdb;

			// ⚠ Two tabs can race to the first write for a block. The unique key
			// makes the loser's INSERT fail rather than duplicate the row, and it
			// then falls through to the UPDATE below — so the error is expected
			// and must not reach the log as one.
			$suppressed = $wpdb->suppress_errors( true );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository write.
			$inserted = $wpdb->insert(
				$this->table,
				array(
					'member_id'        => $member_id,
					'lesson_id'        => $lesson_id,
					'block_id'         => $block_id,
					'satisfied'        => $satisfied ? 1 : 0,
					'position_seconds' => max( 0, (int) $position ),
					'updated_at'       => $now,
				),
				array( '%d', '%d', '%s', '%d', '%d', '%s' )
			);
			$wpdb->suppress_errors( $suppressed );

			if ( false !== $inserted ) {
				return $this->find( $member_id, $lesson_id, $block_id );
			}

			$existing = $this->find( $member_id, $lesson_id, $block_id );
			if ( null === $existing ) {
				return null;
			}
		}

		$fields  = array( 'updated_at' => $now );
		$formats = array( '%s' );
		if ( null !== $position ) {
			$fields['position_seconds'] = max( 0, $position );
			$formats[]                  = '%d';
		}
		if ( $satisfied && ! $existing['satisfied'] ) {
			$fields['satisfied'] = 1;
			$formats[]           = '%d';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository write.
		$this->wpdb->update(
			$this->table,
			$fields,
			array(
				'member_id' => $member_id,
				'lesson_id' => $lesson_id,
				'block_id'  => $block_id,
			),
			$formats,
			array( '%d', '%d', '%s' )
		);

		return $this->find( $member_id, $lesson_id, $block_id );
	}

	/**
	 * One block's stored state, or null.
	 *
	 * @return array{satisfied: bool, position: int, updated_at: int}|null
	 */
	public function find( int $member_id, int $lesson_id, string $block_id ): ?array {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; values parameterized.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT block_id, satisfied, position_seconds, updated_at FROM %i WHERE member_id = %d AND lesson_id = %d AND block_id = %s LIMIT 1', $this->table, $member_id, $lesson_id, $block_id ), ARRAY_A );

		return is_array( $row ) ? self::hydrate( $row ) : null;
	}

	/**
	 * Every row a member has, for the personal-data exporter.
	 *
	 * @return list<array{lesson_id: int, block_id: string, satisfied: bool, position: int, updated_at: string}>
	 */
	public function for_member( int $member_id ): array {
		if ( $member_id <= 0 ) {
			return array();
		}

		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; values parameterized.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT lesson_id, block_id, satisfied, position_seconds, updated_at FROM %i WHERE member_id = %d ORDER BY lesson_id ASC, block_id ASC', $this->table, $member_id ), ARRAY_A );

		return array_map(
			static fn ( array $row ): array => array(
				'lesson_id'  => (int) $row['lesson_id'],
				'block_id'   => (string) $row['block_id'],
				'satisfied'  => 1 === (int) $row['satisfied'],
				'position'   => (int) $row['position_seconds'],
				'updated_at' => (string) $row['updated_at'],
			),
			$rows
		);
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
	 * Drop the state of deleted lessons (the lesson-delete cascade).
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

	/**
	 * @param array<string, mixed> $row
	 * @return array{satisfied: bool, position: int, updated_at: int}
	 */
	private static function hydrate( array $row ): array {
		$stamp = strtotime( (string) $row['updated_at'] . ' UTC' );

		return array(
			'satisfied'  => 1 === (int) $row['satisfied'],
			'position'   => (int) $row['position_seconds'],
			'updated_at' => false === $stamp ? 0 : $stamp,
		);
	}
}
