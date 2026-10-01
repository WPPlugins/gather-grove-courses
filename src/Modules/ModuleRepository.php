<?php
/**
 * Module CRUD.
 *
 * @package GatherGrove\Courses\Modules
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Modules;

use wpdb;

/**
 * CRUD for `wp_gg_courses_modules` — the grouping of lessons inside a Course
 * (depth-3 hierarchy, no nested submodules at MVP; data-model §2.5). `$wpdb` is
 * injected so the repository stays unit-testable (ecosystem-conventions §3).
 *
 * `course_id` holds the `gg_course` post ID. Reads come back position-ordered so
 * the builder outline and the player nav agree on order.
 */
final class ModuleRepository {

	/**
	 * Fully-qualified table name (`{$wpdb->prefix}gg_courses_modules`).
	 *
	 * @var string
	 */
	private string $table;

	public function __construct( private readonly wpdb $wpdb ) {
		$this->table = $wpdb->prefix . 'gg_courses_modules';
	}

	/**
	 * Modules for a course, position-ordered. Includes `prerequisite_module_id`
	 * (null when unset) so the builder can render each module's "unlocks after"
	 * picker (ADR 0009 §4).
	 *
	 * @return list<array{id:int, uuid:string, course_id:int, title:string, position:int, status:string, prerequisite_module_id:?int}>
	 */
	public function list_for_course( int $course_id ): array {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; values parameterized.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, uuid, course_id, title, position, status, prerequisite_module_id FROM %i WHERE course_id = %d ORDER BY position ASC, id ASC', $this->table, $course_id ), ARRAY_A );

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'id'                     => (int) $row['id'],
				'uuid'                   => (string) $row['uuid'],
				'course_id'              => (int) $row['course_id'],
				'title'                  => (string) $row['title'],
				'position'               => (int) $row['position'],
				'status'                 => (string) $row['status'],
				'prerequisite_module_id' => null === $row['prerequisite_module_id'] ? null : (int) $row['prerequisite_module_id'],
			);
		}

		return $out;
	}

	/**
	 * Map of `module_id => prerequisite_module_id` for the modules in a course that
	 * have a prerequisite set. Drives the module-prereq branch of
	 * {@see \GatherGrove\Courses\Gating\LessonGate}: a lesson is `prereq`-locked
	 * while its module's prerequisite module is incomplete for the Member (ADR 0009
	 * §4 — single column, linear "Module 1 → 2 → 3" unlock).
	 *
	 * @return array<int, int>
	 */
	public function prerequisite_map( int $course_id ): array {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; value parameterized.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, prerequisite_module_id FROM %i WHERE course_id = %d AND prerequisite_module_id IS NOT NULL', $this->table, $course_id ), ARRAY_A );

		$map = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$map[ (int) $row['id'] ] = (int) $row['prerequisite_module_id'];
		}

		return $map;
	}

	/**
	 * A single module, or null if absent.
	 *
	 * @return array{id:int, course_id:int, title:string, position:int, status:string}|null
	 */
	public function find( int $module_id ): ?array {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; id parameterized.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, course_id, title, position, status FROM %i WHERE id = %d LIMIT 1', $this->table, $module_id ), ARRAY_A );

		if ( ! is_array( $row ) ) {
			return null;
		}

		return array(
			'id'        => (int) $row['id'],
			'course_id' => (int) $row['course_id'],
			'title'     => (string) $row['title'],
			'position'  => (int) $row['position'],
			'status'    => (string) $row['status'],
		);
	}

	/**
	 * Create a module appended to the end of the course's module list. Returns the
	 * new row id, or 0 on failure.
	 */
	public function create( int $course_id, string $title ): int {
		$wpdb = $this->wpdb;
		$now  = gmdate( 'Y-m-d H:i:s' );

		$ok = $wpdb->insert(
			$this->table,
			array(
				'uuid'       => wp_generate_uuid4(),
				'course_id'  => $course_id,
				'title'      => $title,
				'position'   => $this->next_position( $course_id ),
				'status'     => 'published',
				'created_at' => $now,
				'updated_at' => $now,
			),
			array( '%s', '%d', '%s', '%d', '%s', '%s', '%s' )
		);

		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Update mutable module fields. Only the keys present are written.
	 * `prerequisite_module_id` uses `array_key_exists` (not `isset`) so passing
	 * null explicitly **clears** the prerequisite (ADR 0009 §4).
	 *
	 * @param array{title?:string, position?:int, status?:string, prerequisite_module_id?:?int} $fields
	 */
	public function update( int $module_id, array $fields ): bool {
		$wpdb    = $this->wpdb;
		$data    = array();
		$formats = array();

		if ( isset( $fields['title'] ) ) {
			$data['title'] = (string) $fields['title'];
			$formats[]     = '%s';
		}
		if ( isset( $fields['position'] ) ) {
			$data['position'] = (int) $fields['position'];
			$formats[]        = '%d';
		}
		if ( isset( $fields['status'] ) ) {
			$data['status'] = (string) $fields['status'];
			$formats[]      = '%s';
		}
		if ( array_key_exists( 'prerequisite_module_id', $fields ) ) {
			$data['prerequisite_module_id'] = null === $fields['prerequisite_module_id'] ? null : (int) $fields['prerequisite_module_id'];
			$formats[]                      = '%d';
		}
		if ( array() === $data ) {
			return false;
		}

		$data['updated_at'] = gmdate( 'Y-m-d H:i:s' );
		$formats[]          = '%s';

		$updated = $wpdb->update( $this->table, $data, array( 'id' => $module_id ), $formats, array( '%d' ) );

		return false !== $updated;
	}

	/**
	 * Delete a module row. Lesson cleanup is orchestrated by the caller
	 * (LessonRepository::delete_for_module) so each repository stays single-table.
	 */
	public function delete( int $module_id ): bool {
		$wpdb    = $this->wpdb;
		$deleted = $wpdb->delete( $this->table, array( 'id' => $module_id ), array( '%d' ) );

		return is_int( $deleted ) && $deleted > 0;
	}

	/**
	 * Persist a new module order: each id's array index becomes its position.
	 * Ids not belonging to the course are ignored (the WHERE clause scopes it).
	 *
	 * @param list<int> $ordered_ids
	 */
	public function reorder( int $course_id, array $ordered_ids ): void {
		$wpdb = $this->wpdb;
		$now  = gmdate( 'Y-m-d H:i:s' );

		foreach ( array_values( $ordered_ids ) as $position => $module_id ) {
			$wpdb->update(
				$this->table,
				array(
					'position'   => (int) $position,
					'updated_at' => $now,
				),
				array(
					'id'        => (int) $module_id,
					'course_id' => $course_id,
				),
				array( '%d', '%s' ),
				array( '%d', '%d' )
			);
		}
	}

	/**
	 * Next append position for a course (max + 1, or 0 for the first module).
	 */
	private function next_position( int $course_id ): int {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; value parameterized.
		$max = $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(position) FROM %i WHERE course_id = %d', $this->table, $course_id ) );

		return null === $max ? 0 : ( (int) $max ) + 1;
	}
}
