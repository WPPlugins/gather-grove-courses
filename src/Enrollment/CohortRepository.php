<?php
/**
 * Cohort persistence.
 *
 * @package GatherGrove\Courses\Enrollment
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Enrollment;

use wpdb;

/**
 * CRUD for `wp_gg_courses_cohorts` — a time-boxed group bound to one Course
 * (data-model §2.6). `$wpdb` is injected so the repository stays unit-testable
 * (ecosystem-conventions §3).
 *
 * Phase 3 had no write API for cohorts (the table existed for the forward
 * contract Booking/Communities read). The LearnDash migrator's people backfill
 * (Arc 2b) is the first writer: it turns an admin-confirmed LearnDash Group into
 * a Cohort. `source_ld_group_id` (Migration_003) records the origin group so a
 * re-run of the import resolves the existing Cohort instead of duplicating it.
 *
 * Cohorts are single-course by schema, so one LearnDash Group that grants N
 * courses yields one Cohort per course — each found-or-created by
 * `(course_id, source_ld_group_id)`.
 */
final class CohortRepository {

	/**
	 * Fully-qualified table name (`{$wpdb->prefix}gg_courses_cohorts`).
	 *
	 * @var string
	 */
	private string $table;

	public function __construct( private readonly wpdb $wpdb ) {
		$this->table = $wpdb->prefix . 'gg_courses_cohorts';
	}

	/**
	 * The cohort already created for a course from a given LearnDash group, or 0.
	 * Keeps the migrator's Group→Cohort mapping idempotent across re-runs.
	 */
	public function find_id_by_source( int $course_id, int $ld_group_id ): int {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; values parameterized.
		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE course_id = %d AND source_ld_group_id = %d LIMIT 1', $this->table, $course_id, $ld_group_id ) );

		return null === $id ? 0 : (int) $id;
	}

	/**
	 * The drip-relevant fields of a cohort, or null if absent. Read by
	 * {@see \GatherGrove\Courses\Gating\LessonGate} to resolve cohort-scoped drip:
	 * `drip_anchor` selects the release model (calendar / enrollment_relative /
	 * attendance_relative), `starts_on` anchors the calendar model, and
	 * `drip_interval_days` is the per-step spacing (ADR 0009 §3).
	 *
	 * @return array{id:int, drip_anchor:string, starts_on:?string, drip_interval_days:?int}|null
	 */
	public function find( int $cohort_id ): ?array {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; id parameterized.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, drip_anchor, starts_on, drip_interval_days FROM %i WHERE id = %d LIMIT 1', $this->table, $cohort_id ), ARRAY_A );

		if ( ! is_array( $row ) ) {
			return null;
		}

		return array(
			'id'                 => (int) $row['id'],
			'drip_anchor'        => (string) $row['drip_anchor'],
			'starts_on'          => null === $row['starts_on'] ? null : (string) $row['starts_on'],
			'drip_interval_days' => null === $row['drip_interval_days'] ? null : (int) $row['drip_interval_days'],
		);
	}

	/**
	 * Cohorts for a course with the fields the builder's schedule editor manages,
	 * ordered by start date (undated last) then id. Distinct from {@see self::find()}
	 * (the gate's drip-only hot read) — this carries identity + status too.
	 *
	 * @return list<array{id:int, name:string, status:string, starts_on:?string, drip_anchor:string, drip_interval_days:?int}>
	 */
	/**
	 * Every cohort a Member is actively enrolled in, most recent start first.
	 *
	 * 🚨 **The direction that was missing.** `PublicApi\Cohorts` has only ever
	 * offered cohort → members, which is what Communities needs to provision a
	 * Space. Pulse needs the reverse — *"which cohorts is this person in, and
	 * when do they start and end?"* — for the `cohort.starts_on` /
	 * `cohort.ends_on` sequence anchors and the cohort-as-pipeline view. Without
	 * it a sibling has to join `gg_courses_enrollments` to `gg_courses_cohorts`
	 * itself, which ADR 0012 Decision 2 forbids.
	 *
	 * ⚠ Selects `ends_on`, which nothing in this repository ever has. The column
	 * has existed since the initial schema and no read surface exposed it, so a
	 * consumer looking for "when does this cohort finish" would reasonably have
	 * concluded it was not stored.
	 *
	 * Active enrollments only — a cancelled enrolment is not a cohort membership,
	 * and anchoring a retreat sequence to a cohort somebody withdrew from is how
	 * a packing list reaches a person who is not coming.
	 *
	 * @param int $member_id `wp_gg_members.id` (identity with the WP user id).
	 * @return list<array{id:int, name:string, course_id:int, status:string, starts_on:?string, ends_on:?string}>
	 */
	public function list_for_member( int $member_id ): array {
		$wpdb = $this->wpdb;
		if ( $member_id <= 0 ) {
			return array();
		}

		$enrollments = $wpdb->prefix . 'gg_courses_enrollments';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; tables from a constructor-set property and the wpdb prefix; values parameterized.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT c.id, c.name, c.course_id, c.status, c.starts_on, c.ends_on
				 FROM %i c
				 INNER JOIN %i e ON e.cohort_id = c.id
				 WHERE e.member_id = %d AND e.status = %s
				 ORDER BY c.starts_on IS NULL, c.starts_on DESC, c.id DESC',
				$this->table,
				$enrollments,
				$member_id,
				'active'
			),
			ARRAY_A
		);

		$out = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'id'        => (int) $row['id'],
				'name'      => (string) $row['name'],
				'course_id' => (int) $row['course_id'],
				'status'    => (string) $row['status'],
				'starts_on' => null === $row['starts_on'] ? null : (string) $row['starts_on'],
				'ends_on'   => null === $row['ends_on'] ? null : (string) $row['ends_on'],
			);
		}

		return $out;
	}

	public function list_for_course( int $course_id ): array {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; value parameterized.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, name, status, starts_on, ends_on, drip_anchor, drip_interval_days FROM %i WHERE course_id = %d ORDER BY starts_on IS NULL, starts_on ASC, id ASC', $this->table, $course_id ), ARRAY_A );

		return array_map( array( $this, 'hydrate_editor_row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * A single cohort with its course_id and editor fields, or null if absent. The
	 * builder's update/delete path uses it to confirm existence and resolve the
	 * owning course (for the cache-bust hook).
	 *
	 * @return array{id:int, course_id:int, name:string, status:string, starts_on:?string, drip_anchor:string, drip_interval_days:?int}|null
	 */
	public function find_for_edit( int $cohort_id ): ?array {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; id parameterized.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, course_id, name, status, starts_on, ends_on, drip_anchor, drip_interval_days FROM %i WHERE id = %d LIMIT 1', $this->table, $cohort_id ), ARRAY_A );

		if ( ! is_array( $row ) ) {
			return null;
		}

		return array( 'course_id' => (int) $row['course_id'] ) + $this->hydrate_editor_row( $row );
	}

	/**
	 * Normalize a raw cohort row into the typed editor shape.
	 *
	 * @param array<string, mixed> $row
	 * @return array{id:int, name:string, status:string, starts_on:?string, drip_anchor:string, drip_interval_days:?int}
	 */
	private function hydrate_editor_row( array $row ): array {
		return array(
			'id'                 => (int) $row['id'],
			'name'               => (string) $row['name'],
			'status'             => (string) $row['status'],
			'starts_on'          => null === $row['starts_on'] ? null : (string) $row['starts_on'],
			// `?? null` rather than a bare index: this hydrator serves several
			// queries and a future one that does not select the column should
			// report "not known" instead of emitting a notice.
			'ends_on'            => isset( $row['ends_on'] ) ? (string) $row['ends_on'] : null,
			'drip_anchor'        => (string) $row['drip_anchor'],
			'drip_interval_days' => null === $row['drip_interval_days'] ? null : (int) $row['drip_interval_days'],
		);
	}

	/**
	 * Create a cohort for a course. Returns the new row id, or 0 on failure.
	 *
	 * The drip fields default to the schema defaults (calendar anchor, no start
	 * date / interval) but are settable so the builder and migrator can configure a
	 * real cohort schedule (ADR 0009 §3 — `starts_on` + `drip_interval_days` are the
	 * calendar-drip primitives, previously present in the schema but unwritten).
	 *
	 * @param array{source_ld_group_id?: int|null, status?: string, drip_anchor?: string, starts_on?: ?string, drip_interval_days?: ?int} $args
	 */
	public function create( int $course_id, string $name, array $args = array() ): int {
		$wpdb = $this->wpdb;
		$now  = gmdate( 'Y-m-d H:i:s' );

		$row = array(
			'uuid'               => wp_generate_uuid4(),
			'name'               => $name,
			'course_id'          => $course_id,
			'status'             => $args['status'] ?? 'upcoming',
			'starts_on'          => $args['starts_on'] ?? null,
			// ⚠ `ends_on` has existed since the initial schema and NOTHING has
			// ever written it — every row is NULL. Adding it here rather than
			// only exposing it on a read facade, because an anchor that reads a
			// column no writer fills is an anchor that silently never resolves.
			'ends_on'            => $args['ends_on'] ?? null,
			'drip_anchor'        => $args['drip_anchor'] ?? 'calendar',
			'drip_interval_days' => $args['drip_interval_days'] ?? null,
			'source_ld_group_id' => $args['source_ld_group_id'] ?? null,
			'created_at'         => $now,
			'updated_at'         => $now,
		);

		// ⚠ POSITIONAL, and it must stay in step with $row above. Adding a
		// column without adding its format silently shifts every value after
		// it into the wrong type — the insert still succeeds.
		//   uuid, name, course_id, status, starts_on, ends_on,
		//   drip_anchor, drip_interval_days, source_ld_group_id,
		//   created_at, updated_at
		$ok = $wpdb->insert(
			$this->table,
			$row,
			array( '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s' )
		);

		if ( ! $ok ) {
			return 0;
		}

		$cohort_id = (int) $wpdb->insert_id;

		/**
		 * A Cohort now exists — the ecosystem coordination hook per
		 * data-model.md §3.4 (core ADR 0012, payload P2). Booking generates
		 * Sessions from `session_schedule` once that column is populated;
		 * Communities provisions the cohort Space. `$cohort_data` carries
		 * `status` and `source_ld_group_id` so subscribers can distinguish
		 * migrated/historical cohorts from freshly-scheduled ones.
		 *
		 * Fired from the repository (the single insert choke point) so the
		 * builder REST path and the LearnDash migrator both announce.
		 *
		 * @param int                  $cohort_id   The new cohort row id.
		 * @param array<string, mixed> $cohort_data The row as written: id, uuid,
		 *                                          name, course_id, status, starts_on,
		 *                                          drip_anchor, drip_interval_days,
		 *                                          source_ld_group_id, created_at,
		 *                                          updated_at.
		 */
		do_action( 'gather_grove/cohort_created', $cohort_id, array( 'id' => $cohort_id ) + $row );

		return $cohort_id;
	}

	/**
	 * Update mutable cohort fields (the builder's schedule editor). Only the keys
	 * present are written; `starts_on` and `drip_interval_days` are nullable, so
	 * passing null explicitly **clears** them (no start date / no drip spacing).
	 * `$wpdb->update` stores a null value as SQL NULL regardless of the format hint.
	 *
	 * @param array{name?:string, status?:string, starts_on?:?string, drip_anchor?:string, drip_interval_days?:?int} $fields
	 */
	public function update( int $cohort_id, array $fields ): bool {
		$wpdb    = $this->wpdb;
		$columns = array(
			'name'               => '%s',
			'status'             => '%s',
			'starts_on'          => '%s',
			'ends_on'            => '%s',
			'drip_anchor'        => '%s',
			'drip_interval_days' => '%d',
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

		// Read the pre-update status only when this write can transition it —
		// the cohort_archived hook below fires once per transition, never on a
		// re-save that already carried the terminal status.
		$previous_status = null;
		if ( array_key_exists( 'status', $data ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; id parameterized.
			$previous_status = $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE id = %d LIMIT 1', $this->table, $cohort_id ) );
		}

		$data['updated_at'] = gmdate( 'Y-m-d H:i:s' );
		$formats[]          = '%s';

		$updated = $wpdb->update( $this->table, $data, array( 'id' => $cohort_id ), $formats, array( '%d' ) );

		if ( false === $updated ) {
			return false;
		}

		if (
			array_key_exists( 'status', $data )
			&& 'completed' === $data['status']
			&& null !== $previous_status
			&& 'completed' !== $previous_status
		) {
			/**
			 * The Cohort reached the end of its lifecycle — the ecosystem
			 * coordination hook per data-model.md §3.4 (core ADR 0012,
			 * payload P2). Courses stores this stage as `completed`; the
			 * data-model §2.6 contract name for it is `archived`, and the
			 * hook carries the contract name (storage ≠ contract, same
			 * split as `completion_source` vs `completed_via`).
			 * Communities transitions the cohort Space to its graduation
			 * archive on this.
			 *
			 * @param int $cohort_id The cohort row id.
			 */
			do_action( 'gather_grove/cohort_archived', $cohort_id );
		}

		return true;
	}

	/**
	 * Record the Communities Space provisioned for this cohort — the §2.6
	 * `space_id` bridge column, written when Communities announces the spawn via
	 * `gather_grove/communities/space_created` (data-model §3.4; see
	 * {@see \GatherGrove\Courses\Bridge\CommunitiesSpaceListener}). First write
	 * wins: the guard on `space_id IS NULL` makes hook replays no-ops and keeps
	 * the original Space bound if a duplicate spawn ever slipped through.
	 * Returns true when the column was written by this call.
	 */
	public function set_space_id( int $cohort_id, int $space_id ): bool {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository write; table from a constructor-set property; values parameterized.
		$updated = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET space_id = %d, updated_at = %s WHERE id = %d AND space_id IS NULL', $this->table, $space_id, gmdate( 'Y-m-d H:i:s' ), $cohort_id ) );

		return is_int( $updated ) && $updated > 0;
	}

	/**
	 * Delete a single cohort row. Returns true when a row was removed. Enrollments
	 * that referenced it keep their `cohort_id` (a dangling id resolves to no drip
	 * model — the gate fails open), so deletion never strands a Member.
	 */
	public function delete( int $cohort_id ): bool {
		$wpdb    = $this->wpdb;
		$deleted = $wpdb->delete( $this->table, array( 'id' => $cohort_id ), array( '%d' ) );

		return is_int( $deleted ) && $deleted > 0;
	}

	/**
	 * Delete every cohort for a course — the migrator's compensating teardown when
	 * a course import is rolled back (people writes happen inside the per-course
	 * atomic boundary). Returns the number of rows removed.
	 */
	public function delete_for_course( int $course_id ): int {
		$wpdb    = $this->wpdb;
		$deleted = $wpdb->delete( $this->table, array( 'course_id' => $course_id ), array( '%d' ) );

		return is_int( $deleted ) ? $deleted : 0;
	}
}
