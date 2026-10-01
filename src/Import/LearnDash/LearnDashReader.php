<?php
/**
 * Read-only seam over a LearnDash install's data.
 *
 * @package GatherGrove\Courses\Import\LearnDash
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Import\LearnDash;

/**
 * The single boundary between the migrator and LearnDash. Every method is
 * read-only and returns plain arrays/scalars — no LearnDash classes, post
 * objects, or `$wpdb` rows leak past this interface — so the scan/mapping layer
 * stays pure and unit-testable against a fixture (courses-spec §7.1).
 *
 * The production implementation ({@see WpdbLearnDashReader}) reads LearnDash's
 * CPTs, course-steps meta, groups, and the user-activity table on the same
 * site. A site or test can substitute a different reader through the
 * `gather_grove/courses/learndash_reader` filter ({@see Scanner::READER_FILTER}).
 *
 * Arc 1 is the read-only scan + dry-run; nothing here writes. The commit engine
 * (Arc 2) consumes the same reader to do the actual import.
 */
interface LearnDashReader {

	/**
	 * Is LearnDash present and readable on this site?
	 */
	public function is_available(): bool;

	/**
	 * The detected LearnDash version, or null when unknown / not present.
	 */
	public function version(): ?string;

	/**
	 * Every LearnDash course, flat.
	 *
	 * @return list<array{ld_id:int, title:string, description:string, status:string}>
	 */
	public function courses(): array;

	/**
	 * The normalized lesson/topic tree for one course. Sections are LearnDash's
	 * heading-only builder dividers (informational); lessons each carry their own
	 * topics.
	 *
	 * @param int $ld_course_id LearnDash course post ID.
	 * @return array{
	 *     sections: list<array{title:string}>,
	 *     lessons: list<array{
	 *         ld_id:int, title:string, has_content:bool, content_type:string,
	 *         topics: list<array{ld_id:int, title:string, content_type:string}>
	 *     }>
	 * }
	 */
	public function course_tree( int $ld_course_id ): array;

	/**
	 * The content body of one lesson or topic, normalized for the importer to
	 * write a Gather Grove lesson's `content_json`. (Arc 2 — the commit engine;
	 * the dry-run never reads bodies.)
	 *
	 * @param int $ld_post_id LearnDash lesson or topic post ID.
	 * @return array{content_type:string, body:string, video_url:string|null}
	 */
	public function step_content( int $ld_post_id ): array;

	/**
	 * Every LearnDash group (the Cohort candidates).
	 *
	 * @return list<array{ld_id:int, name:string, course_count:int, member_count:int}>
	 */
	public function groups(): array;

	/**
	 * Number of students with access to a course.
	 *
	 * @param int $ld_course_id LearnDash course post ID.
	 */
	public function student_count( int $ld_course_id ): int;

	/**
	 * Number of recorded course completions for a course.
	 *
	 * @param int $ld_course_id LearnDash course post ID.
	 */
	public function completion_count( int $ld_course_id ): int;

	/**
	 * Total distinct students across the whole LearnDash install (the headline
	 * count; per-course counts double-count cross-enrolled students).
	 */
	public function total_student_count(): int;

	/**
	 * The WP user ids of every student with access to a course — the id-returning
	 * sibling of {@see student_count()}, for the Arc 2b enrollment backfill.
	 *
	 * @param int $ld_course_id LearnDash course post ID.
	 * @return list<int>
	 */
	public function enrolled_user_ids( int $ld_course_id ): array;

	/**
	 * The WP user ids belonging to a LearnDash group — the id-returning sibling of
	 * a group's `member_count`, for mapping group membership onto Cohorts.
	 *
	 * @param int $ld_group_id LearnDash group post ID.
	 * @return list<int>
	 */
	public function group_user_ids( int $ld_group_id ): array;

	/**
	 * The LearnDash lesson/topic post ids one user has completed in a course —
	 * the source steps the Arc 2b progress backfill resolves to GG lessons via the
	 * `source_ld_id` ledger.
	 *
	 * @param int $ld_course_id LearnDash course post ID.
	 * @param int $user_id      WP user id.
	 * @return list<int>
	 */
	public function completed_step_ids( int $ld_course_id, int $user_id ): array;

	/**
	 * Counts of entities that have no Gather Grove target yet and are therefore
	 * scan-and-warn only at this version (courses-spec §7.2).
	 *
	 * @return array{quizzes:int, certificates:int, assignments:int}
	 */
	public function deferred_counts(): array;
}
