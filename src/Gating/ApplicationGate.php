<?php
/**
 * Application-gated enrollment — the Courses gate (workspace spec §5.2, Phase B).
 *
 * @package GatherGrove\Courses\Gating
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Gating;

use GatherGrove\Courses\Enrollment\EnrollmentRepository;
use GatherGrove\Courses\PostTypes\CoursePostType;
use GatherGrove\Courses\Support\EnrollCtaSlot;
use GatherGrove\Courses\Support\MemberContext;

/**
 * The Courses half of the application-gated enrollment feature
 * (`../../docs/application-gated-enrollment-spec.md` §5.2): a course (or a
 * specific cohort of it) can declare "requires an application" by storing a GG
 * Forms form uuid; enrolling then additionally requires an **approved**
 * application for that exact target. Forms owns the application record and the
 * whole review workflow — Courses holds **no approval state machine** and only
 * asks Forms the one question its seam answers.
 *
 * The seam:
 *
 *     apply_filters( 'gather_grove/forms/application_state',
 *         'none', $form_uuid, $identity, $context_match )
 *         → 'none'|'pending'|'approved'|'declined'
 *
 * All Forms traffic is hook-shaped (payloads + filter names, never Forms
 * classes), so Forms being inactive simply leaves the filter unanswered and the
 * gate applies the per-course `application_fallback` ('block' default / 'open'
 * — spec §6.4: gates fail closed unless the studio opts out).
 *
 * **The canonical gate target** (the `application_for` context every caller
 * must build identically, because Forms matches on an exact hash of it):
 *
 *     { plugin: 'courses', type: 'course', id: <course_id> }              — course-level gate
 *     { plugin: 'courses', type: 'course', id: <course_id>,
 *       cohort_id: <cohort_id> }                                         — per-cohort override
 *
 * `cohort_id` is present **only** when a per-cohort form override is configured
 * for that cohort ({@see self::resolve()}); a cohort merely riding the
 * course-level gate shares the course-level target, so one approval covers the
 * course however the buyer lands in it. The same resolution is used by the
 * enroll gate, the Apply CTA state check, and the submission-context bridge
 * ({@see \GatherGrove\Courses\Bridge\FormsContextBridge}) — one shape, three
 * call sites.
 *
 * Enforcement points: {@see EnrollmentEligibility::CAN_ENROLL_FILTER} — the
 * eligibility seam the Catalog / Enroll surfaces consult — and Booking's
 * {@see self::CHECKOUT_ALLOWED_FILTER} (Booking ≥ 1.62.0), which vetoes the
 * hosted-Stripe course-checkout rail before a Checkout Session is created so a
 * direct checkout URL cannot bypass the gate. The purchased-access
 * path (`PurchaseListener`) is deliberately not blocked post-payment (spec
 * §5.2: approval happens *before* payment because the Apply CTA replaces the
 * buy CTA until the state is 'approved'). Note the seam carries no cohort, so a
 * course gated **only** by per-cohort overrides (no course-level uuid) is
 * advisory at the CTA, not enforced here — set the course-level uuid to enforce.
 */
final class ApplicationGate {

	public const META_FORM_UUID         = 'gg_course_application_form_uuid';
	public const META_FALLBACK          = 'gg_course_application_fallback';
	public const META_PAGE_URL          = 'gg_course_application_page_url';
	public const META_COHORT_FORM_UUIDS = 'gg_course_cohort_application_form_uuids';

	/**
	 * Per-cohort override value that drops the gate for that cohort entirely
	 * (spec §5.2 — "a later cohort can change forms or drop the gate").
	 */
	public const COHORT_UNGATED = 'none';

	public const FALLBACK_BLOCK = 'block';
	public const FALLBACK_OPEN  = 'open';

	/**
	 * The Forms-owned state-lookup seam (Forms v1.3 §1). Referenced by name
	 * only — never a Forms class.
	 */
	public const STATE_FILTER = 'gather_grove/forms/application_state';

	/**
	 * Booking's hosted-Stripe course-checkout veto seam (Booking ≥ 1.62.0,
	 * booking-contract.md §4): applied in `CourseCheckout::handle_redirect()`
	 * before the Checkout Session is created, only when a course_id rides on
	 * the request. Referenced by name only — never a Booking class.
	 */
	public const CHECKOUT_ALLOWED_FILTER = 'gather_grove/booking/course_checkout_allowed';

	/**
	 * Companion seam: where a denied course checkout should land when Booking
	 * has no referer to bounce back to (booking-contract.md §4).
	 */
	public const CHECKOUT_DENIED_REDIRECT_FILTER = 'gather_grove/booking/course_checkout_denied_redirect';

	/**
	 * The enrollment_source value application-granted enrollments carry
	 * (spec §5.2 — added to the source vocabulary beside 'manual',
	 * 'product_purchase', 'cohort_auto', 'learndash_import').
	 */
	public const SOURCE_APPLICATION = 'application';

	public function __construct(
		private readonly MemberContext $members,
		private readonly EnrollmentRepository $enrollments
	) {}

	/**
	 * Subscribe the gate + the next-step-URL answer. Both hooks are inert
	 * until a course stores a form uuid / Forms asks for a next step.
	 */
	public function register_hooks(): void {
		add_filter( EnrollmentEligibility::CAN_ENROLL_FILTER, array( $this, 'filter_can_enroll' ), 10, 3 );
		add_filter( 'gather_grove/forms/application_next_step_url', array( $this, 'filter_next_step_url' ), 10, 3 );
		add_filter( self::CHECKOUT_ALLOWED_FILTER, array( $this, 'filter_course_checkout_allowed' ), 10, 4 );
		add_filter( self::CHECKOUT_DENIED_REDIRECT_FILTER, array( $this, 'filter_course_checkout_denied_redirect' ), 10, 4 );
	}

	// ---- Gate configuration reads ----.

	/**
	 * Resolve the effective gate for a course (+ optional cohort): the form
	 * uuid and the canonical `application_for` target. `['', ...]` = ungated.
	 *
	 * Resolution: a per-cohort override (when `$cohort_id` names one) wins —
	 * `COHORT_UNGATED` drops the gate for that cohort, a uuid re-targets it and
	 * puts `cohort_id` into the target. Otherwise the course-level uuid applies
	 * with the course-level target (cohort_id omitted).
	 *
	 * @return array{0: string, 1: array<string, int|string>} [form_uuid, application_for target].
	 */
	public function resolve( int $course_id, int $cohort_id = 0 ): array {
		$course_target = array(
			'plugin' => 'courses',
			'type'   => 'course',
			'id'     => $course_id,
		);

		if ( $cohort_id > 0 ) {
			$overrides = get_post_meta( $course_id, self::META_COHORT_FORM_UUIDS, true );
			$override  = is_array( $overrides ) ? (string) ( $overrides[ $cohort_id ] ?? '' ) : '';

			if ( self::COHORT_UNGATED === $override ) {
				return array( '', $course_target );
			}
			if ( '' !== $override ) {
				return array( $override, $course_target + array( 'cohort_id' => $cohort_id ) );
			}
		}

		return array( (string) get_post_meta( $course_id, self::META_FORM_UUID, true ), $course_target );
	}

	/**
	 * Is this course (or cohort of it) application-gated at all?
	 */
	public function is_gated( int $course_id, int $cohort_id = 0 ): bool {
		return '' !== $this->resolve( $course_id, $cohort_id )[0];
	}

	/**
	 * The fallback behavior when Forms cannot answer (inactive / seam
	 * unregistered — spec §6.4): 'block' (default) or 'open'.
	 */
	public function fallback( int $course_id ): string {
		$fallback = (string) get_post_meta( $course_id, self::META_FALLBACK, true );

		return self::FALLBACK_OPEN === $fallback ? self::FALLBACK_OPEN : self::FALLBACK_BLOCK;
	}

	/**
	 * The page the Apply CTA links to — a studio page embedding the application
	 * form via `[gather_grove_form id="…" course_id="…"]` (the scalar hint the
	 * submission-context bridge promotes to the canonical target). '' = no CTA
	 * destination configured; surfaces render the apply notice without a button.
	 */
	public function application_page_url( int $course_id ): string {
		return (string) get_post_meta( $course_id, self::META_PAGE_URL, true );
	}

	// ---- State lookup ----.

	/**
	 * Is the Forms application seam present to answer state lookups? The
	 * filter registration is the contract (Forms registers it at boot); the
	 * class_exists is a belt-and-braces secondary signal.
	 */
	public function forms_active(): bool {
		return has_filter( self::STATE_FILTER )
			|| class_exists( '\GatherGrove\Forms\Applications\ApprovalManager' );
	}

	/**
	 * The Member's application state for a course/cohort target:
	 * 'none'|'pending'|'approved'|'declined'. Returns 'none' for an anonymous
	 * viewer or an identity-less member — a logged-out visitor can never be
	 * approved (they apply first, spec §5.2).
	 */
	public function state( int $member_id, int $course_id, int $cohort_id = 0 ): string {
		list( $form_uuid, $target ) = $this->resolve( $course_id, $cohort_id );
		if ( '' === $form_uuid ) {
			return 'none';
		}

		$identity = $this->identity_for_member( $member_id );
		if ( '' === $identity['email'] && $identity['user_id'] <= 0 ) {
			return 'none';
		}

		/** This filter is documented in {@see self::STATE_FILTER}. */
		return (string) apply_filters(
			self::STATE_FILTER,
			'none',
			$form_uuid,
			$identity,
			array( 'application_for' => $target )
		);
	}

	/**
	 * The Forms identity shape for a Member. Under the frozen data-model §2.1
	 * contract `member_id` is identity with the WP user id (the same reality
	 * `EnrollmentRepository::active_member_ids_for_cohort()` documents), so the
	 * WP user record supplies the email half of the identity.
	 *
	 * @return array{email: string, user_id: int}
	 */
	public function identity_for_member( int $member_id ): array {
		// Through the seam. This identity is hash-matched by Forms against the
		// application entry, so resolving the wrong WP user here would attach a
		// stranger's approval to this member.
		$wp_user_id = $this->members->wp_user_id_for_member( $member_id );
		$user       = $wp_user_id > 0 ? get_userdata( $wp_user_id ) : false;

		return array(
			'email'   => false !== $user ? strtolower( (string) $user->user_email ) : '',
			'user_id' => false !== $user ? (int) $user->ID : 0,
		);
	}

	// ---- The enroll gate ----.

	/**
	 * `gather_grove/courses/can_enroll` subscriber: an application-gated course
	 * requires state 'approved' on top of whatever the prerequisite resolver
	 * (and any other subscriber) already decided. Never grants — only narrows.
	 *
	 * @param bool $can       Eligibility so far.
	 * @param int  $member_id The Member (wp_gg_members.id); 0 = anonymous.
	 * @param int  $course_id The course (gg_course post ID).
	 */
	public function filter_can_enroll( bool $can, int $member_id, int $course_id ): bool {
		if ( ! $can || ! $this->is_gated( $course_id ) ) {
			return $can;
		}

		if ( ! $this->forms_active() ) {
			return self::FALLBACK_OPEN === $this->fallback( $course_id ) ? $can : false;
		}

		return 'approved' === $this->state( $member_id, $course_id );
	}

	// ---- The hosted-Stripe checkout gate (Booking ≥ 1.62.0) ----.

	/**
	 * {@see self::CHECKOUT_ALLOWED_FILTER} subscriber: the same gate as
	 * {@see filter_can_enroll()}, applied at Booking's course-checkout rail so
	 * a direct checkout URL is not a bypass of the Apply CTA. Booking hands us
	 * the WP user id; the Member resolves through the `resolve_member_id` seam
	 * (a user with no Member record can never be approved). A member with an
	 * active enrollment in the course passes without an application. Never
	 * grants — only narrows. Cohort-level-only gating stays advisory here, matching
	 * the CAN_ENROLL seam (the checkout request carries no cohort).
	 *
	 * @param bool $allowed    Verdict so far.
	 * @param int  $course_id  The course riding the checkout request.
	 * @param int  $package_id The course-access package being bought (unused).
	 * @param int  $user_id    The purchasing WP user id; 0 = anonymous.
	 */
	public function filter_course_checkout_allowed( bool $allowed, int $course_id, int $package_id, int $user_id ): bool {
		if ( ! $allowed || ! $this->is_gated( $course_id ) ) {
			return $allowed;
		}

		$member_id = $this->members->member_id_for_user( $user_id );

		// Someone already in the course has nothing left to apply for: the
		// gate is about getting in. A balance or add-on package that grants
		// the same course must stay buyable for a student staff enrolled by
		// hand, who has no application on file (chakrabreathing, 2026-12).
		if ( $member_id > 0 && $this->enrollments->has_active( $member_id, $course_id ) ) {
			return $allowed;
		}

		if ( ! $this->forms_active() ) {
			return self::FALLBACK_OPEN === $this->fallback( $course_id ) ? $allowed : false;
		}

		return 'approved' === $this->state( $member_id, $course_id ) ? $allowed : false;
	}

	/**
	 * {@see self::CHECKOUT_DENIED_REDIRECT_FILTER} subscriber: a denied course
	 * checkout should land on the course's application page (the same Apply
	 * CTA destination) when one is configured; otherwise pass through and let
	 * Booking fall back to home.
	 *
	 * @param string $url        Redirect target so far ('' = none).
	 * @param int    $course_id  The course whose checkout was denied.
	 * @param int    $package_id The package being bought (unused).
	 * @param int    $user_id    The purchasing WP user id (unused).
	 */
	public function filter_course_checkout_denied_redirect( string $url, int $course_id, int $package_id, int $user_id ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Booking's contract-frozen 4-arg signature; the redirect only needs the course.
		if ( '' !== $url || ! $this->is_gated( $course_id ) ) {
			return $url;
		}

		$apply_url = $this->application_page_url( $course_id );

		return '' !== $apply_url ? $apply_url : $url;
	}

	// ---- The Apply CTA view model ----.

	/**
	 * What the enroll/buy surfaces should render instead of the normal CTA, or
	 * null when the normal CTA applies (course ungated, viewer approved, or
	 * Forms absent with fallback 'open').
	 *
	 *   - state 'apply':   show an Apply CTA → `apply_url` ('' = notice only).
	 *     Covers 'none' AND 'declined' — Forms owns the re-apply rules
	 *     (duplicate guard / block_reapply), so the surface just offers the link.
	 *   - state 'pending': "Application received" notice, no CTA.
	 *   - state 'blocked': Forms absent + fallback 'block' — enrollment closed.
	 *
	 * @return array{state: 'apply'|'pending'|'blocked', apply_url: string}|null
	 */
	public function cta( int $course_id, int $member_id ): ?array {
		if ( ! $this->is_gated( $course_id ) ) {
			return null;
		}

		if ( ! $this->forms_active() ) {
			return self::FALLBACK_OPEN === $this->fallback( $course_id )
				? null
				: array(
					'state'     => 'blocked',
					'apply_url' => '',
				);
		}

		$state = $this->state( $member_id, $course_id );
		if ( 'approved' === $state ) {
			return null;
		}
		if ( 'pending' === $state ) {
			return array(
				'state'     => 'pending',
				'apply_url' => '',
			);
		}

		return array(
			'state'     => 'apply',
			'apply_url' => $this->application_page_url( $course_id ),
		);
	}

	// ---- The approved-email next step (Forms v1.3 §2) ----.

	/**
	 * `gather_grove/forms/application_next_step_url` subscriber: for targets
	 * Courses owns, the approved email's CTA is the course's checkout URL (the
	 * `gather_grove/courses/enroll_url` chain Booking's CourseCheckout answers).
	 * A free course has no checkout — the course permalink is the next step
	 * ("start the course"; the free path was auto-enrolled on approval).
	 *
	 * @param string               $url      Incoming URL (usually '').
	 * @param array<string, mixed> $context  Entry context carrying `application_for`.
	 * @param array<string, mixed> $identity Applicant identity {email, user_id}.
	 */
	public function filter_next_step_url( string $url, array $context, array $identity ): string {
		$course_id = self::course_id_from_context( $context );
		if ( $course_id <= 0 || '' !== $url ) {
			return $url;
		}

		$member_id = $this->members->member_id_for_user( (int) ( $identity['user_id'] ?? 0 ) );

		/** This filter is documented at its canonical site in PlayerView::render_enroll_cta(). */
		// A link in an email: no slot beside it, so say so (the answerer
		// sends it to a page that still offers a code).
		$checkout = (string) apply_filters( 'gather_grove/courses/enroll_url', '', $course_id, $member_id, EnrollCtaSlot::SURFACE_LINK );
		if ( '' !== $checkout ) {
			return $checkout;
		}

		$permalink = get_permalink( $course_id );

		return is_string( $permalink ) ? $permalink : '';
	}

	/**
	 * The course id from an `application_for` context when the target is a
	 * published Courses course this plugin owns; 0 otherwise.
	 *
	 * @param array<string, mixed> $context Entry / matcher context.
	 */
	public static function course_id_from_context( array $context ): int {
		$target = $context['application_for'] ?? null;
		if ( ! is_array( $target )
			|| 'courses' !== (string) ( $target['plugin'] ?? '' )
			|| 'course' !== (string) ( $target['type'] ?? '' )
		) {
			return 0;
		}

		$course_id = absint( $target['id'] ?? 0 );
		$post      = $course_id > 0 ? get_post( $course_id ) : null;

		return null !== $post && CoursePostType::POST_TYPE === $post->post_type ? $course_id : 0;
	}

	/**
	 * The cohort id an `application_for` context targets (0 = course-level).
	 *
	 * @param array<string, mixed> $context Entry / matcher context.
	 */
	public static function cohort_id_from_context( array $context ): int {
		$target = $context['application_for'] ?? null;

		return is_array( $target ) ? absint( $target['cohort_id'] ?? 0 ) : 0;
	}
}
