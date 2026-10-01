<?php
/**
 * Post-meta-backed lookup of already-imported LearnDash courses.
 *
 * @package GatherGrove\Courses\Import\LearnDash
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Import\LearnDash;

use GatherGrove\Courses\PostTypes\CoursePostType;

/**
 * Reads the `_gg_ld_source_id` ledger the commit engine writes on every
 * `gg_course` it creates, so the dry-run can mark a course as already imported.
 * In Arc 1 (read-only scan) nothing has written the ledger yet, so this reads as
 * "not imported" everywhere until the first real migration runs.
 */
final class PostMetaImportedSourceIndex implements ImportedSourceIndex {

	public function course_imported( int $ld_course_id ): bool {
		$found = get_posts(
			array(
				'post_type'     => CoursePostType::POST_TYPE,
				'post_status'   => 'any',
				'fields'        => 'ids',
				'numberposts'   => 1,
				'no_found_rows' => true,
				'meta_key'      => self::META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-off admin migration scan.
				'meta_value'    => (string) $ld_course_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- one-off admin migration scan.
			)
		);

		return ! empty( $found );
	}
}
