<?php
/**
 * Lookup of which LearnDash sources have already been imported.
 *
 * @package GatherGrove\Courses\Import\LearnDash
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Import\LearnDash;

/**
 * Answers "has this LearnDash course already been migrated?" so the dry-run can
 * flag re-imports instead of silently proposing duplicates. Backed by the
 * `_gg_ld_source_id` post-meta ledger the commit engine (Arc 2) writes on each
 * created `gg_course`; in Arc 1 nothing has been written yet, so it reads as
 * "not imported" until the first real migration runs.
 */
interface ImportedSourceIndex {

	/**
	 * The post-meta key recording a `gg_course`'s LearnDash source ID. Reserved
	 * now so the Arc 1 preview and the Arc 2 writer agree on the ledger.
	 */
	public const META_KEY = '_gg_ld_source_id';

	/**
	 * Has a Gather Grove course already been created from this LearnDash course?
	 *
	 * @param int $ld_course_id LearnDash course post ID.
	 */
	public function course_imported( int $ld_course_id ): bool;
}
