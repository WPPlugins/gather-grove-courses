<?php
/**
 * Ended access → enrollment revocation (courses-spec §10 Q7; access & money spec B3).
 *
 * @package GatherGrove\Courses\Enrollment
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Enrollment;

use GatherGrove\Core\Settings\SettingsManager;
use GatherGrove\Courses\Admin\SettingsPage;
use GatherGrove\Courses\Bridge\BookingPurchases;
use GatherGrove\Courses\Progress\ProgressRepository;
use GatherGrove\Courses\Support\Logger;
use GatherGrove\Courses\Support\MemberContext;

/**
 * The refund mirror of {@see PurchaseListener}: takes back what a purchase
 * gave when its access ends, applying each affected course's **refund policy**
 * (the `gg_course_refund_policy` meta, else the studio default on Settings →
 * Gather Grove Courses; built-in default `revoke_keep_progress`).
 *
 *   - `revoke_keep_progress` (default) — cancel the enrollment, keep Progress
 *     rows (so a re-purchase resumes where the Member left off).
 *   - `revoke_all` — cancel the enrollment **and** delete Progress rows.
 *   - `keep_access` — leave the enrollment (the studio honors access anyway).
 *
 * ## `gather_grove/product/access_ended` (access & money spec B3, Booking ≥ 1.249.0)
 *
 * One event per **purchase** (`client_package_id`) whose access ended — a
 * refund, a lost dispute, a cancel, a lapse, a defaulted plan, an expiry
 * (ecosystem-conventions §10.6). Revoked: the enrollments that purchase
 * granted (its {@see EnrollmentGrantRepository} rows), plus — for
 * enrollments written before grants were recorded — the member's active
 * enrollments naming the product. **Kept**, whatever the policy, while
 * anything else still grants the place: another recorded purchase that is
 * still live, or another live Booking purchase of the same product (read from
 * Booking's table, {@see BookingPurchases}). That is $-15: a member who bought
 * the same pack twice and had one refunded keeps their courses. The
 * all-access library grant follows the same rule.
 *
 * The enrollments are the HOLDER's (Booking enrolls under the holder's user);
 * the event's `member_id` is the billing contact, which for a dependent is
 * the payer, so the holder is resolved from `member_client_id`. `member_id`
 * 0 (a legacy row with no user) has nothing here to revoke.
 *
 * ## `gather_grove/product_refunded` (deprecated) — older Booking only
 *
 * Booking ≥ 1.249.0 still fires it from `end_access()`, right AFTER
 * `access_ended`, for the same purchase. Each `access_ended` handled here
 * records its (member, product); the `product_refunded` that follows for the
 * same pair is skipped, so nothing is revoked twice and the per-purchase rule
 * is not undone by the product-wide one. A Booking that never fires
 * `access_ended` (< 1.249.0) reaches the old behaviour unchanged: revoke every
 * active enrollment for (member, product) and the product's library grant.
 * Matched per request rather than on Booking's version: Booking's version
 * constant has a generic name, and a pair seen here is proof, not inference.
 *
 * **No coupling to Booking code or to Stripe.** Booking fires the domain hooks;
 * Courses reacts, reading Booking's tables only where the event leaves a
 * question open.
 *
 * Idempotent: `EnrollmentRepository::cancel()` only transitions `active` rows
 * and grant rows end once, so a replay fires nothing further.
 */
final class RefundListener {

	/** `access_ended` reasons (spec §3.2); anything else reads as "ended". */
	public const END_REASONS = array( 'refunded', 'disputed', 'cancelled', 'lapsed', 'defaulted', 'expired', 'checkout_expired' );

	/** The `enrollment_cancelled` reason for the legacy hook (kept verbatim). */
	public const REASON_LEGACY = 'product_refunded';

	/**
	 * `access_ended` (member:product) pairs handled this request, each waiting
	 * for the deprecated `product_refunded` Booking fires right after it.
	 *
	 * @var array<string, int>
	 */
	private array $ended_this_request = array();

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
		private readonly LibraryGrantRepository $library_grants,
		private readonly EnrollmentGrantRepository $grants,
		private readonly BookingPurchases $purchases,
		private readonly MemberContext $member_context
	) {}

	public function register_hooks(): void {
		add_action( 'gather_grove/product/access_ended', array( $this, 'on_access_ended' ), 10, 2 );
		add_action( 'gather_grove/product_refunded', array( $this, 'on_product_refunded' ), 10, 3 );
	}

	/**
	 * The `enrollment_cancelled` reason for an ended purchase:
	 * `access_ended:<reason>`, unknown reasons as `access_ended:ended`.
	 */
	public static function reason_for( string $access_reason ): string {
		return 'access_ended:' . ( in_array( $access_reason, self::END_REASONS, true ) ? $access_reason : 'ended' );
	}

	/**
	 * One purchase's access ended (ecosystem-conventions §10.6).
	 *
	 * @param mixed $member_id The billing contact's Member id (0 for a legacy row with no user).
	 * @param mixed $access    { client_package_id, product_id, product_type, reason,
	 *                         member_client_id, payer_user_id, refund_amount_cents,
	 *                         currency, matrix, source }.
	 */
	public function on_access_ended( $member_id, $access = array() ): void {
		$member_id = (int) $member_id;
		$access    = is_array( $access ) ? $access : array();
		$cp        = absint( $access['client_package_id'] ?? 0 );
		$product   = absint( $access['product_id'] ?? 0 );
		$reason    = self::reason_for( (string) ( $access['reason'] ?? '' ) );
		$holder    = $this->holder_member_id( $member_id, $access );

		// Both ids Booking may hand the deprecated hook that follows.
		$this->remember_ended( $member_id, $product );
		if ( $holder !== $member_id ) {
			$this->remember_ended( $holder, $product );
		}

		if ( $member_id <= 0 || $holder <= 0 ) {
			$this->logger->info(
				'Access ended for a purchase with no member; nothing to revoke',
				array(
					'client_package_id' => $cp,
					'product_id'        => $product,
				)
			);
			return;
		}

		// What this purchase granted, then close its grants.
		$candidates = array();
		foreach ( $this->enrollments->active_by_ids( $this->grants->active_enrollment_ids_for_purchase( $cp ) ) as $row ) {
			$candidates[ $row['id'] ] = $row;
		}
		$this->grants->end_for_purchase( $cp );

		// Enrollments from before grants were recorded name only the product.
		if ( $product > 0 ) {
			foreach ( $this->enrollments->active_for_product( $holder, $product ) as $row ) {
				$candidates[ $row['id'] ] ??= array(
					'id'         => $row['id'],
					'member_id'  => $holder,
					'course_id'  => $row['course_id'],
					'product_id' => $product,
				);
			}
		}

		foreach ( $candidates as $row ) {
			$still = $this->still_granted_by( $row, $cp, $product );
			if ( $still > 0 ) {
				$this->logger->info(
					'Kept enrollment: another purchase still grants it',
					array(
						'enrollment_id'     => $row['id'],
						'course_id'         => $row['course_id'],
						'client_package_id' => $cp,
						'still_granted_by'  => $still,
					)
				);
				continue;
			}
			$this->apply( $row['member_id'], $row['id'], $row['course_id'], $reason );
		}

		if ( $product > 0 ) {
			$this->revoke_library_grant( $holder, $product, $cp );
		}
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

		if ( $this->consume_ended( $member_id, $product_id ) ) {
			$this->logger->debug(
				'Skipped product_refunded: access_ended already handled this purchase',
				array( 'product_id' => $product_id )
			);
			return;
		}

		foreach ( $this->enrollments->active_for_product( $member_id, $product_id ) as $enrollment ) {
			$this->apply( $member_id, $enrollment['id'], $enrollment['course_id'], self::REASON_LEGACY );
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
	 * The purchase that still grants this enrollment once `$cp` has ended, or
	 * 0 when none does. A recorded grant whose purchase Booking can't confirm
	 * (rows unreadable) is trusted; one Booking shows ended is not. A live
	 * Booking purchase of the product found without a grant row (bought before
	 * 1.48.4) gets one now, so the next end is exact.
	 *
	 * @param array{id:int, member_id:int, course_id:int, product_id:int} $row
	 */
	private function still_granted_by( array $row, int $cp, int $product ): int {
		$recorded = array_values( array_diff( $this->grants->active_purchase_ids_for_enrollment( $row['id'] ), array( $cp ) ) );
		if ( array() !== $recorded ) {
			$live = $this->purchases->live_among( $recorded );
			if ( null === $live ) {
				return $recorded[0];
			}
			if ( array() !== $live ) {
				return $live[0];
			}
		}

		$live = $this->purchases->live_purchase_ids(
			$this->member_context->wp_user_id_for_member( $row['member_id'] ),
			array( $product, $row['product_id'] ),
			$cp
		);
		if ( null === $live || array() === $live ) {
			return 0;
		}

		$other = $this->purchases->purchase( $live[0] );
		$this->grants->grant( $row['id'], $live[0], null === $other ? $product : $other['product_id'] );

		return $live[0];
	}

	/**
	 * End the all-access grant the product gave, unless the member holds
	 * another live purchase of it.
	 */
	private function revoke_library_grant( int $member_id, int $product_id, int $cp ): void {
		$live = $this->purchases->live_purchase_ids( $this->member_context->wp_user_id_for_member( $member_id ), array( $product_id ), $cp );
		if ( null !== $live && array() !== $live ) {
			return;
		}

		if ( $this->library_grants->revoke( $member_id, $product_id ) ) {
			$this->logger->info(
				'Revoked all-access library grant on ended access',
				array(
					'product_id'        => $product_id,
					'client_package_id' => $cp,
				)
			);
		}
	}

	/**
	 * The Member the purchase's enrollments are under: the holder
	 * (`member_client_id`'s user), falling back to the event's member.
	 *
	 * @param array<string, mixed> $access
	 */
	private function holder_member_id( int $member_id, array $access ): int {
		$user = $this->purchases->user_id_for_client( absint( $access['member_client_id'] ?? 0 ) );
		if ( $user > 0 ) {
			$holder = $this->member_context->member_id_for_user( $user );
			if ( $holder > 0 ) {
				return $holder;
			}
		}

		return $member_id;
	}

	private function remember_ended( int $member_id, int $product_id ): void {
		if ( $member_id <= 0 || $product_id <= 0 ) {
			return;
		}
		$key                              = $member_id . ':' . $product_id;
		$this->ended_this_request[ $key ] = ( $this->ended_this_request[ $key ] ?? 0 ) + 1;
	}

	private function consume_ended( int $member_id, int $product_id ): bool {
		$key = $member_id . ':' . $product_id;
		if ( ( $this->ended_this_request[ $key ] ?? 0 ) <= 0 ) {
			return false;
		}
		--$this->ended_this_request[ $key ];

		return true;
	}

	/**
	 * Apply one course's refund policy to one enrollment.
	 */
	private function apply( int $member_id, int $enrollment_id, int $course_id, string $reason ): void {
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
		 * @param string $reason        Why it was cancelled: `access_ended:<reason>`
		 *                              (refunded, disputed, cancelled, lapsed, defaulted,
		 *                              expired, checkout_expired, ended) for an ended
		 *                              purchase; `product_refunded` from older Booking.
		 */
		do_action( 'gather_grove/courses/enrollment_cancelled', $enrollment_id, $reason );

		$this->logger->info(
			'Revoked enrollment on ended access',
			array(
				'enrollment_id' => $enrollment_id,
				'course_id'     => $course_id,
				'policy'        => $policy,
				'purged'        => $actions['purge'],
				'reason'        => $reason,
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
