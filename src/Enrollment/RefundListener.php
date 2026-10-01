<?php
/**
 * Product-refund → enrollment revocation (courses-spec §10 Q7).
 *
 * @package GatherGrove\Courses\Enrollment
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Enrollment;

use GatherGrove\Core\Settings\SettingsManager;
use GatherGrove\Courses\Admin\SettingsPage;
use GatherGrove\Courses\Progress\ProgressRepository;
use GatherGrove\Courses\Support\Logger;

/**
 * The refund mirror of {@see PurchaseListener}. Subscribes to the ecosystem
 * `gather_grove/product_refunded` domain hook (the refund-side parallel of
 * `gather_grove/product_purchased`, ADR 0003 §2) and applies each affected
 * course's **refund policy** — the `gg_course_refund_policy` meta `CoursePostType`
 * already reserves (open-question §7; default `revoke_keep_progress`).
 *
 *   - `revoke_keep_progress` (default) — cancel the enrollment, keep Progress
 *     rows (so a re-purchase resumes where the Member left off).
 *   - `revoke_all` — cancel the enrollment **and** delete Progress rows.
 *   - `keep_access` — no-op (the studio honors access despite the refund).
 *
 * **No coupling to Booking code or to Stripe.** Booking owns the webhook and
 * fires the domain hook; Courses reacts. Affected enrollments are found by
 * `product_id` (what was actually granted), not by re-parsing the access_matrix,
 * so a refund revokes exactly what the purchase created.
 *
 * Idempotent: `EnrollmentRepository::cancel()` only transitions `active` rows, so
 * a replayed `charge.refunded` webhook re-firing the hook is a no-op.
 *
 * Note (Phase 3): like `product_purchased`, the `gather_grove/product_refunded`
 * **domain hook** is a bundle contract Booking ships on its refund path (today
 * Booking fires only the booking-scoped `gather_grove_booking_refunded_via_webhook`).
 * This listener is wired now so Courses is correct the moment Booking fires it.
 */
final class RefundListener {

	/**
	 * Refund-policy → { revoke enrollment, purge progress }. Pure + static so the
	 * decision table is unit-testable without WordPress. Unknown values fall back
	 * to the safe default (revoke, keep progress).
	 *
	 * @return array{revoke:bool, purge:bool}
	 */
	public static function policy_actions( string $policy ): array {
		return match ( $policy ) {
			'revoke_all'  => array(
				'revoke' => true,
				'purge'  => true,
			),
			'keep_access' => array(
				'revoke' => false,
				'purge'  => false,
			),
			default       => array(
				'revoke' => true,
				'purge'  => false,
			), // revoke_keep_progress
		};
	}

	public function __construct(
		private readonly EnrollmentRepository $enrollments,
		private readonly ProgressRepository $progress,
		private readonly Logger $logger,
		private readonly LibraryGrantRepository $library_grants
	) {}

	public function register_hooks(): void {
		add_action( 'gather_grove/product_refunded', array( $this, 'on_product_refunded' ), 10, 3 );
	}

	/**
	 * @param int                  $member_id     The refunded Member (wp_gg_members.id).
	 * @param int                  $product_id    The refunded Product.
	 * @param array<string, mixed> $access_matrix The Product's access_matrix (unused — we
	 *                                            revoke by what was granted; accepted for
	 *                                            signature parity with product_purchased).
	 */
	public function on_product_refunded( int $member_id, int $product_id, array $access_matrix = array() ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $access_matrix accepted for signature parity with product_purchased; we revoke by product_id.
		if ( $member_id <= 0 || $product_id <= 0 ) {
			return;
		}

		foreach ( $this->enrollments->active_for_product( $member_id, $product_id ) as $enrollment ) {
			$this->apply( $member_id, $enrollment['id'], $enrollment['course_id'] );
		}

		// All-access (Appendix A.3) carries no per-course enrollment rows, so revoke
		// the materialized library grant directly. Unconditional — refunding the
		// all-access Product ends all-access (progress, being per-course, is kept).
		// Idempotent: a no-op when this product granted no library access.
		if ( $this->library_grants->revoke( $member_id, $product_id ) ) {
			$this->logger->info(
				'Revoked all-access library grant on product refund',
				array( 'product_id' => $product_id )
			);
		}
	}

	/**
	 * Apply one course's refund policy to one enrollment.
	 */
	private function apply( int $member_id, int $enrollment_id, int $course_id ): void {
		$policy  = $this->refund_policy( $course_id );
		$actions = self::policy_actions( $policy );

		if ( ! $actions['revoke'] ) {
			return; // keep_access — leave the enrollment and progress untouched.
		}

		if ( ! $this->enrollments->cancel( $enrollment_id ) ) {
			return; // Already cancelled (idempotent replay) — nothing further to do.
		}

		if ( $actions['purge'] ) {
			$this->progress->delete_for_member_course( $member_id, $course_id );
		}

		/**
		 * Enrollment cancelled (courses-spec §5.1). Subscribers (Communities cohort
		 * space membership, etc.) react to the revocation.
		 *
		 * @param int    $enrollment_id The cancelled enrollment row id.
		 * @param string $reason        Why it was cancelled.
		 */
		do_action( 'gather_grove/courses/enrollment_cancelled', $enrollment_id, 'product_refunded' );

		$this->logger->info(
			'Revoked enrollment on product refund',
			array(
				'enrollment_id' => $enrollment_id,
				'course_id'     => $course_id,
				'policy'        => $policy,
				'purged'        => $actions['purge'],
			)
		);
	}

	/**
	 * Read a course's refund policy from meta, validated against the allowed set.
	 */
	private function refund_policy( int $course_id ): string {
		$allowed = array( 'revoke_keep_progress', 'revoke_all', 'keep_access' );
		$policy  = (string) get_post_meta( $course_id, 'gg_course_refund_policy', true );

		if ( in_array( $policy, $allowed, true ) ) {
			return $policy;
		}

		// No per-course override → fall back to the studio-wide default set on
		// Settings → Gather Grove Courses (Admin\SettingsPage, same key + the
		// 'gather_grove_courses' option prefix), then to the safe built-in default.
		$default = (string) SettingsManager::for( 'gather_grove_courses' )->get(
			SettingsPage::KEY_DEFAULT_REFUND_POLICY,
			SettingsPage::DEFAULT_REFUND_POLICY
		);

		return in_array( $default, $allowed, true ) ? $default : SettingsPage::DEFAULT_REFUND_POLICY;
	}
}
