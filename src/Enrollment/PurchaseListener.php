<?php
/**
 * Product-purchase → enrollment handshake (bundle-handshakes.md §2.1).
 *
 * @package GatherGrove\Courses\Enrollment
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Enrollment;

use GatherGrove\Courses\Bridge\BookingPurchases;
use GatherGrove\Courses\Support\Logger;
use GatherGrove\Courses\Support\MemberContext;

/**
 * Subscribes to the ecosystem `gather_grove/product_purchased` domain hook and
 * applies the **courses** slice of the Product's `access_matrix` (data-model.md
 * §3.1 — the frozen, consumable-now JSON contract). One purchase, one access
 * matrix, access applied across plugins.
 *
 * **Reads the access_matrix off the event, never off Booking's code** (the
 * decoupling that makes the eventual Product → core move transparent —
 * data-model §3.1, §6.1). The matrix shape this consumes:
 *
 *   "courses": { "access_tier": "library_full" | "single", "include_course_ids": [42, …] }
 *   "cohorts": { "auto_enroll_cohort_id": 17 }
 *
 * Unknown keys are ignored (forward compatibility, §2.1 failure modes). The
 * `library_full` all-access tier (Appendix A.3) grants the library with **no
 * per-course enrollment rows** — it is resolved at read time off the Member's
 * active Products, so this listener only writes rows for explicit course IDs and
 * cohort auto-enroll.
 *
 * Idempotent: enrollment creation is gated on `EnrollmentRepository::has_active()`
 * so Stripe webhook retries (which re-fire the event) don't double-enroll.
 *
 * **Which purchase (access & money B3, $-15).** `product_purchased` names the
 * product, not the purchase, so the purchase is learned from Booking's
 * `gather_grove_package_purchased( $client_package_id )`, which fires just
 * before it on every pack / membership / comp path; with none in flight (a
 * membership renewal) it is the member's newest live purchase of the
 * product, read from Booking's table ({@see BookingPurchases}). Each
 * enrollment the purchase creates or already finds active gets a grant row
 * ({@see EnrollmentGrantRepository}), so `RefundListener` can end exactly what
 * that purchase gave.
 *
 * Note (Phase 3): Booking emits the `product.purchased` *activity kind* today;
 * the `gather_grove/product_purchased` *domain hook* (the enrollment trigger) is
 * a bundle contract that fires when Booking wires it on the purchase path. This
 * listener is wired now so Courses is ready the moment it does. The positional
 * signature is read defensively against the documented "member_id + full
 * access_matrix" payload.
 */
final class PurchaseListener {

	/**
	 * Purchases Booking announced in this request and has not yet handed to
	 * `product_purchased`: product id => [ client_package_id, buyer WP user id ].
	 *
	 * @var array<int, array{0:int, 1:int}>
	 */
	private array $pending = array();

	public function __construct(
		private readonly EnrollmentService $service,
		private readonly Logger $logger,
		private readonly LibraryGrantRepository $library_grants,
		private readonly CohortRepository $cohorts,
		private readonly EnrollmentGrantRepository $grants,
		private readonly BookingPurchases $purchases,
		private readonly MemberContext $member_context
	) {}

	public function register_hooks(): void {
		add_action( 'gather_grove_package_purchased', array( $this, 'on_package_purchased' ), 10, 1 );
		add_action( 'gather_grove/product_purchased', array( $this, 'on_product_purchased' ), 10, 3 );
	}

	/**
	 * Booking's purchase-row announcement: remember which purchase the next
	 * `product_purchased` for its product is about.
	 *
	 * @param mixed $client_package_id The `gg_client_packages` row id (untrusted).
	 */
	public function on_package_purchased( $client_package_id ): void {
		$row = $this->purchases->purchase( (int) $client_package_id );
		if ( null === $row || $row['product_id'] <= 0 ) {
			return;
		}

		$this->pending[ $row['product_id'] ] = array( $row['id'], $row['user_id'] );
	}

	/**
	 * @param int                  $member_id     Purchasing Member (wp_gg_members.id).
	 * @param int                  $product_id    The purchased Product.
	 * @param array<string, mixed> $access_matrix The Product's full access_matrix (data-model §3.1).
	 */
	public function on_product_purchased( int $member_id, int $product_id, array $access_matrix = array() ): void {
		if ( $member_id <= 0 || array() === $access_matrix ) {
			return;
		}

		$now      = gmdate( 'Y-m-d H:i:s' );
		$purchase = isset( $access_matrix['courses'] ) || isset( $access_matrix['cohorts'] )
			? $this->purchase_for( $member_id, $product_id )
			: 0;
		unset( $this->pending[ $product_id ] );

		$this->apply_course_block( $member_id, $product_id, $access_matrix, $now, $purchase );
		$this->apply_cohort_block( $member_id, $product_id, $access_matrix, $now, $purchase );
	}

	/**
	 * The Booking purchase (`client_package_id`) this `product_purchased` is
	 * about, or 0 when unknown (Booking's rows unreadable, a non-package
	 * product). Booking's member id here is the buyer's WP user id.
	 */
	private function purchase_for( int $member_id, int $product_id ): int {
		if ( $product_id <= 0 ) {
			return 0;
		}

		$pending = $this->pending[ $product_id ] ?? null;
		unset( $this->pending[ $product_id ] );
		if ( null !== $pending && ( $pending[1] <= 0 || $pending[1] === $this->member_context->wp_user_id_for_member( $member_id ) ) ) {
			return $pending[0];
		}

		$live = $this->purchases->live_purchase_ids( $this->member_context->wp_user_id_for_member( $member_id ), array( $product_id ) );

		return null === $live || array() === $live ? 0 : $live[0];
	}

	/**
	 * Enroll the Member in the explicit `courses.include_course_ids`. The
	 * `library_full` tier is resolved at read time, not materialized here.
	 *
	 * @param array<string, mixed> $access_matrix
	 */
	private function apply_course_block( int $member_id, int $product_id, array $access_matrix, string $now, int $purchase ): void {
		$courses = $access_matrix['courses'] ?? null;
		if ( ! is_array( $courses ) ) {
			return;
		}

		// All-access tier (Appendix A.3): grant the whole library with no
		// per-course rows. Materialized so the read-time resolver
		// (LibraryAccessResolver) can answer without touching Booking's products.
		if ( 'library_full' === ( $courses['access_tier'] ?? '' ) ) {
			$this->library_grants->grant( $member_id, $product_id );
		}

		$course_ids = isset( $courses['include_course_ids'] ) && is_array( $courses['include_course_ids'] )
			? array_map( 'absint', $courses['include_course_ids'] )
			: array();

		foreach ( array_filter( $course_ids ) as $course_id ) {
			$this->enroll( $member_id, $course_id, null, $product_id, 'product_purchase', $now, $purchase );
		}
	}

	/**
	 * Apply `cohorts.auto_enroll_cohort_id` — a cohort-scoped enrollment. The
	 * cohort's course resolves through {@see CohortRepository::find_for_edit()}
	 * (cohorts are single-course by schema), completing the Phase-3 stub now that
	 * cohort CRUD exists.
	 *
	 * Known edge, unchanged by design: a Member already actively enrolled in the
	 * course (e.g. self-paced) keeps that enrollment as-is — `enroll()`'s
	 * idempotency gate is per (member, course), so the purchase does not upgrade
	 * the row to cohort-scoped. An upgrade path is a 1.1 question.
	 *
	 * @param array<string, mixed> $access_matrix
	 */
	private function apply_cohort_block( int $member_id, int $product_id, array $access_matrix, string $now, int $purchase ): void {
		$cohorts = $access_matrix['cohorts'] ?? null;
		if ( ! is_array( $cohorts ) ) {
			return;
		}

		$cohort_id = absint( $cohorts['auto_enroll_cohort_id'] ?? 0 );
		if ( $cohort_id <= 0 ) {
			return;
		}

		$cohort = $this->cohorts->find_for_edit( $cohort_id );
		if ( null === $cohort ) {
			// Inconsistent data: the Product's access_matrix names a cohort that
			// doesn't exist. Log and skip (§2.1 failure modes — never throw on
			// the purchase path).
			$this->logger->warning(
				'product_purchased access_matrix references an unknown cohort; skipping cohort auto-enroll',
				array(
					'member_id'  => $member_id,
					'cohort_id'  => $cohort_id,
					'product_id' => $product_id,
				)
			);
			return;
		}

		$this->enroll( $member_id, $cohort['course_id'], $cohort_id, $product_id, 'cohort_auto', $now, $purchase );
	}

	/**
	 * Create one enrollment idempotently and emit `course.enrolled`, through
	 * the shared {@see EnrollmentService} — which also revives a cancelled
	 * row, so a member who was refunded or removed and buys again is
	 * re-enrolled (member_course_uq allows one row per member + course; a
	 * second insert used to fail and leave a paying customer without access).
	 *
	 * The service fires Courses' follow-up domain hook (courses-spec §5.1)
	 * after the row exists so subscribers can act on it — Communities keeps a
	 * cohort Space's roster current off it; the domain hook, never the
	 * `course.enrolled` activity kind, is the control channel
	 * (activity-events.md §2.1):
	 *
	 *     do_action( 'gather_grove/courses/enrollment_created', $enrollment_id, $member_id, $course_id, $cohort_id )
	 *
	 * where `$cohort_id` is the cohort for a cohort-scoped enrollment, 0
	 * otherwise (added in 1.0.2 — additive).
	 *
	 * The purchase is linked to the enrollment whether it was just created or
	 * already active (a second purchase of the same pack), so ending either
	 * purchase leaves the place while the other still grants it.
	 */
	private function enroll( int $member_id, int $course_id, ?int $cohort_id, int $product_id, string $source, string $now, int $purchase ): void {
		if ( $course_id <= 0 ) {
			return;
		}

		$result = $this->service->enroll( $member_id, $course_id, $source, $cohort_id, $product_id, $now );

		if ( EnrollmentService::FAILED === $result['status'] ) {
			$this->logger->warning(
				'Failed to create enrollment from product_purchased',
				array(
					'course_id'  => $course_id,
					'product_id' => $product_id,
				)
			);
			return;
		}

		if ( $purchase > 0 && $result['enrollment_id'] > 0 ) {
			$this->grants->grant( $result['enrollment_id'], $purchase, $product_id );
		}
	}
}
