<?php
/**
 * Enroll and unenroll, the way every enrollment path announces it.
 *
 * @package GatherGrove\Courses\Enrollment
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Enrollment;

use GatherGrove\Courses\Activity\ActivityEmitter;

defined( 'ABSPATH' ) || exit;

/**
 * The enrollment choke point: a member enrolling themselves in an open course
 * ({@see OpenEnrollment}, source `self_enroll`), a studio adding or removing
 * someone from the course builder (`REST\MembersController`, source
 * `manual`), a purchase ({@see PurchaseListener}, `product_purchase` /
 * `cohort_auto`) and an approved application
 * ({@see ApplicationApprovalListener}, `application`).
 *
 * It writes through the same {@see EnrollmentRepository} the purchase and
 * application listeners use and announces exactly what they announce: the
 * `gather_grove/courses/enrollment_created` domain hook (4 args, cohort 0 for
 * a non-cohort enrollment) and the `course.enrolled` activity with the
 * `enrollment_source`. So Pulse, Communities and Notion Sync see a self-enroll
 * or a manual add the same way they see a purchase.
 *
 * Idempotent per (member, course): an active enrollment is returned as
 * `existing`, never duplicated, and nothing fires for it.
 */
final class EnrollmentService {

	public const SOURCE_SELF_ENROLL = 'self_enroll';
	public const SOURCE_MANUAL      = 'manual';

	public const CREATED   = 'created';
	public const EXISTING  = 'existing';
	public const FAILED    = 'failed';
	public const NOT_FOUND = 'not_found';

	public function __construct(
		private readonly EnrollmentRepository $enrollments,
		private readonly ActivityEmitter $activity
	) {}

	/**
	 * Enroll a Member in a course.
	 *
	 * @param int         $member_id   The Member (wp_gg_members.id).
	 * @param int         $course_id   The course (gg_course post ID).
	 * @param string      $source      `enrollment_source` recorded on the row and the event.
	 * @param int|null    $cohort_id   Cohort when the enrollment is cohort-scoped.
	 * @param int|null    $product_id  The purchased Product, for a purchase.
	 * @param string|null $occurred_at Event time (UTC MySQL datetime); now when null.
	 * @return array{status:string, enrollment_id:int}
	 */
	public function enroll( int $member_id, int $course_id, string $source, ?int $cohort_id = null, ?int $product_id = null, ?string $occurred_at = null ): array {
		if ( $member_id <= 0 || $course_id <= 0 ) {
			return array(
				'status'        => self::FAILED,
				'enrollment_id' => 0,
			);
		}

		$existing = $this->enrollments->active_id( $member_id, $course_id );
		if ( $existing > 0 ) {
			return array(
				'status'        => self::EXISTING,
				'enrollment_id' => $existing,
			);
		}

		// A removed or refunded member keeps their (cancelled) row — revive it.
		$args = array(
			'cohort_id'  => $cohort_id,
			'product_id' => $product_id,
		);

		$enrollment_id = $this->enrollments->reactivate( $member_id, $course_id, $source, $args );
		if ( $enrollment_id <= 0 ) {
			$enrollment_id = $this->enrollments->create(
				$member_id,
				$course_id,
				$args + array( 'enrollment_source' => $source )
			);
		}
		if ( $enrollment_id <= 0 ) {
			return array(
				'status'        => self::FAILED,
				'enrollment_id' => 0,
			);
		}

		/** This action is documented in src/Enrollment/PurchaseListener.php */
		do_action( 'gather_grove/courses/enrollment_created', $enrollment_id, $member_id, $course_id, (int) ( $cohort_id ?? 0 ) );

		$this->activity->course_enrolled( $member_id, $course_id, $source, $cohort_id, $occurred_at ?? gmdate( 'Y-m-d H:i:s' ) );

		return array(
			'status'        => self::CREATED,
			'enrollment_id' => $enrollment_id,
		);
	}

	/**
	 * Restore a removed (cancelled) enrollment — the Members panel's Restore.
	 *
	 * Exactly the re-add path: {@see self::enroll()} with source `manual`,
	 * which revives this same row through
	 * {@see EnrollmentRepository::reactivate()} (the unique key allows one row
	 * per member and course) and fires `enrollment_created` and the
	 * `course.enrolled` activity. A cancel never touches Progress rows, so the
	 * member picks up where they left off.
	 *
	 * @param int      $enrollment_id The cancelled enrollment row.
	 * @param int|null $cohort_id     The cohort to restore them into; the
	 *                                caller decides whether their old one
	 *                                still applies. Null ⇒ no cohort.
	 * @return array{status:string, enrollment_id:int} `created` when restored,
	 *                                                 `existing` when it was already active.
	 */
	public function restore( int $enrollment_id, ?int $cohort_id = null ): array {
		$row = $this->enrollments->find( $enrollment_id );
		if ( null === $row ) {
			return array(
				'status'        => self::NOT_FOUND,
				'enrollment_id' => 0,
			);
		}

		if ( 'active' === $row['status'] ) {
			return array(
				'status'        => self::EXISTING,
				'enrollment_id' => $row['id'],
			);
		}

		return $this->enroll( $row['member_id'], $row['course_id'], self::SOURCE_MANUAL, $cohort_id );
	}

	/**
	 * Cancel an active enrollment. Progress is kept, so re-adding the member
	 * picks up where they left off. False when it was not active.
	 *
	 * @param int    $enrollment_id The enrollment row.
	 * @param string $reason        Passed on to `enrollment_cancelled` subscribers.
	 */
	public function unenroll( int $enrollment_id, string $reason ): bool {
		if ( ! $this->enrollments->cancel( $enrollment_id ) ) {
			return false;
		}

		/** This action is documented in src/Enrollment/RefundListener.php */
		do_action( 'gather_grove/courses/enrollment_cancelled', $enrollment_id, $reason );

		return true;
	}
}
