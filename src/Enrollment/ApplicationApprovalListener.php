<?php
/**
 * Application approval → free auto-enroll + redemption handshake.
 *
 * @package GatherGrove\Courses\Enrollment
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Enrollment;

use GatherGrove\Courses\Gating\ApplicationGate;
use GatherGrove\Courses\Support\Logger;
use GatherGrove\Courses\Support\MemberContext;

/**
 * The Courses subscriber to Forms' `gather_grove/forms/application_approved`
 * domain hook (workspace spec §5.2), plus the redemption closer on Courses' own
 * `enrollment_created`. Hook payloads only — no Forms classes.
 *
 * On approval of a Courses-targeted application:
 *
 *   1. Resolve the applicant to a WP user (identity user_id, else email). A
 *      guest identity with no WP user resolves to nothing: no auto-enroll, no
 *      stored redemption handle — the approval simply stays unredeemed (Forms
 *      keeps sending its reminder; documented, acceptable v1).
 *   2. Stash the entry uuid in user meta keyed by course
 *      ({@see self::ENTRY_META_PREFIX}) — the redemption handle. Forms has no
 *      identity→entry lookup API, so the uuid is captured here, at the only
 *      moment both sides hold it.
 *   3. **Free** course/cohort → auto-enroll immediately with
 *      `enrollment_source = 'application'` (spec §5.2). "Free" is determined
 *      conservatively ({@see self::is_free()}): nothing answers the
 *      `enroll_url` checkout seam AND no Booking package grants the course.
 *      If a purchase rail exists (or price can't be ruled out), the applicant
 *      pays through the normal path — approval never bypasses payment.
 *
 * On `enrollment_created` for any (member, course) holding a stashed uuid —
 * whether the enrollment arrived via this listener's free path, the purchased
 * `access_matrix` (`PurchaseListener`), or a manual add — fire
 * `gather_grove/forms/application_redeemed` with the uuid and drop the stash.
 * Forms locks the decision + stops its reminder sweep on that action (the
 * no-hard-dependency redemption channel, Forms v1.3 §2). Firing an action
 * nobody listens to (Forms deactivated) is harmless.
 */
final class ApplicationApprovalListener {

	/**
	 * User-meta key prefix for the approved-entry redemption handle; the course
	 * id is appended (`gg_courses_application_entry_{course_id}` = entry uuid).
	 */
	public const ENTRY_META_PREFIX = 'gg_courses_application_entry_';

	public function __construct(
		private readonly EnrollmentRepository $enrollments,
		private readonly CohortRepository $cohorts,
		private readonly EnrollmentService $service,
		private readonly MemberContext $members,
		private readonly Logger $logger
	) {}

	public function register_hooks(): void {
		add_action( 'gather_grove/forms/application_approved', array( $this, 'on_application_approved' ), 10, 4 );
		add_action( 'gather_grove/courses/enrollment_created', array( $this, 'on_enrollment_created' ), 10, 4 );
	}

	/**
	 * Handle an approved application for a Courses target: stash the
	 * redemption handle and auto-enroll when the offering is free.
	 *
	 * @param string               $entry_uuid The Forms entry (application) uuid.
	 * @param string               $form_uuid  The application form's uuid (unused — the target binds us).
	 * @param array<string, mixed> $context    Entry context carrying `application_for`.
	 * @param array<string, mixed> $identity   Applicant identity {email, user_id}.
	 */
	public function on_application_approved( string $entry_uuid, string $form_uuid, array $context, array $identity ): void {
		$course_id = ApplicationGate::course_id_from_context( $context );
		if ( $course_id <= 0 || '' === $entry_uuid ) {
			return;
		}

		$user = $this->resolve_user( $identity );
		if ( null === $user ) {
			// Guest applicant with no WP account: nothing to enroll or stash.
			// The approval stays unredeemed until they gain an account — v1
			// accepts that (spec §6.3 identity drift is likewise not bridged).
			return;
		}

		$member_id = $this->members->member_id_for_user( (int) $user->ID );
		if ( $member_id <= 0 ) {
			return;
		}

		if ( $this->enrollments->has_active( $member_id, $course_id ) ) {
			// Already enrolled — the approval is consumed by the existing
			// enrollment. Redeem straight away so the decision locks (spec §6.7).
			do_action( 'gather_grove/forms/application_redeemed', $entry_uuid );
			return;
		}

		// Stash the redemption handle BEFORE any enroll attempt so whichever
		// path creates the enrollment (free auto-enroll below, a later
		// purchase, or a manual add) closes the loop via on_enrollment_created.
		update_user_meta( (int) $user->ID, self::ENTRY_META_PREFIX . $course_id, $entry_uuid );

		if ( ! $this->is_free( $course_id, $member_id ) ) {
			return; // Paid: the approved email's CTA sends them to checkout.
		}

		$this->enroll( $member_id, $course_id, $this->cohort_for( $course_id, $context ) );
	}

	/**
	 * Close the redemption loop: an enrollment materialized for a (member,
	 * course) that holds an approved-application handle — tell Forms the
	 * approval was consumed and drop the stash.
	 *
	 * @param int $enrollment_id The new enrollment row id (unused).
	 * @param int $member_id     Enrolled Member (wp_gg_members.id).
	 * @param int $course_id     The course enrolled in.
	 * @param int $cohort_id     Cohort scope (unused — redemption is per course).
	 */
	public function on_enrollment_created( int $enrollment_id, int $member_id, int $course_id, int $cohort_id ): void {
		// ⚠ Through the seam, not `$user_id = $member_id`. The stash lives in
		// USER meta and the id arriving here is a Member id; the two spaces are
		// identity only until the Member table lands, and this listener would
		// then read a stranger's stashed application uuid and redeem it.
		$user_id = $this->members->wp_user_id_for_member( $member_id );
		if ( $user_id <= 0 || false === get_userdata( $user_id ) ) {
			return;
		}

		$entry_uuid = (string) get_user_meta( $user_id, self::ENTRY_META_PREFIX . $course_id, true );
		if ( '' === $entry_uuid ) {
			return;
		}

		/**
		 * The no-hard-dependency redemption channel (Forms v1.3 §2): Forms
		 * listens, marks the application redeemed, and locks the decision.
		 *
		 * @param string $entry_uuid The redeemed application's entry uuid.
		 */
		do_action( 'gather_grove/forms/application_redeemed', $entry_uuid );

		delete_user_meta( $user_id, self::ENTRY_META_PREFIX . $course_id );
	}

	// ---- Internals ----.

	/**
	 * Resolve the applicant identity to a WP user: `user_id` when it names a
	 * real user, else the (already-lowercased) application email.
	 *
	 * @param array<string, mixed> $identity Applicant identity {email, user_id}.
	 */
	private function resolve_user( array $identity ): ?\WP_User {
		$user_id = absint( $identity['user_id'] ?? 0 );
		if ( $user_id > 0 ) {
			$user = get_userdata( $user_id );
			if ( false !== $user ) {
				return $user;
			}
		}

		$email = trim( (string) ( $identity['email'] ?? '' ) );
		if ( '' !== $email ) {
			$user = get_user_by( 'email', $email );
			if ( false !== $user ) {
				return $user;
			}
		}

		return null;
	}

	/**
	 * Is this course free — i.e. provably not sold anywhere? Conservative by
	 * design (spec §5.2: only free offerings auto-grant): free requires BOTH
	 * that nothing answers the `enroll_url` checkout seam AND, when Booking is
	 * active, that no package grants the course (`ProductAccess`, checked via
	 * priced package still exists). Any doubt ⇒ not free ⇒ no auto-enroll.
	 */
	private function is_free( int $course_id, int $member_id ): bool {
		/** This filter is documented at its canonical site in PlayerView::render_enroll_cta(). */
		$checkout = (string) apply_filters( 'gather_grove/courses/enroll_url', '', $course_id, $member_id );
		if ( '' !== $checkout ) {
			return false;
		}

		if ( class_exists( '\GatherGrove\Booking\Services\ProductAccess' )
			&& is_callable( array( '\GatherGrove\Booking\Services\ProductAccess', 'find_package_granting_course' ) )
			&& (int) \GatherGrove\Booking\Services\ProductAccess::find_package_granting_course( $course_id ) > 0
		) {
			return false;
		}

		return true;
	}

	/**
	 * The cohort scope for a free auto-enroll: the target's cohort_id when it
	 * names a cohort of this course; null (course-scoped) otherwise.
	 *
	 * @param array<string, mixed> $context Entry context carrying `application_for`.
	 */
	private function cohort_for( int $course_id, array $context ): ?int {
		$cohort_id = ApplicationGate::cohort_id_from_context( $context );
		if ( $cohort_id <= 0 ) {
			return null;
		}

		$cohort = $this->cohorts->find_for_edit( $cohort_id );

		return null !== $cohort && $cohort['course_id'] === $course_id ? $cohort_id : null;
	}

	/**
	 * Create the application-sourced enrollment idempotently, announce it, and
	 * emit `course.enrolled` — through the same {@see EnrollmentService} as
	 * {@see PurchaseListener::enroll()}, which also revives a cancelled row so
	 * a member removed earlier can be approved back in.
	 */
	private function enroll( int $member_id, int $course_id, ?int $cohort_id ): void {
		$result = $this->service->enroll( $member_id, $course_id, ApplicationGate::SOURCE_APPLICATION, $cohort_id );

		if ( EnrollmentService::FAILED === $result['status'] ) {
			$this->logger->warning(
				'Failed to create enrollment from application_approved',
				array( 'course_id' => $course_id )
			);
		}
	}
}
