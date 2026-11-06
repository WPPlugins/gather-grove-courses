<?php
/**
 * Enrollment persistence.
 *
 * @package GatherGrove\Courses\Enrollment
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Enrollment;

use wpdb;

/**
 * CRUD for `wp_gg_courses_enrollments` (Member ↔ Course). `$wpdb` is injected so
 * the repository stays unit-testable (ecosystem-conventions §3 — services are
 * container-managed instances, not singletons).
 *
 * `member_id` is a foreign key by convention to the core-owned
 * `wp_gg_members.id` (data-model §2.1, §6.1). We assume the Member row exists
 * before any enrollment is written (the consumer contract: read the table /
 * subscribe to `member.created`, never couple to Booking's member service).
 */
final class EnrollmentRepository {

	/**
	 * Fully-qualified table name (`{$wpdb->prefix}gg_courses_enrollments`).
	 *
	 * @var string
	 */
	private string $table;

	public function __construct( private readonly wpdb $wpdb ) {
		$this->table = $wpdb->prefix . 'gg_courses_enrollments';
	}

	/**
	 * Does an active enrollment already exist for this Member + Course? Used to
	 * keep enrollment creation idempotent (the §2.1 product-purchase handshake
	 * must be safe to replay on Stripe webhook retries).
	 */
	public function has_active( int $member_id, int $course_id ): bool {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository wraps direct DB access; table from a constructor-set property; values parameterized.
		$found = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE member_id = %d AND course_id = %d AND status = %s LIMIT 1', $this->table, $member_id, $course_id, 'active' ) );

		return null !== $found;
	}

	/**
	 * The course IDs a Member is actively enrolled in — the per-member library
	 * read (hits the locked `member_course_uq` / `(member_id, course_id)` index,
	 * §8.2). Does **not** include `library_full` all-access courses; those carry no
	 * enrollment row and are resolved at read time (Appendix A.3, LibraryService).
	 *
	 * @return list<int>
	 */
	public function active_course_ids( int $member_id ): array {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; values parameterized.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT course_id FROM %i WHERE member_id = %d AND status = %s ORDER BY created_at DESC', $this->table, $member_id, 'active' ) );

		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * The courses a Member is actively enrolled in **as part of a cohort** —
	 * one read for the whole library, so the Continue strip only asks the
	 * drip gate about courses that can have a class to keep pace with.
	 *
	 * @return list<int>
	 */
	public function cohort_course_ids( int $member_id ): array {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; values parameterized.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT course_id FROM %i WHERE member_id = %d AND status = %s AND cohort_id IS NOT NULL', $this->table, $member_id, 'active' ) );

		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * Active enrollments granted by a given Product, for a Member — the rows a
	 * refund of that Product may revoke (RefundListener). Returns `{id, course_id}`
	 * pairs so the caller can apply each course's own refund policy.
	 *
	 * @return list<array{id:int, course_id:int}>
	 */
	public function active_for_product( int $member_id, int $product_id ): array {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; values parameterized.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, course_id FROM %i WHERE member_id = %d AND product_id = %d AND status = %s', $this->table, $member_id, $product_id, 'active' ), ARRAY_A );

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'id'        => (int) $row['id'],
				'course_id' => (int) $row['course_id'],
			);
		}

		return $out;
	}

	/**
	 * The active rows among these enrollment ids — the enrollments a purchase
	 * granted, as RefundListener reads them back from their grant rows.
	 *
	 * @param list<int> $enrollment_ids
	 * @return list<array{id:int, member_id:int, course_id:int, product_id:int}>
	 */
	public function active_by_ids( array $enrollment_ids ): array {
		$enrollment_ids = array_values( array_unique( array_filter( array_map( 'intval', $enrollment_ids ), static fn ( int $id ): bool => $id > 0 ) ) );
		if ( array() === $enrollment_ids ) {
			return array();
		}

		$wpdb = $this->wpdb;

		// The IN list is built inline from array_fill() so the wp.org scanner
		// (which ignores annotations) can see it is placeholders only.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; values parameterized.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, member_id, course_id, product_id FROM %i WHERE status = %s AND id IN (' . implode( ', ', array_fill( 0, count( $enrollment_ids ), '%d' ) ) . ') ORDER BY id ASC',
				array_merge( array( $this->table, 'active' ), $enrollment_ids )
			),
			ARRAY_A
		);

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'id'         => (int) $row['id'],
				'member_id'  => (int) $row['member_id'],
				'course_id'  => (int) $row['course_id'],
				'product_id' => (int) $row['product_id'],
			);
		}

		return $out;
	}

	/**
	 * The Members actively enrolled in a cohort — the spawn-time roster snapshot
	 * Communities reads through {@see \GatherGrove\Courses\PublicApi\Cohorts} when
	 * it provisions a cohort Space (core ADR 0012 open decision 2: a one-shot
	 * snapshot at spawn, kept current afterwards by the enrollment hooks). Hits
	 * the `cohort_idx` index.
	 *
	 * @return list<int> `wp_gg_members.id` values (identity with the WP user id
	 *                   under the frozen data-model §2.1 contract).
	 */
	public function active_member_ids_for_cohort( int $cohort_id ): array {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; values parameterized.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT member_id FROM %i WHERE cohort_id = %d AND status = %s ORDER BY member_id ASC', $this->table, $cohort_id, 'active' ) );

		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * The drip-relevant context of a Member's active enrollment in a course, or
	 * null if not enrolled. `cohort_id` selects cohort-scoped drip; `created_at` is
	 * the anchor for `enrollment_relative` drip; `drip_interval_days` is the
	 * **optional self-paced** opt-in cadence (ADR 0009 §5 / open decision 5) — null
	 * means no self-paced drip (everything unlocked when there is also no cohort).
	 *
	 * @return array{cohort_id:?int, drip_interval_days:?int, created_at:string}|null
	 */
	public function find_context( int $member_id, int $course_id ): ?array {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; values parameterized.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT cohort_id, drip_interval_days, created_at FROM %i WHERE member_id = %d AND course_id = %d AND status = %s ORDER BY created_at DESC LIMIT 1', $this->table, $member_id, $course_id, 'active' ), ARRAY_A );

		if ( ! is_array( $row ) ) {
			return null;
		}

		return array(
			'cohort_id'          => null === $row['cohort_id'] ? null : (int) $row['cohort_id'],
			'drip_interval_days' => null === $row['drip_interval_days'] ? null : (int) $row['drip_interval_days'],
			'created_at'         => (string) $row['created_at'],
		);
	}

	/**
	 * The id of a Member's active enrollment in a course, or 0 when there is
	 * none — the idempotent-enroll answer for "already enrolled".
	 */
	public function active_id( int $member_id, int $course_id ): int {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; values parameterized.
		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE member_id = %d AND course_id = %d AND status = %s ORDER BY id DESC LIMIT 1', $this->table, $member_id, $course_id, 'active' ) );

		return (int) $id;
	}

	/**
	 * Re-open a Member's cancelled enrollment in a course, recording the new
	 * source. `member_course_uq` allows one row per (member, course) whatever
	 * its status, so re-enrolling someone who was removed or refunded has to
	 * revive that row — an insert would hit the unique key. The revived row
	 * takes the new enrollment's source, cohort and product, exactly as a
	 * fresh row would. Returns the row id, or 0 when there was no inactive row
	 * to revive.
	 *
	 * @param array{cohort_id?: int|null, product_id?: int|null} $args
	 */
	public function reactivate( int $member_id, int $course_id, string $source, array $args = array() ): int {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; values parameterized.
		$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE member_id = %d AND course_id = %d AND status <> %s LIMIT 1', $this->table, $member_id, $course_id, 'active' ) );
		if ( $id <= 0 ) {
			return 0;
		}

		$updated = $wpdb->update(
			$this->table,
			array(
				'status'            => 'active',
				'enrollment_source' => $source,
				'cohort_id'         => $args['cohort_id'] ?? null,
				'product_id'        => $args['product_id'] ?? null,
				'updated_at'        => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => $id ),
			array( '%s', '%s', '%d', '%d', '%s' ),
			array( '%d' )
		);

		return is_int( $updated ) && $updated > 0 ? $id : 0;
	}

	/**
	 * One enrollment row by id, or null if absent — the cohort-move path's
	 * existence + ownership read (which course it belongs to decides which
	 * cohorts it may join).
	 *
	 * @return array{id:int, member_id:int, course_id:int, cohort_id:?int, status:string}|null
	 */
	public function find( int $enrollment_id ): ?array {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; id parameterized.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, member_id, course_id, cohort_id, status FROM %i WHERE id = %d LIMIT 1', $this->table, $enrollment_id ), ARRAY_A );

		if ( ! is_array( $row ) ) {
			return null;
		}

		return array(
			'id'        => (int) $row['id'],
			'member_id' => (int) $row['member_id'],
			'course_id' => (int) $row['course_id'],
			'cohort_id' => null === $row['cohort_id'] ? null : (int) $row['cohort_id'],
			'status'    => (string) $row['status'],
		);
	}

	/**
	 * Every active enrollment in a course — the builder's roster read (issue
	 * #85): which members are in which cohort, and which are self-paced. Names
	 * are resolved by the caller through
	 * {@see \GatherGrove\Courses\Support\MemberContext}; this stays a pure
	 * table read.
	 *
	 * @return list<array{id:int, member_id:int, cohort_id:?int, enrollment_source:string, created_at:string}>
	 */
	public function list_for_course( int $course_id ): array {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; values parameterized.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, member_id, cohort_id, enrollment_source, created_at FROM %i WHERE course_id = %d AND status = %s ORDER BY created_at ASC, id ASC', $this->table, $course_id, 'active' ), ARRAY_A );

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'id'                => (int) $row['id'],
				'member_id'         => (int) $row['member_id'],
				'cohort_id'         => null === $row['cohort_id'] ? null : (int) $row['cohort_id'],
				'enrollment_source' => (string) $row['enrollment_source'],
				'created_at'        => (string) $row['created_at'],
			);
		}

		return $out;
	}

	/**
	 * Every enrollment in a course that is no longer active — the Members
	 * panel's "Removed" view: people removed by hand or by a refund, whose row
	 * (and progress) is kept so they can be restored. Most recently removed
	 * first; `removed_at` is the row's last status change.
	 *
	 * @return list<array{id:int, member_id:int, cohort_id:?int, enrollment_source:string, created_at:string, removed_at:string}>
	 */
	public function list_removed_for_course( int $course_id ): array {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; values parameterized.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, member_id, cohort_id, enrollment_source, created_at, updated_at FROM %i WHERE course_id = %d AND status <> %s ORDER BY updated_at DESC, id DESC', $this->table, $course_id, 'active' ), ARRAY_A );

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'id'                => (int) $row['id'],
				'member_id'         => (int) $row['member_id'],
				'cohort_id'         => null === $row['cohort_id'] ? null : (int) $row['cohort_id'],
				'enrollment_source' => (string) $row['enrollment_source'],
				'created_at'        => (string) $row['created_at'],
				'removed_at'        => (string) $row['updated_at'],
			);
		}

		return $out;
	}

	/**
	 * Move an enrollment into a cohort, or out of every cohort (null ⇒
	 * self-paced). A pure column write: Progress rows are the completion ledger
	 * and are never touched by a move; the gate re-reads the new cohort's drip
	 * model on the next render. Validation (the cohort belongs to the course)
	 * and the domain event live in {@see CohortAssignment}, the only caller.
	 */
	public function set_cohort( int $enrollment_id, ?int $cohort_id ): bool {
		$wpdb = $this->wpdb;

		$updated = $wpdb->update(
			$this->table,
			array(
				'cohort_id'  => $cohort_id,
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => $enrollment_id ),
			array( '%d', '%s' ),
			array( '%d' )
		);

		return is_int( $updated ) && $updated > 0;
	}

	/**
	 * Cancel an enrollment (set status `cancelled`). Returns true when a row was
	 * transitioned — false if it was already non-active, keeping refund handling
	 * idempotent against Stripe webhook retries.
	 */
	public function cancel( int $enrollment_id ): bool {
		$wpdb = $this->wpdb;
		$now  = gmdate( 'Y-m-d H:i:s' );

		$updated = $wpdb->update(
			$this->table,
			array(
				'status'     => 'cancelled',
				'updated_at' => $now,
			),
			array(
				'id'     => $enrollment_id,
				'status' => 'active',
			),
			array( '%s', '%s' ),
			array( '%d', '%s' )
		);

		return is_int( $updated ) && $updated > 0;
	}

	/**
	 * Delete every enrollment for a course — the migrator's compensating teardown
	 * when a course import is rolled back (the people backfill writes enrollment
	 * rows inside the per-course atomic boundary). Returns the rows removed.
	 */
	public function delete_for_course( int $course_id ): int {
		$wpdb    = $this->wpdb;
		$deleted = $wpdb->delete( $this->table, array( 'course_id' => $course_id ), array( '%d' ) );

		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * Create an enrollment row. Returns the new row id, or 0 on failure.
	 *
	 * @param array{cohort_id?: int|null, product_id?: int|null, enrollment_source?: string} $args
	 */
	public function create( int $member_id, int $course_id, array $args = array() ): int {
		$wpdb = $this->wpdb;
		$now  = gmdate( 'Y-m-d H:i:s' );

		$ok = $wpdb->insert(
			$this->table,
			array(
				'uuid'              => wp_generate_uuid4(),
				'member_id'         => $member_id,
				'course_id'         => $course_id,
				'cohort_id'         => $args['cohort_id'] ?? null,
				'product_id'        => $args['product_id'] ?? null,
				'status'            => 'active',
				'enrollment_source' => $args['enrollment_source'] ?? 'manual',
				'created_at'        => $now,
				'updated_at'        => $now,
			),
			array( '%s', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s' )
		);

		return $ok ? (int) $wpdb->insert_id : 0;
	}
}
