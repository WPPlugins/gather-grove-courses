<?php
/**
 * Cross-plugin cohort read facade.
 *
 * @package GatherGrove\Courses\PublicApi
 */

declare(strict_types=1);

namespace GatherGrove\Courses\PublicApi;

use GatherGrove\Courses\Enrollment\CohortRepository;
use GatherGrove\Courses\Enrollment\EnrollmentRepository;
use GatherGrove\Courses\Plugin;

/**
 * The sanctioned cross-plugin read surface for cohort rosters (core ADR 0012
 * open decision 2) — static entry points in the `PublicApi` namespace,
 * mirroring the Booking P3 facade lean (`PublicApi\Sessions` / `Attendance`),
 * so siblings never touch Courses' tables or container wiring.
 *
 * Consumers today:
 *
 * - **Communities** Slice 6 reads the spawn-time roster snapshot when it
 *   provisions a cohort Space on `gather_grove/cohort_created`, then keeps
 *   membership current off `gather_grove/courses/enrollment_created`.
 * - **Communities** also shows a cohort's shared progress in its room
 *   ({@see self::progress()}).
 * - **Pulse** reads a Member's cohorts for the `cohort.starts_on` /
 *   `cohort.ends_on` sequence anchors and the cohort-as-pipeline view.
 *
 * ⚠ Those two want opposite directions, and until Pulse asked, only one of them
 * existed. `active_member_ids()` answers cohort → members; `for_member()`
 * answers member → cohorts. A facade that offers one direction reads as
 * complete right up until somebody needs the other.
 *
 * Every method degrades to an empty result when Courses hasn't booted (the
 * facade may be called from a sibling's hook before/without this plugin's
 * services) — callers treat "no data" and "not available" identically.
 */
final class Cohorts {

	/**
	 * Static facade — never instantiated.
	 */
	private function __construct() {
	}

	/**
	 * The cohorts a Member is actively enrolled in, most recent start first.
	 *
	 * ⚠ Includes `ends_on`, which no read surface has ever exposed even though
	 * the column has existed since the initial schema — a consumer looking for
	 * "when does this cohort finish" would reasonably have concluded it was not
	 * stored, and Pulse's spec listed the anchor as blocked on a migration that
	 * was never needed.
	 *
	 * Active enrollments only: anchoring a retreat sequence to a cohort somebody
	 * withdrew from is how a packing list reaches a person who is not coming.
	 *
	 * @param int $member_id `wp_gg_members.id` (identity with the WP user id).
	 * @return list<array{id:int, name:string, course_id:int, status:string, starts_on:?string, ends_on:?string}>
	 *         Empty when the Member is in no cohort, or Courses hasn't booted.
	 */
	public static function for_member( int $member_id ): array {
		if ( $member_id <= 0 ) {
			return array();
		}

		$plugin = Plugin::instance();
		if ( ! $plugin->has( 'cohorts.repository' ) ) {
			return array();
		}

		/** @var CohortRepository $cohorts */
		$cohorts = $plugin->get( 'cohorts.repository' );

		return $cohorts->list_for_member( $member_id );
	}

	/**
	 * The Members actively enrolled in a cohort, for the cohort-Space roster
	 * snapshot. Cohort-scoped enrollments only; cancelled enrollments excluded.
	 *
	 * @param int $cohort_id The `wp_gg_courses_cohorts.id`.
	 * @return list<int> `wp_gg_members.id` values (identity with the WP user id
	 *                   under the frozen data-model §2.1 contract). Empty when
	 *                   the cohort is unknown, has no active enrollments, or
	 *                   Courses hasn't booted.
	 */
	public static function active_member_ids( int $cohort_id ): array {
		if ( $cohort_id <= 0 ) {
			return array();
		}

		$plugin = Plugin::instance();
		if ( ! $plugin->has( 'enrollments.repository' ) ) {
			return array();
		}

		/** @var EnrollmentRepository $enrollments */
		$enrollments = $plugin->get( 'enrollments.repository' );

		return $enrollments->active_member_ids_for_cohort( $cohort_id );
	}

	/**
	 * A cohort's shared progress: the module it is on and the share of that
	 * module's lessons its active members have finished, as one figure for
	 * the group (never per person). Communities shows it in the cohort's room.
	 *
	 * @param int $cohort_id The `wp_gg_courses_cohorts.id`.
	 * @return array{course_id: int, module_id: int, module_title: string, percent: int, finished: bool}|null
	 *         Null when there is nothing to show, or this build does not offer it.
	 */
	public static function progress( int $cohort_id ): ?array {
		if ( $cohort_id <= 0 ) {
			return null;
		}

		$plugin = Plugin::instance();
		if ( ! $plugin->has( 'cohorts.progress' ) ) {
			return null;
		}

		return $plugin->get( 'cohorts.progress' )->for_cohort( $cohort_id );
	}
}
