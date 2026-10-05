<?php
/**
 * EnrollCtaSlot — the extension slot printed right after a Buy / Enroll CTA.
 *
 * @package GatherGrove\Courses\Support
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Courses knows nothing about price, promo codes or payment plans — the
 * checkout destination comes from the `gather_grove/courses/enroll_url` seam
 * and whoever answers it owns the commerce. That left a buyer no place to
 * type a promo code: the Buy button went straight to the hosted checkout.
 *
 * This slot lets the answerer add what belongs beside ITS button. Booking's
 * course-checkout rail answers it with a "Have a promo code?" box (Booking
 * `Payments\CoursePromoBox`); with no answerer it prints nothing, so Courses
 * on its own is unchanged.
 *
 * Every Buy / Enroll CTA that links to the `enroll_url` destination calls
 * {@see render()} — the locked player view, the Enroll/Buy widget and each
 * Course Catalog card — so a code can be entered wherever a purchase starts.
 * A new purchase CTA must call it too, or that surface silently has no code
 * box (`EnrollCtaSlotTest` covers the three).
 *
 * Output passes `wp_kses( Kses::allowed() )` (the form-controls allow-list),
 * so an answerer can render a form, inputs, buttons and `<details>`, never a
 * script; it enqueues its own assets.
 */
final class EnrollCtaSlot {

	/**
	 * Filter applied after the CTA.
	 *
	 * Signature: `( string $html, int $course_id, int $member_id, string $enroll_url, string $surface ): string`.
	 * `$enroll_url` is exactly the URL the CTA links to, so an answerer can
	 * tell whether the button is its own. `$surface` is one of the SURFACE_*
	 * constants. Append to `$html`; never replace it.
	 */
	public const FILTER = 'gather_grove/courses/enroll_cta_after';

	/** The locked view of the course player (PlayerView). */
	public const SURFACE_PLAYER = 'player';

	/** The Enroll / Buy Button Elementor widget. */
	public const SURFACE_ENROLL_BUTTON = 'enroll_button';

	/** A Course Catalog card. */
	public const SURFACE_CATALOG = 'catalog';

	/**
	 * A bare link with no slot beside it — the `gg_course_enroll_url`
	 * dynamic tag (a studio's own button) and the "you're approved" email.
	 *
	 * Passed as the 4th `enroll_url` argument so the answerer can tell a
	 * button that already shows its extras (the three surfaces above) from a
	 * link that cannot: Booking sends a bare link to its review-and-pay page,
	 * where the buyer can still enter a code or use studio credit.
	 */
	public const SURFACE_LINK = 'link';

	/**
	 * What to print after a Buy / Enroll CTA ('' when nobody answers).
	 *
	 * @param int    $course_id  The course (gg_course post ID).
	 * @param int    $member_id  The viewing Member (0 = anonymous).
	 * @param string $enroll_url The URL the CTA links to.
	 * @param string $surface    One of the SURFACE_* constants.
	 */
	public static function render( int $course_id, int $member_id, string $enroll_url, string $surface ): string {
		if ( $course_id <= 0 || '' === $enroll_url ) {
			return '';
		}

		/**
		 * Markup to print right after a course's Buy / Enroll CTA.
		 *
		 * @param string $html       Markup so far ('' — append to it).
		 * @param int    $course_id  The course (gg_course post ID).
		 * @param int    $member_id  The viewing Member (0 = anonymous).
		 * @param string $enroll_url The URL the CTA links to.
		 * @param string $surface    'player' | 'enroll_button' | 'catalog'.
		 */
		$html = apply_filters( self::FILTER, '', $course_id, $member_id, $enroll_url, $surface );

		if ( ! is_string( $html ) || '' === trim( $html ) ) {
			return '';
		}

		return wp_kses( $html, Kses::allowed() );
	}
}
