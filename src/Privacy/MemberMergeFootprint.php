<?php
/**
 * Courses' answer when another plugin asks whether a duplicate account can be
 * merged away.
 *
 * @package GatherGrove\Courses\Privacy
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Privacy;

use GatherGrove\Courses\Enrollment\ApplicationApprovalListener;
use GatherGrove\Courses\Enrollment\TeachingAccess;
use GatherGrove\Courses\PostTypes\CoursePostType;
use GatherGrove\Courses\Support\MemberContext;
use wpdb;

defined( 'ABSPATH' ) || exit;

/**
 * Answers the suite's member-merge footprint contract:
 *
 * - `gather_grove/member/merge_blockers` — `( array $blockers, int
 *   $duplicate_id, int $keeper_id ): array`. Before a plugin folds a
 *   duplicate WordPress account into a keeper and deletes it, Courses appends
 *   one entry per kind of course record the DUPLICATE holds:
 *   `{ plugin, code, message, reverse }`.
 * - `gather_grove/member/merge_responders` — Courses adds its slug, so the
 *   asking plugin can tell "nothing to say" from "not listening" (it refuses
 *   every merge while an active Courses has not declared itself).
 *
 * ## 🚨 Why any course record blocks
 *
 * Courses keys everything on the Member id (`MemberContext`, identity with the
 * WP user id today) and has no `deleted_user` listener: deleting the duplicate
 * leaves its enrollments, progress, quiz attempts, certificates, notes and
 * watch positions orphaned under an id nobody can sign in as. Courses has no
 * way to move them onto another account, so the only safe merges are the ones
 * where the account being deleted holds none.
 *
 * - **The duplicate holds course records, the keeper holds none** → each kind
 *   blocks with `reverse: true`: keep the account Courses knows and merge the
 *   other way round.
 * - **Both hold some** → each kind blocks with `reverse: false`; two learners'
 *   records cannot be combined.
 * - **The duplicate holds none** → nothing to say.
 *
 * ## Every place Courses keeps a person
 *
 * {@see self::MEMBER_TABLES} lists every `wp_gg_courses_*` table with a
 * `member_id` column; `MemberMergeFootprintCoverageTest` reads the migrations
 * and fails when a new one is not on it — a table missed here is data lost
 * silently when the duplicate is deleted. Two more facts live outside those
 * tables and are asked about too: an approved application waiting for its
 * enrollment (user meta `gg_courses_application_entry_{course}`), and being a
 * course's instructor of record (`gg_course_instructor_user_id` post meta).
 *
 * Nothing is exempt. Watch state (resume positions and satisfied watch gates)
 * was the one candidate for "derived, safe to drop", but a satisfied gate is
 * what lets a member complete a lesson they watched on another device, so
 * losing it costs them a re-watch.
 *
 * Asking only reads. Nothing here writes, provisions, or moves a row, and the
 * asker never reads a `gg_courses_*` table itself (ADR 0012).
 *
 * @since 1.48.0
 */
final class MemberMergeFootprint {

	public const FILTER_BLOCKERS   = 'gather_grove/member/merge_blockers';
	public const FILTER_RESPONDERS = 'gather_grove/member/merge_responders';
	public const SLUG              = 'gather-grove-courses';

	public const CODE_ENROLLMENTS  = 'course_enrollments';
	public const CODE_COHORTS      = 'cohort_places';
	public const CODE_PROGRESS     = 'lesson_progress';
	public const CODE_QUIZ         = 'quiz_attempts';
	public const CODE_CERTIFICATES = 'certificates';
	public const CODE_LIBRARY      = 'library_access';
	public const CODE_NOTES        = 'lesson_notes';
	public const CODE_WATCH        = 'watch_progress';
	public const CODE_STEPS        = 'step_checks';
	public const CODE_APPLICATIONS = 'course_applications';
	public const CODE_TEACHES      = 'teaches_courses';
	public const CODE_UNREADABLE   = 'could_not_check';

	/**
	 * Every `wp_gg_courses_*` table keyed on a Member, => the blocker code its
	 * rows raise. Enrollments raise a second code (cohort places) from the
	 * same rows.
	 *
	 * @var array<string, string>
	 */
	public const MEMBER_TABLES = array(
		'enrollments'    => self::CODE_ENROLLMENTS,
		'progress'       => self::CODE_PROGRESS,
		'quiz_attempts'  => self::CODE_QUIZ,
		'certificates'   => self::CODE_CERTIFICATES,
		'library_grants' => self::CODE_LIBRARY,
		'reflections'    => self::CODE_NOTES,
		'watch_state'    => self::CODE_WATCH,
		'step_checks'    => self::CODE_STEPS,
	);

	public function __construct(
		private readonly wpdb $wpdb,
		private readonly MemberContext $member_context
	) {}

	public function register_hooks(): void {
		add_filter( self::FILTER_RESPONDERS, array( $this, 'declare_responder' ) );
		add_filter( self::FILTER_BLOCKERS, array( $this, 'blockers' ), 10, 3 );
	}

	/**
	 * @param mixed $slugs
	 * @return list<string>
	 */
	public function declare_responder( $slugs ): array {
		$slugs   = is_array( $slugs ) ? $slugs : array();
		$slugs[] = self::SLUG;

		return array_values( array_unique( array_map( 'strval', $slugs ) ) );
	}

	/**
	 * @param mixed $blockers
	 * @param mixed $duplicate_id
	 * @param mixed $keeper_id
	 * @return array<int, mixed>
	 */
	public function blockers( $blockers, $duplicate_id = 0, $keeper_id = 0 ): array {
		$blockers = is_array( $blockers ) ? $blockers : array();
		$dup      = (int) $duplicate_id;
		$keep     = (int) $keeper_id;

		if ( $dup <= 0 ) {
			return $blockers;
		}

		$held = array_filter( $this->footprint( $dup ), static fn ( int $count ): bool => 0 !== $count );

		if ( array() === $held ) {
			return $blockers;
		}

		// null: no other account to compare with.
		$keeper_holds = ( $keep > 0 && $keep !== $dup ) ? array() !== array_filter( $this->footprint( $keep ) ) : null;
		$reverse      = false === $keeper_holds;
		$who          = self::who( $dup );

		if ( $reverse ) {
			$advice = __( 'Merge the other way round so they stay with the account you keep.', 'gather-grove-courses' );
		} elseif ( true === $keeper_holds ) {
			$advice = __( 'Both accounts have course records and Courses can’t combine them, so these two can’t be merged.', 'gather-grove-courses' );
		} else {
			$advice = __( 'Courses can’t move them to another account, so this one can’t be merged away.', 'gather-grove-courses' );
		}

		foreach ( $held as $code => $count ) {
			$blockers[] = array(
				'plugin'  => self::SLUG,
				'code'    => $count < 0 ? self::CODE_UNREADABLE : $code,
				'message' => self::holds( $code, $who, $count ) . ' ' . $advice,
				'reverse' => $reverse,
			);
		}

		return $blockers;
	}

	/**
	 * What Courses holds for one WordPress account, by blocker code. A count
	 * of -1 means the question could not be answered (a failed read), which
	 * blocks: silence must never read as "nothing here".
	 *
	 * @return array<string, int>
	 */
	public function footprint( int $user_id ): array {
		$out = array_fill_keys( array_values( self::MEMBER_TABLES ), 0 );

		$out[ self::CODE_COHORTS ]      = 0;
		$out[ self::CODE_APPLICATIONS ] = $this->pending_applications( $user_id );
		$out[ self::CODE_TEACHES ]      = $this->courses_taught( $user_id );

		$member_id = $this->member_context->member_id_for_user( $user_id );
		if ( $member_id <= 0 ) {
			return $out;
		}

		foreach ( self::MEMBER_TABLES as $suffix => $code ) {
			$out[ $code ] = $this->count( $suffix, $member_id );
		}

		$out[ self::CODE_COHORTS ] = $this->count( 'enrollments', $member_id, true );

		return $out;
	}

	/**
	 * Rows for one Member in one of our own tables.
	 */
	private function count( string $suffix, int $member_id, bool $in_a_cohort = false ): int {
		$wpdb  = $this->wpdb;
		$table = $wpdb->prefix . 'gg_courses_' . $suffix;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Our own table, from a literal suffix in MEMBER_TABLES; id parameterized. Asked once per merge preview.
		$count = $in_a_cohort
			? $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE member_id = %d AND cohort_id IS NOT NULL AND cohort_id > 0', $table, $member_id ) )
			: $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE member_id = %d', $table, $member_id ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		return null === $count ? -1 : (int) $count;
	}

	/**
	 * Approved applications still waiting to be redeemed by an enrollment —
	 * stashed on the WP account, so deleting it loses them.
	 */
	private function pending_applications( int $user_id ): int {
		$meta = get_user_meta( $user_id );
		if ( ! is_array( $meta ) ) {
			return 0;
		}

		$prefix = ApplicationApprovalListener::ENTRY_META_PREFIX;

		return count( array_filter( array_keys( $meta ), static fn ( $key ): bool => str_starts_with( (string) $key, $prefix ) ) );
	}

	/**
	 * Courses naming this account as instructor of record.
	 */
	private function courses_taught( int $user_id ): int {
		$ids = get_posts(
			array(
				'post_type'        => CoursePostType::POST_TYPE,
				'post_status'      => 'any',
				'fields'           => 'ids',
				'posts_per_page'   => -1,
				'no_found_rows'    => true,
				'suppress_filters' => false,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Asked once per merge preview.
				'meta_query'       => array(
					array(
						'key'   => TeachingAccess::META_KEY,
						'value' => (string) $user_id,
					),
				),
			)
		);

		return count( $ids );
	}

	/**
	 * "Josh Smith (duplicate)", or "The duplicate account" when it has no name.
	 */
	private static function who( int $user_id ): string {
		$user = get_userdata( $user_id );
		$name = false !== $user ? trim( (string) $user->display_name ) : '';

		if ( '' === $name ) {
			return __( 'The duplicate account', 'gather-grove-courses' );
		}

		/* translators: %s: the duplicate account's display name. */
		return sprintf( __( '%s (duplicate)', 'gather-grove-courses' ), $name );
	}

	/**
	 * The first sentence of a blocker: what the duplicate holds.
	 */
	private static function holds( string $code, string $who, int $count ): string {
		if ( $count < 0 ) {
			/* translators: %s: "Josh Smith (duplicate)". */
			return sprintf( __( 'Courses could not check what %s holds.', 'gather-grove-courses' ), $who );
		}

		switch ( $code ) {
			case self::CODE_ENROLLMENTS:
				/* translators: 1: "Josh Smith (duplicate)"; 2: number of courses. */
				return sprintf( _n( '%1$s is enrolled in %2$d course (counting any removed enrollment).', '%1$s is enrolled in %2$d courses (counting any removed enrollments).', $count, 'gather-grove-courses' ), $who, $count );
			case self::CODE_COHORTS:
				/* translators: 1: "Josh Smith (duplicate)"; 2: number of cohorts. */
				return sprintf( _n( '%1$s has a place in %2$d cohort.', '%1$s has places in %2$d cohorts.', $count, 'gather-grove-courses' ), $who, $count );
			case self::CODE_PROGRESS:
				/* translators: 1: "Josh Smith (duplicate)"; 2: number of lessons. */
				return sprintf( _n( '%1$s has progress on %2$d lesson.', '%1$s has progress on %2$d lessons.', $count, 'gather-grove-courses' ), $who, $count );
			case self::CODE_QUIZ:
				/* translators: 1: "Josh Smith (duplicate)"; 2: number of quiz attempts. */
				return sprintf( _n( '%1$s has %2$d quiz attempt.', '%1$s has %2$d quiz attempts.', $count, 'gather-grove-courses' ), $who, $count );
			case self::CODE_CERTIFICATES:
				/* translators: 1: "Josh Smith (duplicate)"; 2: number of certificates. */
				return sprintf( _n( '%1$s holds %2$d certificate.', '%1$s holds %2$d certificates.', $count, 'gather-grove-courses' ), $who, $count );
			case self::CODE_LIBRARY:
				/* translators: 1: "Josh Smith (duplicate)"; 2: number of all-access grants. */
				return sprintf( _n( '%1$s has %2$d all-access library grant.', '%1$s has %2$d all-access library grants.', $count, 'gather-grove-courses' ), $who, $count );
			case self::CODE_NOTES:
				/* translators: 1: "Josh Smith (duplicate)"; 2: number of lesson notes. */
				return sprintf( _n( '%1$s has written %2$d lesson note.', '%1$s has written %2$d lesson notes.', $count, 'gather-grove-courses' ), $who, $count );
			case self::CODE_WATCH:
				/* translators: 1: "Josh Smith (duplicate)"; 2: number of videos or recordings. */
				return sprintf( _n( '%1$s has saved watch progress on %2$d video or recording.', '%1$s has saved watch progress on %2$d videos or recordings.', $count, 'gather-grove-courses' ), $who, $count );
			case self::CODE_STEPS:
				/* translators: 1: "Josh Smith (duplicate)"; 2: number of videos. */
				return sprintf( _n( '%1$s has ticked off %2$d video inside a lesson.', '%1$s has ticked off %2$d videos inside lessons.', $count, 'gather-grove-courses' ), $who, $count );
			case self::CODE_APPLICATIONS:
				/* translators: 1: "Josh Smith (duplicate)"; 2: number of applications. */
				return sprintf( _n( '%1$s has %2$d approved course application waiting for its enrollment.', '%1$s has %2$d approved course applications waiting for their enrollments.', $count, 'gather-grove-courses' ), $who, $count );
			case self::CODE_TEACHES:
				/* translators: 1: "Josh Smith (duplicate)"; 2: number of courses. */
				return sprintf( _n( '%1$s is the instructor of %2$d course.', '%1$s is the instructor of %2$d courses.', $count, 'gather-grove-courses' ), $who, $count );
		}

		/* translators: %s: "Josh Smith (duplicate)". */
		return sprintf( __( '%s has course records.', 'gather-grove-courses' ), $who );
	}
}
