<?php
/**
 * Author preview of a course from the member side.
 *
 * @package GatherGrove\Courses\Preview
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Preview;

use GatherGrove\Courses\Enrollment\AccessPolicy;
use GatherGrove\Courses\Gating\LessonGate;
use GatherGrove\Courses\PostTypes\CoursePostType;

defined( 'ABSPATH' ) || exit;

/**
 * Lets someone who can manage courses open a course in the real player without
 * enrolling in it.
 *
 * The gap this closes: {@see LessonGate} has always let a manager past drip and
 * prerequisites (`BYPASS_FILTER` defaults to `current_user_can( MANAGE_CAP )`),
 * but {@see AccessPolicy::can_view_course()} required an active enrollment with
 * no manager path at all. The drip gate treated the author as seeing
 * everything while the access gate told her to go and enrol in her own course,
 * so the only ways to check your work were to buy your own product or to flip
 * lessons to public preview — publishing content in order to look at it.
 *
 * Deliberate choices:
 *
 * - **Rides the documented seam.** Access is granted through
 *   `AccessPolicy::COURSE_ACCESS_FILTER`, the sanctioned indirection point,
 *   rather than by editing the policy. Nothing here knows how enrollment works.
 * - **Nonce, not a bare flag.** `?gather_grove_courses_preview=1` alone would make every course
 *   readable to anyone who guessed the parameter — the capability check would
 *   still hold, but a CSRF-ish link could silently widen what a logged-in
 *   manager exposes. The token is scoped to the course and expires.
 * - **Capability is checked independently of the token.** A leaked URL is
 *   useless to a member: both must pass.
 * - **Progress is never written.** `can_complete()` is a separate policy that
 *   still demands real access, so previewing cannot mark lessons done, mint a
 *   certificate, or pollute the studio's completion reporting. That falls out
 *   of the existing design rather than needing a guard here.
 * - **Two modes.** `all` (default) shows every lesson, for "is my content
 *   there?"; `member` re-imposes drip and prerequisites, for "what does week
 *   one actually look like?". The second is the one that catches a drip
 *   mis-configuration before a cohort does.
 */
final class PreviewAccess {

	/** Query arg carrying the signed token. */
	public const QUERY_ARG = 'gather_grove_courses_preview';

	/** Query arg selecting the preview mode (`all` | `member`). */
	public const MODE_ARG = 'gather_grove_courses_preview_mode';

	public const MODE_ALL    = 'all';
	public const MODE_MEMBER = 'member';

	/** Nonce lifetime is WP's default (12–24h); scoped per course. */
	private const NONCE_ACTION = 'gather_grove_courses_preview_';

	/**
	 * Memoized per request — the filters below fire many times per page.
	 *
	 * @var int|null
	 */
	private ?int $verified_course_id = null;

	/**
	 * Whether {@see previewing_course_id()} has already resolved this request.
	 *
	 * @var bool
	 */
	private bool $resolved = false;

	public function register_hooks(): void {
		add_filter( AccessPolicy::COURSE_ACCESS_FILTER, array( $this, 'allow_preview' ), 10, 3 );
		add_filter( LessonGate::BYPASS_FILTER, array( $this, 'filter_gate_bypass' ), 10, 3 );
		// Priority 20, deliberately: PlayerView::render_player() DISCARDS the
		// content handed to it and returns pure player markup, so a banner
		// prepended before the player (priority 10) is silently thrown away.
		add_filter( 'the_content', array( $this, 'prepend_banner' ), 20 );
	}

	/**
	 * Mint a preview URL for a course, optionally deep-linking a lesson.
	 *
	 * Public so the builder can render its Preview buttons without duplicating
	 * the nonce action or the query-arg names.
	 */
	public static function url( int $course_id, int $lesson_id = 0, string $mode = self::MODE_ALL ): string {
		$base = get_permalink( $course_id );
		if ( ! is_string( $base ) || '' === $base ) {
			return '';
		}

		$args = array(
			self::QUERY_ARG => wp_create_nonce( self::NONCE_ACTION . $course_id ),
			self::MODE_ARG  => self::MODE_MEMBER === $mode ? self::MODE_MEMBER : self::MODE_ALL,
		);

		if ( $lesson_id > 0 ) {
			$args[ \GatherGrove\Courses\Frontend\PlayerView::LESSON_QUERY_VAR ] = $lesson_id;
		}

		return add_query_arg( $args, $base );
	}

	/**
	 * The course this request is a valid preview of, or 0.
	 *
	 * Both halves must hold: a token that verifies for THIS course, and the
	 * capability. Resolved once per request.
	 */
	public function previewing_course_id(): int {
		if ( $this->resolved ) {
			return (int) $this->verified_course_id;
		}

		$this->resolved           = true;
		$this->verified_course_id = 0;

		$token = isset( $_GET[ self::QUERY_ARG ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::QUERY_ARG ] ) ) : '';
		if ( '' === $token ) {
			return 0;
		}

		if ( ! current_user_can( LessonGate::MANAGE_CAP ) ) {
			return 0;
		}

		$course_id = $this->current_course_id();
		if ( $course_id <= 0 ) {
			return 0;
		}

		if ( ! wp_verify_nonce( $token, self::NONCE_ACTION . $course_id ) ) {
			return 0;
		}

		$this->verified_course_id = $course_id;

		return $course_id;
	}

	/**
	 * Grants view access for the previewed course only — never blanket access.
	 *
	 * @param bool $has_access Resolved access so far.
	 * @param int  $member_id  Unused; a manager previews as themselves.
	 * @param int  $course_id  The course being asked about.
	 */
	public function allow_preview( bool $has_access, int $member_id, int $course_id ): bool {
		if ( $has_access ) {
			return true;
		}

		return $course_id > 0 && $course_id === $this->previewing_course_id();
	}

	/**
	 * In `member` mode, drop the manager's standing drip/prerequisite bypass so
	 * the outline locks exactly as a student's would.
	 *
	 * @param bool $bypass    Whether the viewer sees every lesson.
	 * @param int  $member_id Unused.
	 * @param int  $course_id The course being gated.
	 */
	public function filter_gate_bypass( bool $bypass, int $member_id, int $course_id ): bool {
		if ( $course_id > 0 && $course_id === $this->previewing_course_id() && self::MODE_MEMBER === $this->mode() ) {
			return false;
		}

		return $bypass;
	}

	/**
	 * A standing banner, so a preview is never mistaken for the live member
	 * view — the whole point is to look exactly like the real thing, which is
	 * precisely what makes an unlabelled one dangerous.
	 */
	public function prepend_banner( string $content ): string {
		if ( ! is_singular( CoursePostType::POST_TYPE ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}

		$course_id = $this->previewing_course_id();
		if ( $course_id <= 0 ) {
			return $content;
		}

		$member_mode = self::MODE_MEMBER === $this->mode();

		$label = $member_mode
			? __( 'Preview — as an enrolled member. Prerequisites apply, so locked lessons stay locked.', 'gather-grove-courses' )
			: __( 'Preview — every lesson shown, ignoring prerequisites.', 'gather-grove-courses' );
		

		$toggle_url  = self::url( $course_id, 0, $member_mode ? self::MODE_ALL : self::MODE_MEMBER );
		$toggle_text = $member_mode
			? __( 'Show every lesson', 'gather-grove-courses' )
			: __( 'Preview as a member', 'gather-grove-courses' );

		$banner = '<div class="gg-courses-preview-banner" role="status">'
			. '<strong class="gg-courses-preview-banner__tag">' . esc_html__( 'Preview mode', 'gather-grove-courses' ) . '</strong> '
			. '<span class="gg-courses-preview-banner__text">' . esc_html( $label ) . '</span> '
			. '<a class="gg-courses-preview-banner__toggle" href="' . esc_url( $toggle_url ) . '">' . esc_html( $toggle_text ) . '</a>'
			. '<span class="gg-courses-preview-banner__note">' . esc_html__( 'Nothing you do here is recorded as progress.', 'gather-grove-courses' ) . '</span>'
			. '</div>';

		return $banner . $content;
	}

	/** The requested mode, defaulting to showing everything. */
	private function mode(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display toggle; the access decision is the nonce checked in previewing_course_id().
		$raw = isset( $_GET[ self::MODE_ARG ] ) ? sanitize_key( wp_unslash( $_GET[ self::MODE_ARG ] ) ) : '';

		return self::MODE_MEMBER === $raw ? self::MODE_MEMBER : self::MODE_ALL;
	}

	/**
	 * The course this request is on. Uses the queried object rather than the
	 * loop, because the access filter runs before `the_content`.
	 */
	private function current_course_id(): int {
		$queried = get_queried_object();
		if ( $queried instanceof \WP_Post && CoursePostType::POST_TYPE === $queried->post_type ) {
			return (int) $queried->ID;
		}

		return 0;
	}
}
