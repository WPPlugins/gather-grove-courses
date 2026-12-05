<?php
/**
 * Open enrollment: logged-in members enroll themselves in a course.
 *
 * @package GatherGrove\Courses\Enrollment
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Enrollment;

use GatherGrove\Courses\Gating\EnrollmentEligibility;
use GatherGrove\Courses\PostTypes\CoursePostType;
use GatherGrove\Courses\Support\MemberContext;

defined( 'ABSPATH' ) || exit;

/**
 * A per-course switch, off by default, that lets a logged-in member enroll
 * themselves with one click — the path a course needs when it is neither sold
 * through Gather Grove Booking nor gated by a Gather Grove Forms application.
 *
 * It rides the existing `gather_grove/courses/enroll_url` seam, so every
 * surface that already shows an Enroll button for a locked course (the lesson
 * player's locked view, and the enroll-URL dynamic tag and widgets) picks it
 * up without knowing it exists:
 *
 *   - logged out: the URL is the login screen, returning to the course, and
 *     the label becomes "Log in to enroll";
 *   - logged in: the URL is the course page itself carrying a nonce'd
 *     `gather_grove_courses_self_enroll` request, handled on `template_redirect` — not
 *     admin-post.php, which sites that keep members out of wp-admin block.
 *
 * ⚠ Turning it on is the studio's explicit choice and it wins: on a course
 * that is also sold through Booking or gated by an application, the button
 * enrolls for free and the application step is skipped. Course prerequisites
 * still apply.
 */
final class OpenEnrollment {

	/**
	 * Course meta: 'on' or '' (off, the default).
	 */
	public const META = 'gg_course_open_enrollment';

	/**
	 * Query arg on the course permalink that asks to self-enroll.
	 */
	public const QUERY_ARG = 'gather_grove_courses_self_enroll';

	/**
	 * Nonce action prefix; the course id is appended.
	 */
	public const NONCE_ACTION = 'gather_grove_courses_self_enroll_';

	public function __construct(
		private readonly EnrollmentService $service,
		private readonly EnrollmentRepository $enrollments,
		private readonly EnrollmentEligibility $eligibility,
		private readonly MemberContext $members
	) {}

	/**
	 * Wire the enroll-URL / label filters and the request handler.
	 */
	public function register_hooks(): void {
		// Late, so the studio's explicit choice wins over a checkout URL.
		add_filter( 'gather_grove/courses/enroll_url', array( $this, 'filter_enroll_url' ), 99, 3 );
		add_filter( 'gather_grove/courses/enroll_label', array( $this, 'filter_enroll_label' ), 10, 3 );
		add_action( 'template_redirect', array( $this, 'maybe_handle_request' ), 5 );
	}

	/**
	 * Sanitize the stored switch to 'on' or ''.
	 *
	 * @param mixed $value Raw value.
	 */
	public static function sanitize( $value ): string {
		return 'on' === $value ? 'on' : '';
	}

	/**
	 * Is open enrollment switched on for this course?
	 */
	public static function is_open( int $course_id ): bool {
		return $course_id > 0 && 'on' === self::sanitize( get_post_meta( $course_id, self::META, true ) );
	}

	/**
	 * The self-enroll URL for a course: the course page with a nonce'd request.
	 */
	public static function self_enroll_url( int $course_id ): string {
		$permalink = (string) get_permalink( $course_id );
		if ( '' === $permalink ) {
			return '';
		}

		// Raw (not wp_nonce_url(), which HTML-escapes the ampersand): this is a
		// URL value for the enroll-URL seam, escaped where it is printed.
		return add_query_arg(
			array(
				self::QUERY_ARG => '1',
				'_wpnonce'      => wp_create_nonce( self::NONCE_ACTION . $course_id ),
			),
			$permalink
		);
	}

	/**
	 * Final say on self-enrolling in an open course, beyond prerequisites.
	 * Open enrollment deliberately skips the application step, so it does not
	 * ask `can_enroll`; a gate that must hold here too (the community-level
	 * gate in the full build) answers this instead.
	 */
	public static function allowed( int $member_id, int $course_id ): bool {
		/**
		 * May this Member enroll themselves in this open course?
		 *
		 * @param bool $allowed   True unless a gate says no.
		 * @param int  $member_id The Member.
		 * @param int  $course_id The course.
		 */
		return (bool) apply_filters( 'gather_grove/courses/self_enroll_allowed', true, $member_id, $course_id );
	}

	/**
	 * `gather_grove/courses/enroll_url` subscriber.
	 *
	 * @param string $url       URL so far.
	 * @param int    $course_id The course.
	 * @param int    $member_id The viewing Member (0 = anonymous).
	 */
	public function filter_enroll_url( $url, $course_id, $member_id ): string {
		$course_id = (int) $course_id;
		if ( ! self::is_open( $course_id ) ) {
			return (string) $url;
		}

		if ( ! is_user_logged_in() ) {
			return wp_login_url( (string) get_permalink( $course_id ) );
		}

		if ( (int) $member_id > 0 && array() !== $this->eligibility->unmet_prerequisites( (int) $member_id, $course_id ) ) {
			return ''; // Prerequisites first: no button until they are done.
		}
		if ( ! self::allowed( (int) $member_id, $course_id ) ) {
			return '';
		}

		return self::self_enroll_url( $course_id );
	}

	/**
	 * `gather_grove/courses/enroll_label` subscriber: "Log in to enroll" for a
	 * logged-out visitor on an open course.
	 *
	 * @param string $label     Label so far.
	 * @param int    $course_id The course.
	 * @param int    $member_id The viewing Member (0 = anonymous).
	 */
	public function filter_enroll_label( $label, $course_id, $member_id ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- The filter's documented 3-arg shape.
		if ( self::is_open( (int) $course_id ) && ! is_user_logged_in() ) {
			return __( 'Log in to enroll', 'gather-grove-courses' );
		}

		return (string) $label;
	}

	/**
	 * `template_redirect`: handle a nonce'd `?gather_grove_courses_self_enroll=1` request on a
	 * course page, then send the member back to the course. A request without
	 * a valid nonce is ignored and the page renders as usual (a logged-out
	 * visitor is offered the log-in link there).
	 */
	public function maybe_handle_request(): void {
		if ( ! is_singular( CoursePostType::POST_TYPE ) ) {
			return;
		}

		$course_id = (int) get_queried_object_id();
		if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), self::NONCE_ACTION . $course_id ) ) {
			return;
		}
		if ( ! isset( $_GET[ self::QUERY_ARG ] ) ) {
			return;
		}

		$this->enroll_current_member( $course_id );

		wp_safe_redirect( (string) get_permalink( $course_id ) );
		exit;
	}

	/**
	 * Enroll the logged-in viewer in an open course — the decision behind the
	 * request, separated from the redirect so it is testable. Returns one of:
	 * 'login' (not logged in), 'invalid' (not an open published course, no
	 * member record, or prerequisites unmet), or an EnrollmentService status
	 * ('created' / 'existing' / 'failed').
	 *
	 * @param int $course_id The course.
	 */
	public function enroll_current_member( int $course_id ): string {
		if ( ! is_user_logged_in() ) {
			return 'login';
		}

		$course = get_post( $course_id );
		if ( ! $course instanceof \WP_Post || CoursePostType::POST_TYPE !== $course->post_type || 'publish' !== $course->post_status || ! self::is_open( $course_id ) ) {
			return 'invalid';
		}

		$member_id = $this->members->current_member_id();
		if ( $member_id <= 0 ) {
			return 'invalid';
		}

		if ( $this->enrollments->has_active( $member_id, $course_id ) ) {
			return EnrollmentService::EXISTING;
		}

		if ( array() !== $this->eligibility->unmet_prerequisites( $member_id, $course_id ) || ! self::allowed( $member_id, $course_id ) ) {
			return 'invalid';
		}

		return $this->service->enroll( $member_id, $course_id, EnrollmentService::SOURCE_SELF_ENROLL )['status'];
	}
}
