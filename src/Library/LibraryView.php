<?php
/**
 * Renders the "My Courses" library.
 *
 * @package GatherGrove\Courses\Library
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Library;

use GatherGrove\Courses\Support\MemberContext;
use GatherGrove\Courses\Support\Wording;

/**
 * The member-facing "My Courses" grid (courses-spec §4.1): one card per
 * accessible course with progress and a "Continue" deep link into the player at
 * the next-incomplete lesson.
 *
 * One renderer, two mounts (LibraryController): the `[gather_grove_courses_library]`
 * shortcode (heading shown) and the Booking portal tab panel (heading suppressed
 * — the tab label already says "My Courses"). Identity resolves through the
 * shared {@see MemberContext} seam, so the library and player agree on "who".
 *
 * All dynamic output escaped at emission.
 */
final class LibraryView {

	public function __construct(
		private readonly LibraryService $library,
		private readonly MemberContext $member_context
	) {}

	/**
	 * Render the library block.
	 *
	 * @param bool        $with_heading Show the "My Courses" heading (shortcode
	 *                                  yes, portal-tab panel no).
	 * @param string|null $empty_text   What to say when the member has no
	 *                                  courses. `null` keeps the default
	 *                                  sentence; `''` renders NOTHING for that
	 *                                  case — see {@see render_grid()}.
	 */
	public function render( bool $with_heading = true, ?string $empty_text = null ): string {
		$member_id = $this->member_context->current_member_id();

		$inner = $member_id <= 0
			? $this->notice(
				/* translators: %s: the studio's word for courses, lowercase plural. */
				sprintf( __( 'Log in to see your %s.', 'gather-grove-courses' ), Wording::lower( 'course', true ) )
			)
			: $this->render_grid( $member_id, $empty_text );

		$heading = $with_heading
			? '<h2 class="gg-courses-library__heading">' . esc_html( Wording::my_courses_label() ) . '</h2>'
			: '';

		return '<div class="gg-courses-library">' . $heading . $inner . '</div>';
	}

	/**
	 * The course-card grid for a resolved Member, or the empty state.
	 *
	 * 🚨 **The empty state is silenceable, because the plugin's own Classroom
	 * page stacked two of them.** `StarterPageImporter` composes that page from
	 * the Next-Lesson Hero and this library, one above the other. On the view a
	 * brand-new member sees FIRST, the hero said "You have no courses in
	 * progress yet" in a bordered card with a Browse button, and this said
	 * "You're not enrolled in any courses yet" as a bare paragraph underneath —
	 * two sentences for one fact, in two different treatments.
	 *
	 * `null` keeps the sentence (the shortcode and the portal tab stand alone,
	 * so they must still say something); `''` renders nothing, which is what
	 * the starter page now passes. Same affordance the hero already had —
	 * its `empty_text` control documents "Leave empty to render nothing."
	 *
	 * @param string|null $empty_text Override, or null for the default.
	 */
	private function render_grid( int $member_id, ?string $empty_text = null ): string {
		$cards = $this->library->courses_for_member( $member_id );
		if ( array() === $cards ) {
			$message = null === $empty_text
				? self::not_enrolled_text()
				: trim( $empty_text );

			return '' === $message ? '' : $this->notice( $message );
		}

		$this->prime_cover_caches( $cards );

		// The Continue strip earns its place with two or more courses under way.
		// With one, it would only repeat the card below it (and, on the
		// Classroom page, the Next-Lesson Hero above), so that card carries the
		// next lesson and the class line itself.
		$under_way = self::continue_cards( $cards );
		$strip     = count( $under_way ) >= 2;

		$items = '';
		foreach ( $cards as $card ) {
			$items .= $this->render_card( $card, ! $strip );
		}

		return ( $strip ? $this->render_continue( $under_way ) : '' )
			. '<ul class="gg-courses-library__grid">' . $items . '</ul>';
	}

	/**
	 * The cards the Continue strip shows: courses the member is taking, has
	 * not finished, and that have a lesson to go to. Library order (most
	 * recent enrollment first). Pure.
	 *
	 * @param list<array<string, mixed>> $cards
	 * @return list<array<string, mixed>>
	 */
	public static function continue_cards( array $cards ): array {
		return array_values(
			array_filter(
				LibraryService::learning_cards( $cards ),
				static fn ( array $card ): bool => empty( $card['is_complete'] ) && ! empty( $card['next_lesson'] )
			)
		);
	}

	/**
	 * The Continue strip: one tile per course under way — cover, course, the
	 * next lesson ("Lesson 4 · Breath of fire"), where the member's class is,
	 * and the whole tile links into the player at that lesson. Scrolls
	 * sideways on a phone rather than stacking.
	 *
	 * @param list<array<string, mixed>> $cards From {@see self::continue_cards()}.
	 */
	private function render_continue( array $cards ): string {
		$items = '';
		foreach ( $cards as $card ) {
			$class_line = self::class_line( $card );
			$items     .= '<li class="gg-courses-continue__item">'
				. '<a class="gg-courses-continue__card" href="' . esc_url( (string) $card['continue_url'] ) . '">'
				. $this->render_cover( $card )
				. '<span class="gg-courses-continue__body">'
				. '<span class="gg-courses-continue__course">' . esc_html( (string) $card['title'] ) . '</span>'
				. '<span class="gg-courses-continue__lesson">' . esc_html( self::next_line( $card ) ) . '</span>'
				. ( '' !== $class_line ? '<span class="gg-courses-continue__class">' . esc_html( $class_line ) . '</span>' : '' )
				. '<span class="gg-courses-continue__action">' . esc_html( (int) $card['completed'] > 0 ? __( 'Continue', 'gather-grove-courses' ) : __( 'Start', 'gather-grove-courses' ) ) . '</span>'
				. '</span></a></li>';
		}

		return '<section class="gg-courses-continue">'
			. '<h3 class="gg-courses-continue__heading">' . esc_html__( 'Continue', 'gather-grove-courses' ) . '</h3>'
			. '<ul class="gg-courses-continue__list">' . $items . '</ul>'
			. '</section>';
	}

	/**
	 * "Lesson 4 · Breath of fire" — the next lesson by its number in the course
	 * and its title, in the studio's word for a lesson. '' when there is none.
	 *
	 * @param array<string, mixed> $card
	 */
	public static function next_line( array $card ): string {
		$next = is_array( $card['next_lesson'] ?? null ) ? $card['next_lesson'] : null;
		if ( null === $next ) {
			return '';
		}

		return '' === $next['title']
			/* translators: 1: the studio's word for a lesson, 2: its number in the course. */
			? sprintf( __( '%1$s %2$d', 'gather-grove-courses' ), Wording::singular( 'lesson' ), $next['number'] )
			/* translators: 1: the studio's word for a lesson, 2: its number in the course, 3: its title. */
			: sprintf( __( '%1$s %2$d · %3$s', 'gather-grove-courses' ), Wording::singular( 'lesson' ), $next['number'], $next['title'] );
	}

	/**
	 * Where the member's class is, for a member in a calendar cohort ('' for
	 * everyone else): "Your cohort is currently at Lesson 6", or "You're in
	 * step with your cohort" when that is the member's own next lesson. In
	 * the studio's words for both nouns (a studio that calls a cohort a
	 * "class" reads "Your class is currently at Lesson 6"). Shared with the
	 * Next-Lesson Hero so the two never word it differently.
	 *
	 * @param array<string, mixed> $card
	 */
	public static function class_line( array $card ): string {
		$class = is_array( $card['class_lesson'] ?? null ) ? $card['class_lesson'] : null;
		$next  = is_array( $card['next_lesson'] ?? null ) ? $card['next_lesson'] : null;
		if ( null === $class || null === $next || ! empty( $card['is_complete'] ) ) {
			return '';
		}

		if ( (int) $class['number'] === (int) $next['number'] ) {
			/* translators: %s: the studio's word for a cohort, lowercase. */
			return sprintf( __( "You're in step with your %s", 'gather-grove-courses' ), Wording::lower( 'cohort' ) );
		}

		return sprintf(
			/* translators: 1: the studio's word for a cohort (lowercase), 2: the studio's word for a lesson, 3: the lesson's number in the course. */
			__( 'Your %1$s is currently at %2$s %3$d', 'gather-grove-courses' ),
			Wording::lower( 'cohort' ),
			Wording::singular( 'lesson' ),
			(int) $class['number']
		);
	}

	/**
	 * "You're not enrolled in any courses yet." in the studio's words — shared
	 * with the Classroom switcher so the two empty states cannot drift.
	 */
	public static function not_enrolled_text(): string {
		/* translators: %s: the studio's word for courses, lowercase plural. */
		return sprintf( __( "You're not enrolled in any %s yet.", 'gather-grove-courses' ), Wording::lower( 'course', true ) );
	}

	/**
	 * One course card.
	 *
	 * A course the member **teaches** carries a "You teach this" badge. When
	 * they only teach it (no enrollment, no all-access), there is no progress
	 * to show — nothing they do in it is recorded — so the card drops the bar
	 * and the Start/Continue wording for a lesson count and an "Open" button
	 * straight into the course. A teacher who is also enrolled gets the normal
	 * learner card, badged.
	 *
	 * With `$with_next` (the Continue strip is not shown), an unfinished
	 * learner card also names its next lesson and where the class is.
	 *
	 * @param array{course_id:int, title:string, permalink:string, total:int, completed:int, percent:int, is_complete:bool, continue_url:string, teaches?:bool, is_learner?:bool} $card
	 */
	private function render_card( array $card, bool $with_next = false ): string {
		$title_link = '' !== $card['permalink']
			? '<a href="' . esc_url( $card['permalink'] ) . '">' . esc_html( $card['title'] ) . '</a>'
			: esc_html( $card['title'] );

		$teaches       = ! empty( $card['teaches'] );
		$teaching_only = $teaches && empty( $card['is_learner'] );

		$badge = $teaches
			? '<p class="gg-courses-card__badge">' . esc_html__( 'You teach this', 'gather-grove-courses' ) . '</p>'
			: '';

		if ( $teaching_only ) {
			return '<li class="gg-courses-card gg-courses-card--teaching">'
				. $this->render_cover( $card )
				. $badge
				. '<h3 class="gg-courses-card__title">' . $title_link . '</h3>'
				. $this->render_teaching_meta( $card['total'] )
				. $this->render_teaching_footer( $card['permalink'] )
				. '</li>';
		}

		return '<li class="gg-courses-card' . ( $teaches ? ' gg-courses-card--teaching' : '' ) . '">'
			. $this->render_cover( $card )
			. $badge
			. '<h3 class="gg-courses-card__title">' . $title_link . '</h3>'
			. $this->render_meta( $card )
			. ( $with_next ? $this->render_next( $card ) : '' )
			. $this->render_bar( $card['percent'] )
			. $this->render_footer( $card )
			. '</li>';
	}

	/**
	 * Card size for the cover image: core's `medium_large` (768px wide), with
	 * a srcset, so a three-up grid on a laptop and a one-up phone column both
	 * get a sharp image without the full-size original.
	 */
	public const COVER_SIZE = 'medium_large';

	/**
	 * Load the courses' thumbnail ids and the attachments behind them in two
	 * queries for the whole grid, rather than two per card.
	 *
	 * @param list<array{course_id:int}> $cards
	 */
	private function prime_cover_caches( array $cards ): void {
		$course_ids = array_map( static fn ( array $card ): int => (int) $card['course_id'], $cards );
		update_meta_cache( 'post', $course_ids );

		$thumbnail_ids = array_filter( array_map( 'get_post_thumbnail_id', $course_ids ) );
		if ( array() !== $thumbnail_ids ) {
			_prime_post_caches( array_map( 'intval', $thumbnail_ids ), false, true );
		}
	}

	/**
	 * The card's cover (1.39.1): the course's featured image at a fixed
	 * aspect ratio (so a row of cards stays even), or — when the course has
	 * none — a quiet token-coloured block carrying the course's initial.
	 *
	 * The image takes the attachment's own alt text (empty when the studio
	 * wrote none — the title sits right below it, so it is decorative); the
	 * fallback is pure decoration and hidden from assistive technology.
	 *
	 * @param array{course_id:int, title:string} $card
	 */
	private function render_cover( array $card ): string {
		$thumbnail_id = (int) get_post_thumbnail_id( (int) $card['course_id'] );

		$image = $thumbnail_id > 0
			? wp_get_attachment_image(
				$thumbnail_id,
				self::COVER_SIZE,
				false,
				array(
					'class'    => 'gg-courses-card__cover-img',
					'loading'  => 'lazy',
					'decoding' => 'async',
					'sizes'    => '(min-width: 782px) 360px, 100vw',
				)
			)
			: '';

		if ( '' !== $image ) {
			return '<div class="gg-courses-card__cover">' . $image . '</div>';
		}

		$title   = trim( wp_strip_all_tags( (string) $card['title'] ) );
		$initial = '' === $title ? '' : mb_strtoupper( mb_substr( $title, 0, 1 ) );

		return '<div class="gg-courses-card__cover gg-courses-card__cover--fallback" aria-hidden="true">'
			. '<span class="gg-courses-card__initial">' . esc_html( $initial ) . '</span>'
			. '</div>';
	}

	/**
	 * "12 lessons" — what a teaching-only card says instead of progress.
	 */
	private function render_teaching_meta( int $total ): string {
		$text = 0 === $total
			/* translators: %s: the studio's word for lessons, lowercase plural. */
			? sprintf( __( 'No %s yet', 'gather-grove-courses' ), Wording::lower( 'lesson', true ) )
			: sprintf(
				/* translators: 1: lesson count, 2: the studio's word for lesson(s), lowercase, singular or plural to match the count. */
				_n( '%1$d %2$s', '%1$d %2$s', $total, 'gather-grove-courses' ),
				$total,
				Wording::lower_for_count( 'lesson', $total )
			);

		return '<p class="gg-courses-card__meta">' . esc_html( $text ) . '</p>';
	}

	/**
	 * "Open" — into the course itself (the player opens on its first lesson
	 * for someone with no progress, which a teacher never has).
	 */
	private function render_teaching_footer( string $permalink ): string {
		if ( '' === $permalink ) {
			return '';
		}

		return '<div class="gg-courses-card__footer">'
			. '<a class="gg-courses-button gg-courses-button--continue" href="' . esc_url( $permalink ) . '">' . esc_html__( 'Open', 'gather-grove-courses' ) . '</a>'
			. '</div>';
	}

	/**
	 * "N of M lessons · X% complete" meta line (or a not-started hint).
	 *
	 * @param array{total:int, completed:int, percent:int, is_complete:bool} $card
	 */
	private function render_meta( array $card ): string {
		if ( 0 === $card['total'] ) {
			/* translators: %s: the studio's word for lessons, lowercase plural. */
			$text = sprintf( __( 'No %s yet', 'gather-grove-courses' ), Wording::lower( 'lesson', true ) );
		} elseif ( $card['is_complete'] ) {
			$text = __( 'Completed', 'gather-grove-courses' );
		} else {
			$text = sprintf(
				/* translators: 1: completed lesson count, 2: total lesson count, 3: the studio's word for lessons (lowercase plural), 4: percent complete. */
				__( '%1$d of %2$d %3$s · %4$d%% complete', 'gather-grove-courses' ),
				$card['completed'],
				$card['total'],
				Wording::lower( 'lesson', true ),
				$card['percent']
			);
		}

		$class = $card['is_complete'] ? 'gg-courses-card__meta is-complete' : 'gg-courses-card__meta';

		return '<p class="' . esc_attr( $class ) . '">' . esc_html( $text ) . '</p>';
	}

	/**
	 * "Next: Lesson 4 · Breath of fire" and the class line, on a card for an
	 * unfinished course. Nothing for a finished one.
	 *
	 * @param array<string, mixed> $card
	 */
	private function render_next( array $card ): string {
		$next = ! empty( $card['is_complete'] ) ? '' : self::next_line( $card );
		if ( '' === $next ) {
			return '';
		}

		$class = self::class_line( $card );

		return '<p class="gg-courses-card__next">'
			/* translators: %s: the next lesson, e.g. "Lesson 4 · Breath of fire". */
			. esc_html( sprintf( __( 'Next: %s', 'gather-grove-courses' ), $next ) )
			. '</p>'
			. ( '' !== $class ? '<p class="gg-courses-card__class">' . esc_html( $class ) . '</p>' : '' );
	}

	/**
	 * Horizontal progress bar.
	 */
	private function render_bar( int $percent ): string {
		$percent = max( 0, min( 100, $percent ) );

		return '<div class="gg-courses-cardbar" role="progressbar" aria-valuenow="' . esc_attr( (string) $percent ) . '" aria-valuemin="0" aria-valuemax="100">'
			. '<div class="gg-courses-cardbar__fill" style="width:' . esc_attr( (string) $percent ) . '%"></div>'
			. '</div>';
	}

	/**
	 * The action button: "Start" / "Continue" / "Review", linking into the player.
	 *
	 * @param array{total:int, is_complete:bool, completed:int, continue_url:string} $card
	 */
	private function render_footer( array $card ): string {
		if ( 0 === $card['total'] ) {
			return '';
		}

		if ( $card['is_complete'] ) {
			$label = __( 'Review', 'gather-grove-courses' );
		} elseif ( $card['completed'] > 0 ) {
			$label = __( 'Continue', 'gather-grove-courses' );
		} else {
			$label = __( 'Start', 'gather-grove-courses' );
		}

		return '<div class="gg-courses-card__footer">'
			. '<a class="gg-courses-button gg-courses-button--continue" href="' . esc_url( $card['continue_url'] ) . '">' . esc_html( $label ) . '</a>'
			. '</div>';
	}

	/**
	 * A simple notice block (logged-out / empty states).
	 */
	private function notice( string $message ): string {
		return '<p class="gg-courses-library__notice">' . esc_html( $message ) . '</p>';
	}
}
