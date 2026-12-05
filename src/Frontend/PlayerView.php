<?php
/**
 * Assembles and renders the lesson-player view.
 *
 * @package GatherGrove\Courses\Frontend
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Frontend;

use GatherGrove\Courses\Bridge\LiveSessionJoin;
use GatherGrove\Courses\Bridge\RecordingResolver;
use GatherGrove\Courses\Enrollment\AccessPolicy;
use GatherGrove\Courses\Enrollment\OpenEnrollment;
use GatherGrove\Courses\Gating\ApplicationGate;
use GatherGrove\Courses\Gating\Availability;
use GatherGrove\Courses\Gating\LessonGate;
use GatherGrove\Courses\Lessons\LessonRepository;
use GatherGrove\Courses\Lessons\LessonThumbnails;
use GatherGrove\Courses\Lessons\InteractiveGate;
use GatherGrove\Courses\Lessons\WatchGate;
use GatherGrove\Courses\Progress\ProgressRepository;
use GatherGrove\Courses\Progress\StepCheckRepository;
use GatherGrove\Courses\Progress\StepChecks;
use GatherGrove\Courses\Progress\StepProgress;
use GatherGrove\Courses\Progress\WatchStateRepository;
use GatherGrove\Courses\Support\EnrollCtaSlot;
use GatherGrove\Courses\Support\MemberContext;
use GatherGrove\Courses\Support\Sanitizer;
use GatherGrove\Courses\Support\Dates;
use GatherGrove\Courses\Support\Wording;

/**
 * The native course player (courses-spec §4.1 "Frontend output"): a lesson-nav
 * sidebar, a progress indicator, the lesson content area, and the transcript.
 *
 * Two render paths off one course:
 *   - **Enrolled** (AccessPolicy grants the course): the full player.
 *   - **Not enrolled**: a locked view — the course description, an enroll CTA,
 *     and an outline where preview lessons (open-question §6) are openable and
 *     the rest show a lock. A previewable lesson still renders its body.
 *
 * Default lesson = **"Today's practice"** (Appendix A.1, locked 1.0): the first
 * not-yet-completed **and unlocked** lesson, surfaced as the front door.
 *
 * Lesson availability (ADR 0009) is resolved once per render via {@see LessonGate}
 * and threaded through the nav and content area: a drip- or prerequisite-locked
 * lesson shows a lock in the nav and a "unlocks on … / after you attend …" panel
 * instead of its body — the body is never emitted for a locked lesson, the
 * renderer half of the §9 defense-in-depth pair (REST is the other half).
 *
 * All dynamic output is escaped at the point of emission; lesson bodies arrive
 * pre-escaped from {@see LessonContentRenderer}.
 */
final class PlayerView {

	/**
	 * Query var carrying the selected lesson UUID (registered in PlayerController).
	 */
	public const LESSON_QUERY_VAR = 'gather_grove_courses_lesson';

	/**
	 * Query var selecting a non-lesson view of the player. The one value today
	 * is `resources` (the Resource Library tab, 1.23.0); anything else is the
	 * lesson view.
	 */
	public const VIEW_QUERY_VAR = 'gather_grove_courses_view';

	public function __construct(
		private readonly LessonRepository $lessons,
		private readonly ProgressRepository $progress,
		private readonly AccessPolicy $access,
		private readonly MemberContext $member_context,
		private readonly LessonContentRenderer $content,
		private readonly Sanitizer $sanitizer,
		private readonly RecordingResolver $recordings,
		private readonly LessonGate $gate,
		private readonly ApplicationGate $applications,
		private readonly CourseTypography $typography,
		private readonly \GatherGrove\Courses\Resources\ResourceLibrary $library,
		private readonly WatchStateRepository $watch_state,
		private readonly StepProgress $steps,
		private readonly StepCheckRepository $step_checks,
		private readonly ?LessonThumbnails $thumbnails = null,
		private readonly ?LiveSessionJoin $live_join = null,
	) {}

	/**
	 * The opening tag of the player wrapper. Carries the course's font choice
	 * as two custom properties in a `style` attribute — the only place a
	 * per-course font enters the page, and built purely from
	 * {@see CourseTypography}'s whitelist, so no author input reaches it. An
	 * untouched course emits exactly the tag it always has.
	 */
	private function wrapper_open( int $course_id, string $extra_class = '' ): string {
		$fonts = $this->typography->resolve_for_course( $course_id );
		$style = CourseTypography::inline_style( $fonts['heading'], $fonts['body'] );

		return '<div class="gg-courses-player' . ( '' !== $extra_class ? ' ' . esc_attr( $extra_class ) : '' ) . '"'
			. ' data-course-id="' . esc_attr( (string) $course_id ) . '"'
			. ( '' !== $style ? ' style="' . esc_attr( $style ) . '"' : '' )
			. '>';
	}

	/**
	 * Render the player for a course. `$original_content` is the course's own
	 * post_content (the description) — shown in the locked view for non-enrolled
	 * visitors and ignored for the enrolled player.
	 */
	public function render( int $course_id, string $original_content ): string {
		$member_id = $this->member_context->current_member_id();
		$can_view  = $this->access->can_view_course( $member_id, $course_id );
		$outline   = $this->lessons->course_outline( $course_id );
		$ordered   = $this->flatten( $outline );
		$completed = $member_id > 0 ? $this->progress->completed_lesson_map( $member_id, $course_id ) : array();

		if ( ! $can_view ) {
			$current = $this->select_current_lesson( $course_id, $ordered, $completed, array() );
			return $this->render_locked( $course_id, $member_id, $original_content, $outline, $current );
		}

		// Resolve drip + prerequisite availability once; thread it through nav and
		// content so "Today's practice" skips locked lessons and a locked lesson
		// never renders its body.
		$availability = $this->gate->evaluate_course( $member_id, $course_id );
		$current      = $this->select_current_lesson( $course_id, $ordered, $completed, $availability );
		$is_default   = '' === $this->requested_uuid();

		return $this->render_player( $course_id, $member_id, $outline, $ordered, $completed, $current, $is_default, $availability );
	}

	/**
	 * The raw, sanitized lesson UUID requested via the query var ('' when none).
	 */
	private function requested_uuid(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation selector; no state change.
		if ( ! isset( $_GET[ self::LESSON_QUERY_VAR ] ) || ! is_string( $_GET[ self::LESSON_QUERY_VAR ] ) ) {
			return '';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation selector; no state change.
		return sanitize_text_field( wp_unslash( $_GET[ self::LESSON_QUERY_VAR ] ) );
	}

	/**
	 * Resolve the lesson to display: the explicitly requested one (validated to
	 * belong to this course), else "Today's practice" (first incomplete), else the
	 * first lesson. Null when the course has no lessons.
	 *
	 * @param list<array<string, mixed>> $ordered      Flattened, ordered lessons.
	 * @param array<int, true>           $completed    Completed lesson id set.
	 * @param array<int, Availability>   $availability Gate state by lesson id (empty in the locked view).
	 * @return array<string, mixed>|null
	 */
	private function select_current_lesson( int $course_id, array $ordered, array $completed, array $availability ): ?array {
		if ( array() === $ordered ) {
			return null;
		}

		$uuid = $this->requested_uuid();
		if ( '' !== $uuid ) {
			$lesson = $this->lessons->find_by_uuid( $uuid );
			if ( null !== $lesson && $lesson['course_id'] === $course_id ) {
				return $lesson;
			}
		}

		// "Today's practice": first lesson not yet completed AND currently unlocked —
		// don't drop a Member onto a lesson that hasn't dripped yet.
		foreach ( $ordered as $entry ) {
			$avail = $availability[ (int) $entry['id'] ] ?? null;
			if ( ! isset( $completed[ $entry['id'] ] ) && ( null === $avail || $avail->unlocked ) ) {
				return $this->lessons->find( $entry['id'] );
			}
		}

		// All complete (or none started) — fall back to the first lesson.
		return $this->lessons->find( $ordered[0]['id'] );
	}

	/**
	 * Flatten the module→lesson outline into a single ordered lesson list (for
	 * prev/next and "first incomplete" resolution).
	 *
	 * @param list<array<string, mixed>> $outline
	 * @return list<array<string, mixed>>
	 */
	private function flatten( array $outline ): array {
		$ordered = array();
		foreach ( $outline as $module ) {
			$count = count( $module['lessons'] );
			foreach ( array_values( $module['lessons'] ) as $i => $lesson ) {
				// Where the lesson sits, for the header's eyebrow. Underscored so
				// nothing mistakes it for a stored lesson field.
				$lesson['_module_title'] = (string) ( $module['title'] ?? '' );
				$lesson['_module_pos']   = $i + 1;
				$lesson['_module_count'] = $count;
				$ordered[]               = $lesson;
			}
		}
		return $ordered;
	}

	/**
	 * The lesson header's eyebrow: its module and place in it ("Welcome &
	 * Foundations · Lesson 2 of 5"), the same on every lesson. It replaced
	 * "Today's practice", which showed only when the course was opened without
	 * a lesson and vanished on the first click (Rob, 2026-10). Landing on the
	 * first unfinished lesson is unchanged — only the label went.
	 *
	 * @param array<string, mixed>       $lesson
	 * @param list<array<string, mixed>> $ordered
	 */
	private static function position_eyebrow( array $lesson, array $ordered ): string {
		foreach ( $ordered as $entry ) {
			if ( (int) $entry['id'] !== (int) $lesson['id'] || '' === ( $entry['_module_title'] ?? '' ) ) {
				continue;
			}

			return '<p class="gg-courses-lesson__eyebrow">'
				. esc_html(
					sprintf(
						/* translators: 1: module title, 2: the studio's word for a lesson, title case, 3: position in the module, 4: lessons in the module. */
						__( '%1$s · %2$s %3$d of %4$d', 'gather-grove-courses' ),
						(string) $entry['_module_title'],
						Wording::singular( 'lesson' ),
						(int) $entry['_module_pos'],
						(int) $entry['_module_count']
					)
				)
				. '</p>';
		}

		return '';
	}

	/**
	 * The full enrolled player.
	 *
	 * @param list<array<string, mixed>> $outline
	 * @param list<array<string, mixed>> $ordered
	 * @param array<int, true>           $completed
	 * @param array<string, mixed>|null  $current
	 * @param array<int, Availability>   $availability
	 */
	private function render_player( int $course_id, int $member_id, array $outline, array $ordered, array $completed, ?array $current, bool $is_default, array $availability ): string {
		$total = count( $ordered );
		$done  = count( $completed );
		$view  = $this->requested_view();
		// Lessons the member is part way through by step check-offs (empty
		// unless the course has them on): partial credit for the ring and a
		// "3/8" in the nav.
		$partial  = $this->steps->partial_lessons( $member_id, $course_id, $completed );
		$nav      = $this->render_nav( $course_id, $outline, $completed, 'resources' === $view ? null : $current, $availability, $partial );
		$progress = $this->render_progress( $done, $total, StepProgress::credit( $partial ) );

		// 🔑 A boolean, not a built library. `render_tabs()` only ever asked
		// whether the count was zero, and answering it by assembling the whole
		// library read every published lesson's `content_json` on every lesson
		// view. `has_any()` answers cheapest-first and memoizes, so the
		// Resources view below costs nothing extra when it is the one asked for.
		$tabs = $this->render_tabs( $course_id, $view, $this->library->has_any( $course_id, $outline, $availability ) ? 1 : 0 );

		if ( 'resources' === $view ) {
			$main = $this->render_resources( $course_id, $this->library->for_course( $course_id, $outline, $availability ) );
		} else {
			// A lesson opened by UUID that the course map doesn't hold (its
			// module is drafted, so gate_rows() leaves it out) asks the gate
			// directly instead of falling through to "unlocked".
			$main = null === $current
				? '<p class="gg-courses-lesson__empty">' . esc_html( sprintf( /* translators: 1: the studio's word for a course, 2: its word for lessons (both lowercase). */ __( 'This %1$s has no %2$s yet.', 'gather-grove-courses' ), Wording::lower( 'course' ), Wording::lower( 'lesson', true ) ) ) . '</p>'
				: $this->render_lesson( $course_id, $member_id, $current, $ordered, isset( $completed[ $current['id'] ] ), $is_default, $availability[ (int) $current['id'] ] ?? $this->gate->evaluate( $member_id, (int) $current['id'] ) );
		}

		return $this->wrapper_open( $course_id )
			. '<aside class="gg-courses-player__sidebar">' . $progress . $tabs . $nav . '</aside>'
			. '<section class="gg-courses-player__main">' . $main . '</section>'
			. '</div>';
	}

	/**
	 * The requested player view: 'resources' or '' (lessons).
	 */
	private function requested_view(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view selector; no state change.
		if ( ! isset( $_GET[ self::VIEW_QUERY_VAR ] ) || ! is_string( $_GET[ self::VIEW_QUERY_VAR ] ) ) {
			return '';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view selector; no state change.
		return 'resources' === sanitize_key( wp_unslash( $_GET[ self::VIEW_QUERY_VAR ] ) ) ? 'resources' : '';
	}

	/**
	 * The Lessons / Resources switch at the top of the sidebar (1.23.0). Plain
	 * links, server-rendered, like every other navigation in the player — no
	 * JS, and the browser's back button does the right thing. Hidden entirely
	 * when the library is empty: a tab that opens onto nothing is noise.
	 */
	private function render_tabs( int $course_id, string $view, int $resource_sections ): string {
		if ( 0 === $resource_sections && 'resources' !== $view ) {
			return '';
		}

		$course_url    = $this->player_url( array(), $course_id );
		$resources_url = $this->player_url( array( self::VIEW_QUERY_VAR => 'resources' ), $course_id );
		$is_resources  = 'resources' === $view;

		return '<nav class="gg-courses-player__tabs" aria-label="' . esc_attr__( 'Course sections', 'gather-grove-courses' ) . '">'
			. '<a class="gg-courses-player__tab' . ( $is_resources ? '' : ' is-current' ) . '" href="' . esc_url( $course_url ) . '"' . ( $is_resources ? '' : ' aria-current="page"' ) . '>'
			. esc_html( Wording::plural( 'lesson' ) ) . '</a>'
			. '<a class="gg-courses-player__tab' . ( $is_resources ? ' is-current' : '' ) . '" href="' . esc_url( $resources_url ) . '"' . ( $is_resources ? ' aria-current="page"' : '' ) . '>'
			. esc_html__( 'Resources', 'gather-grove-courses' ) . '</a>'
			. '</nav>';
	}

	/**
	 * The Resource Library view: every section the member may see, each a
	 * titled list of download links; lesson-sourced items name their lesson.
	 *
	 * A lesson-grouped section (a course where an author marked blocks "Also
	 * show in Resources" — {@see \GatherGrove\Courses\Resources\ResourceLibrary})
	 * sits under its module's heading and carries that lesson's marked video
	 * and audio as well, rendered through {@see LessonContentRenderer::render_media()}:
	 * our own player for a file, the provider's embed for a YouTube/Vimeo link,
	 * and — because that seam emits no lesson or block id — no watch gate, no
	 * resume position and no completion from here. A link back into the lesson
	 * closes the section, for the part of the lesson the library does not hold.
	 *
	 * @param list<array<string, mixed>> $sections
	 */
	private function render_resources( int $course_id, array $sections ): string {
		$html  = '<article class="gg-courses-resources">';
		$html .= '<header class="gg-courses-lesson__header"><h1 class="gg-courses-lesson__title">' . esc_html__( 'Resource Library', 'gather-grove-courses' ) . '</h1></header>';

		if ( array() === $sections ) {
			$html .= '<p class="gg-courses-lesson__empty">' . esc_html__( 'No resources yet.', 'gather-grove-courses' ) . '</p>';
			return $html . '</article>';
		}

		$module = null;
		foreach ( $sections as $section ) {
			if ( 'lesson' === ( $section['kind'] ?? '' ) ) {
				$heading = (string) ( $section['module'] ?? '' );
				if ( $heading !== $module && '' !== $heading ) {
					$html .= '<h2 class="gg-courses-resources__module">' . esc_html( $heading ) . '</h2>';
				}
				$module = $heading;
				$html  .= $this->render_resource_lesson( $course_id, $section, '' !== $heading ? 'h3' : 'h2' );
				continue;
			}

			$module = null;
			$html  .= '<section class="gg-courses-resources__section">';
			if ( '' !== $section['title'] ) {
				$html .= '<h2 class="gg-courses-resources__title">' . esc_html( $section['title'] ) . '</h2>';
			}
			$html .= $this->render_resource_list( $section['items'] ) . '</section>';
		}

		return $html . '</article>';
	}

	/**
	 * One lesson's group in the Resource Library: its media, then its
	 * downloads, then a link into the lesson itself.
	 *
	 * @param array<string, mixed> $section A lesson-grouped section from ResourceLibrary.
	 * @param string               $tag     Heading element — h3 under a module heading, else h2.
	 */
	private function render_resource_lesson( int $course_id, array $section, string $tag ): string {
		$html  = '<section class="gg-courses-resources__section gg-courses-resources__section--lesson">';
		$html .= '<' . $tag . ' class="gg-courses-resources__title gg-courses-resources__lesson-title">' . esc_html( (string) $section['title'] ) . '</' . $tag . '>';

		$media = is_array( $section['media'] ?? null ) ? $section['media'] : array();
		if ( array() !== $media ) {
			$html .= '<div class="gg-courses-resources__media">';
			foreach ( $media as $item ) {
				$html .= $this->content->render_media( (string) $item['url'], (string) $item['type'], (string) ( $item['poster'] ?? '' ), is_array( $item['card'] ?? null ) ? $item['card'] : array() );
			}
			$html .= '</div>';
		}

		if ( array() !== $section['items'] ) {
			$html .= $this->render_resource_list( $section['items'] );
		}

		$uuid = (string) ( $section['lesson_uuid'] ?? '' );
		if ( '' !== $uuid ) {
			/* translators: %s: the studio's word for a lesson, lowercase. */
			$label = sprintf( __( 'Go to this %s', 'gather-grove-courses' ), Wording::lower( 'lesson' ) );
			$html .= '<p class="gg-courses-resources__lesson-link"><a href="' . esc_url( $this->player_url( array( self::LESSON_QUERY_VAR => $uuid ), $course_id ) ) . '">'
				. esc_html( $label ) . '</a></p>';
		}

		return $html . '</section>';
	}

	/**
	 * A list of download links (the 1.23.0 markup, unchanged).
	 *
	 * @param list<array{url:string, label:string, source:string}> $items
	 */
	private function render_resource_list( array $items ): string {
		$html = '<ul class="gg-courses-resources__list">';
		foreach ( $items as $item ) {
			$html .= '<li class="gg-courses-resources__item">'
				. '<a class="gg-courses-resources__link" href="' . esc_url( $item['url'] ) . '" download rel="noopener">' . esc_html( $item['label'] ) . '</a>';
			if ( '' !== $item['source'] ) {
				$html .= '<span class="gg-courses-resources__source">' . esc_html( $item['source'] ) . '</span>';
			}
			$html .= '</li>';
		}

		return $html . '</ul>';
	}

	/**
	 * Circular progress indicator + "N of M complete" label.
	 */
	private function render_progress( int $done, int $total, float $partial = 0.0 ): string {
		$pct = ProgressRepository::percent( $done, $total, $partial );

		return '<div class="gg-courses-progress" role="img" aria-label="'
			. esc_attr(
				sprintf(
					/* translators: %d: course completion percentage. */
					__( '%d%% complete', 'gather-grove-courses' ),
					$pct
				)
			) . '">'
			. '<div class="gg-courses-progress__ring" style="--gg-courses-progress:' . esc_attr( (string) $pct ) . '">'
			. '<span class="gg-courses-progress__pct">' . esc_html( (string) $pct ) . '%</span>'
			. '</div>'
			. '<p class="gg-courses-progress__label">'
			. esc_html( self::progress_label( $done, $total ) )
			. '</p></div>';
	}

	/**
	 * The "1 of 27 lessons complete" sentence under the ring. Public + static so
	 * the progress REST payload can hand player.js the same sentence to repaint
	 * after a completion — the ring alone updating left the label stale.
	 */
	public static function progress_label( int $done, int $total ): string {
		return sprintf(
			/* translators: 1: completed lesson count, 2: total lesson count, 3: the studio's word for lesson(s), lowercase, already singular or plural to match the total. */
			_n( '%1$d of %2$d %3$s complete', '%1$d of %2$d %3$s complete', $total, 'gather-grove-courses' ),
			$done,
			$total,
			Wording::lower_for_count( 'lesson', $total )
		);
	}

	/**
	 * The module → lesson navigation list.
	 *
	 * @param list<array<string, mixed>>               $outline
	 * @param array<int, true>                         $completed
	 * @param array<string, mixed>|null                $current
	 * @param array<int, Availability>                 $availability
	 * @param array<int, array{done: int, total: int}> $partial Step check-off counts of lessons part way through.
	 */
	private function render_nav( int $course_id, array $outline, array $completed, ?array $current, array $availability, array $partial = array() ): string {
		$current_id = null !== $current ? (int) $current['id'] : 0;

		// Lesson thumbnails, when the course has them on: one read of the
		// course's lesson content. Off (the default), the nav is unchanged.
		$thumbs = null !== $this->thumbnails && LessonThumbnails::enabled( $course_id )
			? $this->thumbnails->for_course( $course_id, $outline )
			: null;
		$number = 0;

		$html = '<nav class="gg-courses-nav' . ( null !== $thumbs ? ' gg-courses-nav--thumbs' : '' ) . '" data-gg-course="' . esc_attr( (string) $course_id ) . '"'
			. ' aria-label="' . esc_attr__( 'Course lessons', 'gather-grove-courses' ) . '">';

		foreach ( $outline as $module ) {
			// Only the module the member is in starts open; the rest show their
			// title and count, and open on a click.
			$holds_current = in_array( $current_id, array_map( 'intval', array_column( $module['lessons'], 'id' ) ), true );
			$html         .= NavModule::open_tag( $module, true, $holds_current );
			$html         .= '<ul class="gg-courses-nav__lessons">';

			foreach ( $module['lessons'] as $lesson ) {
				$lesson_id  = (int) $lesson['id'];
				$is_done    = isset( $completed[ $lesson_id ] );
				$avail      = $availability[ $lesson_id ] ?? null;
				$is_locked  = ! $is_done && null !== $avail && ! $avail->unlocked;
				$is_current = $lesson_id === $current_id;
				$classes    = 'gg-courses-nav__lesson'
					. ( $is_current ? ' is-current' : '' )
					. ( $is_done ? ' is-complete' : '' )
					. ( $is_locked ? ' is-locked' : '' );

				// A locked lesson stays navigable (a Member can open it to see when it
				// unlocks) — the content area, not the nav, withholds the body.
				$glyph = $is_done ? '✓' : ( $is_locked ? '🔒' : '' );

				$html .= '<li class="' . esc_attr( $classes ) . '">';
				$html .= '<a href="' . esc_url( $this->lesson_url( (string) $lesson['uuid'] ) ) . '"'
					. ( $is_current ? ' aria-current="true"' : '' ) . '>';
				$html .= '<span class="gg-courses-nav__check" aria-hidden="true">' . $glyph . '</span>';
				++$number;
				if ( null !== $thumbs ) {
					$html .= NavModule::thumb( $thumbs[ $lesson_id ] ?? '', $number );
				}
				$html .= '<span class="gg-courses-nav__lesson-title">' . esc_html( (string) $lesson['title'] ) . '</span>';
				if ( $is_locked ) {
					$html .= $this->unlock_badge( $avail );
				} elseif ( isset( $partial[ $lesson_id ] ) ) {
					$html .= self::steps_badge( $partial[ $lesson_id ]['done'], $partial[ $lesson_id ]['total'] );
				} else {
					$html .= $this->duration_badge( $lesson['estimated_duration_min'] ?? null );
				}
				$html .= '</a></li>';
			}

			$html .= NavModule::close_tag();
		}

		return $html . '</nav>';
	}


	/**
	 * The current lesson content area: eyebrow, title, body, transcript, the
	 * mark-complete control, and prev/next.
	 *
	 * @param array<string, mixed>       $lesson
	 * @param list<array<string, mixed>> $ordered
	 * @param Availability|null          $availability Gate state of this lesson (null ⇒ treat as unlocked).
	 */
	private function render_lesson( int $course_id, int $member_id, array $lesson, array $ordered, bool $is_complete, bool $is_default, ?Availability $availability ): string {
		// A drip- / prerequisite-locked lesson never renders its body (the renderer
		// half of §9 defense in depth) — show why and when it unlocks instead.
		if ( null !== $availability && ! $availability->unlocked ) {
			return $this->render_locked_lesson( $lesson, $availability, $ordered );
		}

		$decoded = null !== $lesson['content_json'] ? $this->sanitizer->json( (string) $lesson['content_json'] ) : null;

		/**
		 * Customize a lesson's decoded payload before render (courses-spec §5.3).
		 *
		 * @param array<string, mixed>|null $decoded   Decoded content_json.
		 * @param int                       $lesson_id The lesson id.
		 * @param int                       $member_id The viewing Member.
		 */
		$decoded = apply_filters( 'gather_grove/courses/lesson_payload', $decoded, (int) $lesson['id'], $this->member_context->current_member_id() );

		$eyebrow = self::position_eyebrow( $lesson, $ordered );

		// The member's own watch state for this lesson, from any device (D13):
		// resume positions and satisfied gates, one indexed read.
		$watch_state = $member_id > 0 ? $this->watch_state->for_lesson( $member_id, (int) $lesson['id'] ) : array();

		// A member who only TEACHES this course saves nothing to their account
		// (AccessPolicy::can_complete() refuses it). `data-gg-watch-sync="off"`
		// tells media.js not to try, rather than posting saves the server 403s.
		$teaching_only = $this->access->is_teaching_only( $member_id, $course_id );

		// Step check-offs (StepChecks): a Done toggle under each video of a
		// multi-video lesson, for a member who can make progress here. The
		// mode comes from the course, so the toggles carry its wording.
		$step_mode  = StepChecks::mode( $course_id );
		$steps      = $member_id > 0 && ! $teaching_only ? $this->steps->lesson_steps( $lesson, $step_mode ) : array();
		$steps_done = array() !== $steps ? array_values( array_intersect( $steps, $this->step_checks->for_lesson( $member_id, (int) $lesson['id'] ) ) ) : array();

		$html  = '<article class="gg-courses-lesson" data-lesson-id="' . esc_attr( (string) $lesson['id'] ) . '"'
			. ( $teaching_only ? ' data-gg-watch-sync="off"' : '' )
			. ( array() !== $steps ? ' data-gg-steps="' . esc_attr( (string) count( $steps ) ) . '"' : '' )
			. $this->watch_state_attribute( $watch_state ) . '>';
		$html .= '<header class="gg-courses-lesson__header">' . $eyebrow
			. '<h1 class="gg-courses-lesson__title">' . esc_html( (string) $lesson['title'] ) . '</h1>'
			. ( array() !== $steps ? self::steps_summary( count( $steps_done ), count( $steps ), $step_mode ) : '' )
			. '</header>';
		// Blocks render in authored order inside render_body (materials included);
		// the transcript stays a lesson-level trailer.
		$html .= '<div class="gg-courses-lesson__content">' . $this->content->render_body(
			(string) $lesson['content_type'],
			is_array( $decoded ) ? $decoded : null,
			array(
				'lesson_id'  => (int) $lesson['id'],
				'course_id'  => $course_id,
				'steps'      => $steps,
				'steps_done' => $steps_done,
			)
		) . '</div>';
		$html .= $this->content->render_transcript( is_array( $decoded ) ? $decoded : null );

		// Live lessons (§3.2): surface the Session recording when one is watchable.
		// Whether a self-mark "Mark as watched" is offered tracks recording
		// availability — a live lesson with no recording completes via attendance
		// (§3.1), not a self-mark. On-demand lessons always allow a manual mark.
		$can_self_complete = true;
		if ( 1 === (int) $lesson['live_session_required'] ) {
			// The session's time and, for a booked member, its Join button. A
			// teacher hosts from Booking's instructor dashboard, not from here.
			if ( ! $teaching_only ) {
				$html .= $this->render_live_panel( (int) $lesson['id'], $member_id );
			}
			$recording         = $this->recordings->recording_state( (int) $lesson['id'], $member_id, (string) $lesson['recording_policy'] );
			$html             .= $this->render_recording_panel( $recording );
			$can_self_complete = 'available' === $recording['state'];
		}

		// A quiz, when the lesson carries one, is the completion path (ADR 0010 §1):
		// the lesson is not complete until the quiz passes, so the manual "mark
		// complete" button is suppressed in favour of the quiz. A lesson already
		// complete by another path (e.g. attendance on a live lesson) still shows its
		// completed status above the quiz. Un-assessed lessons keep the manual control.
		//
		// A member who only TEACHES this course (instructor of record, no
		// enrollment) can open every lesson but completes nothing — nothing
		// they do here is progress (AccessPolicy::can_complete()). Offering
		// them Mark complete, or a quiz to submit, would only earn a refusal,
		// so they get one plain line saying why instead.
		if ( $teaching_only ) {
			$html .= '<p class="gg-courses-lesson__teaching-note">'
				. esc_html( sprintf( /* translators: %s: the studio's word for a course, lowercase. */ __( 'You teach this %s, so nothing here is tracked as progress for you.', 'gather-grove-courses' ), Wording::lower( 'course' ) ) )
				. '</p>';
		} else {
			$html .= $this->render_completion( $lesson, $member_id, $is_complete, $can_self_complete, $watch_state, self::next_in( $lesson, $ordered ) );
		}

		ob_start();

		/**
		 * Append UI to a lesson in the player (courses-spec §5.3). Fires after the
		 * lesson body, transcript, and completion controls (quiz / mark-complete)
		 * and before the prev/next pager — the natural slot for per-lesson add-ons
		 * such as a lesson discussion block. Echoed output is captured and emitted
		 * inside the lesson `<article>`. Only fires for an unlocked lesson the
		 * viewer may see — never in the drip-locked or not-enrolled views.
		 *
		 * @param array<string, mixed> $lesson    The full lesson row being rendered.
		 * @param int                  $member_id The viewing Member.
		 */
		do_action( 'gather_grove/courses/after_lesson_content', $lesson, $member_id );
		$html .= (string) ob_get_clean();

		$html .= $this->render_pager( $lesson, $ordered );
		$html .= '</article>';

		return $html;
	}

	/**
	 * The recording panel for a live lesson (courses-spec §3.2). Renders the
	 * player when a recording is watchable, else an explanatory notice that
	 * distinguishes "not eligible" from "not yet available" (handshakes §2.4
	 * failure modes).
	 *
	 * @param array{state:string, session_id:int, url:string} $recording
	 */
	/**
	 * The live session for this lesson: when it is, and a Join button for a
	 * member booked on an online one. Empty when no session is ahead.
	 *
	 * @param int $lesson_id The lesson.
	 * @param int $member_id The viewing Member.
	 */
	private function render_live_panel( int $lesson_id, int $member_id ): string {
		if ( null === $this->live_join ) {
			return '';
		}

		$live = $this->live_join->join_state( $lesson_id, $this->member_context->wp_user_id_for_member( $member_id ), time() );

		return self::live_panel_html( $live, $lesson_id );
	}

	/**
	 * Markup for a join state (pure, so it is unit-testable).
	 *
	 * @param array{state:string, session_id:int, url:string, starts_at:int, ends_at:int, location_id:int} $live The join state.
	 * @param int                                                                                          $lesson_id The lesson (for the data attribute).
	 */
	public static function live_panel_html( array $live, int $lesson_id ): string {
		if ( LiveSessionJoin::STATE_NONE === $live['state'] || $live['starts_at'] <= 0 ) {
			return '';
		}

		$when = Dates::format_utc( gmdate( 'Y-m-d H:i:s', $live['starts_at'] ), true );
		if ( $live['ends_at'] > $live['starts_at'] ) {
			$when .= ' – ' . (string) wp_date( (string) get_option( 'time_format', 'g:i a' ), $live['ends_at'] );
		}

		$html  = '<section class="gg-courses-lesson__live gg-courses-lesson__live--' . esc_attr( $live['state'] ) . '" data-gg-live-session="' . esc_attr( (string) $live['session_id'] ) . '" data-gg-lesson-live="' . esc_attr( (string) $lesson_id ) . '">';
		$html .= '<h2 class="gg-courses-lesson__live-title">' . esc_html__( 'Live session', 'gather-grove-courses' ) . '</h2>';
		$html .= '<p class="gg-courses-lesson__live-when">' . esc_html( $when ) . '</p>';

		if ( LiveSessionJoin::STATE_JOIN === $live['state'] ) {
			$html .= '<p class="gg-courses-lesson__live-action"><a class="gg-courses-button gg-courses-lesson__live-join" href="' . esc_url( $live['url'] ) . '" target="_blank" rel="noopener noreferrer">'
				. esc_html(
					sprintf(
						/* translators: %s: the studio's word for a lesson, lowercase. */
						__( 'Join live %s', 'gather-grove-courses' ),
						Wording::lower( 'lesson' )
					)
				)
				. '</a></p>';
		} elseif ( LiveSessionJoin::STATE_NOT_BOOKED === $live['state'] ) {
			$html .= '<p class="gg-courses-lesson__live-note">' . esc_html__( 'Book your place in this session and the join link appears here.', 'gather-grove-courses' ) . '</p>';
		}

		return $html . '</section>';
	}

	private function render_recording_panel( array $recording ): string {
		if ( 'available' === $recording['state'] ) {
			return '<section class="gg-courses-lesson__recording">'
				. '<h2 class="gg-courses-lesson__recording-title">' . esc_html__( 'Session recording', 'gather-grove-courses' ) . '</h2>'
				. $this->content->render_recording( $recording['url'] )
				. '</section>';
		}

		$notice = 'ineligible' === $recording['state']
			? sprintf( /* translators: 1: the studio's word for a cohort, 2: its word for members (both lowercase) — reads "cohort members" by default. */ __( 'This recording is available to %1$s %2$s who attended the live session.', 'gather-grove-courses' ), Wording::lower( 'cohort' ), Wording::lower( 'member', true ) )
			: __( 'The recording for this session is not yet available.', 'gather-grove-courses' );

		return '<section class="gg-courses-lesson__recording gg-courses-lesson__recording--' . esc_attr( $recording['state'] ) . '">'
			. '<p class="gg-courses-lesson__recording-notice">' . esc_html( $notice ) . '</p>'
			. '</section>';
	}

	/**
	 * The lesson's completion controls: the mark-complete button.
	 *
	 * @param array<string, mixed>                                                  $lesson            The lesson row.
	 * @param int                                                                   $member_id         The viewing Member.
	 * @param bool                                                                  $is_complete       Whether the lesson is complete.
	 * @param bool                                                                  $can_self_complete Whether a manual mark is allowed.
	 * @param array<string, array{satisfied: bool, position: int, updated_at: int}> $watch_state       The member's stored state for this lesson.
	 * @param array<string, mixed>|null                                             $next              The lesson after this one, for the finish bar's Next button.
	 */
	private function render_completion( array $lesson, int $member_id, bool $is_complete, bool $can_self_complete, array $watch_state, ?array $next = null ): string {
		

		return $this->render_complete_control( $lesson, $is_complete, $can_self_complete, $watch_state, $next );
	}

	/**
	 * The lesson after `$current` in the course's order, or null at the end.
	 *
	 * @param array<string, mixed>       $current
	 * @param list<array<string, mixed>> $ordered
	 * @return array<string, mixed>|null
	 */
	private static function next_in( array $current, array $ordered ): ?array {
		foreach ( $ordered as $i => $entry ) {
			if ( (int) $entry['id'] === (int) $current['id'] ) {
				return $ordered[ $i + 1 ] ?? null;
			}
		}

		return null;
	}

	/**
	 * The finished bar: the lesson's completed state, with a Next button when
	 * there is a lesson after it — complete, then continue, in one place.
	 * `player.js` paints the same markup after a click (`onCompleted()`), from
	 * the `data-gg-next-*` the unfinished bar carries.
	 *
	 * @param array<string, mixed>|null $next
	 */
	private function render_finished_bar( ?array $next ): string {
		// The next lesson's title is a line of its own, not the button label:
		// a long title in a caps pill wrapped to three lines on a phone.
		$html = '<div class="gg-courses-lesson__status is-complete gg-courses-finish gg-courses-finish--done">'
			. '<span class="gg-courses-finish__icon" aria-hidden="true">✓</span>'
			. '<div class="gg-courses-finish__text">'
			. '<p class="gg-courses-finish__title">'
			/* translators: %s: the studio's word for a lesson, title case. */
			. esc_html( sprintf( __( '%s complete', 'gather-grove-courses' ), Wording::singular( 'lesson' ) ) )
			. '</p>';

		if ( null === $next ) {
			return $html . '</div></div>';
		}

		return $html
			/* translators: %s: the next lesson's title. */
			. '<p class="gg-courses-finish__sub">' . esc_html( sprintf( __( 'Up next: %s', 'gather-grove-courses' ), (string) $next['title'] ) ) . '</p>'
			. '</div>'
			. '<a class="gg-courses-button gg-courses-finish__next" href="' . esc_url( $this->lesson_url( (string) $next['uuid'] ) ) . '">'
			/* translators: %s: the studio's word for a lesson, lowercase. */
			. esc_html( sprintf( __( 'Next %s', 'gather-grove-courses' ), Wording::lower( 'lesson' ) ) )
			. ' <span aria-hidden="true">→</span></a></div>';
	}

	/**
	 * The mark-complete control. A completed lesson shows a static "Completed"
	 * state; an incomplete one shows the action button the JS posts to REST —
	 * but only when self-completion is offered. A live lesson with no watchable
	 * recording offers no button: it completes via attendance (§3.1), and the
	 * REST endpoint enforces the same rule (defense in depth, §9).
	 *
	 * **Watch-gated lessons render the button DISABLED** with a plain hint
	 * (kickoff D12). Not decoration: an enabled button beside an active gate is
	 * simply a bypass, and the REST route refuses that combination anyway, so an
	 * enabled button would only produce a 403 the Member cannot act on. At
	 * threshold `media.js` completes the lesson on its own — the Member should not
	 * have to confirm what the player already knows — and `player.js`'s existing
	 * onCompleted() paints the result through the same path a click would.
	 *
	 * The gate is released client-side if the media errors or reports a non-finite
	 * duration (D11), so a dead CDN link can never trap somebody behind a lesson.
	 *
	 * **A gate the member already satisfied — on any device — renders ENABLED**
	 * (D13). The server-stored satisfied set is exactly what
	 * `ProgressController` unions into the claim, so the click this offers is
	 * one the route will accept; showing it disabled would make somebody who
	 * watched on their phone re-watch on their laptop for nothing. Enabled is
	 * not completed: the click stays theirs.
	 *
	 * @param array<string, mixed>                                                  $lesson
	 * @param array<string, array{satisfied: bool, position: int, updated_at: int}> $watch_state The member's stored state for this lesson.
	 */
	private function render_complete_control( array $lesson, bool $is_complete, bool $can_self_complete, array $watch_state = array(), ?array $next = null ): string {
		if ( $is_complete ) {
			return $this->render_finished_bar( $next );
		}

		if ( ! $can_self_complete ) {
			return '';
		}

		// A live/recording lesson reads as "Mark as watched"; on-demand as "Mark complete".
		$label = 1 === (int) $lesson['live_session_required']
			? __( 'Mark as watched', 'gather-grove-courses' )
			: __( 'Mark complete', 'gather-grove-courses' );

		// A live lesson is never watch-gated (D11) — its recording is usually a
		// provider embed we do not own, so no coverage signal exists to gate on.
		$gated_ids = 1 === (int) $lesson['live_session_required']
			? array()
			: WatchGate::gated_block_ids( $lesson['content_json'] ?? null );
		$gated     = array() !== $gated_ids;

		// Interactive blocks that must signal completion first (InteractiveGate,
		// spec §1.6). Never on a live lesson, for the same reason as the watch
		// gate. The page claims them as the widgets finish (player.js); a
		// widget that restores finished progress claims again on load.
		$interactive_ids = 1 === (int) $lesson['live_session_required']
			? array()
			: InteractiveGate::gated_block_ids( $lesson['content_json'] ?? null );

		$attributes = ' data-gather-grove-courses-complete data-lesson-id="' . esc_attr( (string) $lesson['id'] ) . '"';
		$hint       = '';
		$disabled   = false;
		if ( $gated && $this->all_satisfied( $gated_ids, $watch_state ) ) {
			// Already watched, here or elsewhere: the button starts enabled and
			// carries the claim, exactly as media.js leaves it after a release.
			$attributes .= ' data-gg-media-blocks="' . esc_attr( (string) wp_json_encode( $gated_ids ) ) . '"';
		} elseif ( $gated ) {
			$disabled    = true;
			$attributes .= ' data-gg-watch-gated="1"';
			$hint        = '<p class="gg-courses-lesson__watch-hint">'
				. esc_html__( 'Watch to the end to mark this complete.', 'gather-grove-courses' )
				. '</p>';
		}

		if ( array() !== $interactive_ids ) {
			$disabled    = true;
			$attributes .= ' data-gg-interactive-gated="' . esc_attr( (string) wp_json_encode( $interactive_ids ) ) . '"';
			$hint       .= '<p class="gg-courses-lesson__interactive-hint">'
				. esc_html__( 'Finish the activity above to mark this complete.', 'gather-grove-courses' )
				. '</p>';
		}

		if ( $disabled ) {
			$attributes .= ' disabled';
		}

		// The finish bar (Rob, 2026-10: "make the Complete button at the end of
		// a lesson larger"): a full-width card that asks the question, with the
		// button beside it. The button stays a direct child of the actions
		// region — player.js swaps that region for the finished bar.
		$next_attributes = null === $next ? '' : ' data-gg-next-url="' . esc_url( $this->lesson_url( (string) $next['uuid'] ) ) . '" data-gg-next-title="' . esc_attr( (string) $next['title'] ) . '"';

		return '<div class="gg-courses-lesson__actions gg-courses-finish"' . $next_attributes . '>'
			. '<div class="gg-courses-finish__text">'
			. '<p class="gg-courses-finish__title">'
			/* translators: %s: the studio's word for a lesson, lowercase. */
			. esc_html( sprintf( __( 'Finished this %s?', 'gather-grove-courses' ), Wording::lower( 'lesson' ) ) )
			. '</p>'
			. '<p class="gg-courses-finish__sub">' . esc_html__( 'Mark it complete to save your progress.', 'gather-grove-courses' ) . '</p>'
			. $hint
			. '</div>'
			. '<button type="button" class="gg-courses-button gg-courses-button--complete"' . $attributes . '>'
			. esc_html( $label )
			. '</button></div>';
	}

	/**
	 * Whether every gated block ({@see WatchGate}: a threshold on media we render
	 * ourselves) is in the member's server-stored satisfied set.
	 *
	 * A read-side echo of the REST route's own check — which stays the authority,
	 * because this one only decides how a button looks. `ProgressController`
	 * re-reads the same `content_json` and the same stored set and refuses a
	 * self-mark regardless of what the markup says (§9 defense in depth).
	 *
	 * @param list<string>                                                          $gated_ids
	 * @param array<string, array{satisfied: bool, position: int, updated_at: int}> $watch_state
	 */
	private function all_satisfied( array $gated_ids, array $watch_state ): bool {
		foreach ( $gated_ids as $block_id ) {
			if ( empty( $watch_state[ $block_id ]['satisfied'] ) ) {
				return false;
			}
		}

		return array() !== $gated_ids;
	}

	/**
	 * "3 of 8 videos done" under the lesson title, so a member knows where
	 * they are in a long lesson. `player.js` repaints the numbers in place.
	 */
	public static function steps_summary( int $done, int $total, string $mode ): string {
		$text = self::steps_summary_text( $done, $total, $mode );

		return '<p class="gg-courses-lesson__steps" data-gg-steps-summary data-gg-steps-mode="' . esc_attr( $mode ) . '">'
			. '<span class="gg-courses-lesson__steps-bar" aria-hidden="true"><span style="width:' . esc_attr( (string) ( $total > 0 ? (int) round( 100 * min( $done, $total ) / $total ) : 0 ) ) . '%"></span></span>'
			. '<span class="gg-courses-lesson__steps-text">' . esc_html( $text ) . '</span>'
			. '</p>';
	}

	/**
	 * The sentence inside {@see steps_summary()}. Public + static so the
	 * `/steps` response can hand `player.js` the same words to repaint.
	 */
	public static function steps_summary_text( int $done, int $total, string $mode ): string {
		if ( StepChecks::MODE_MEDIA === $mode ) {
			/* translators: 1: steps ticked off, 2: steps in the lesson (videos and audio). */
			return sprintf( _n( '%1$d of %2$d done', '%1$d of %2$d done', $total, 'gather-grove-courses' ), $done, $total );
		}

		/* translators: 1: videos ticked off, 2: videos in the lesson. */
		return sprintf( _n( '%1$d of %2$d video done', '%1$d of %2$d videos done', $total, 'gather-grove-courses' ), $done, $total );
	}

	/**
	 * The nav's "3/8" for a lesson the member is part way through.
	 */
	private static function steps_badge( int $done, int $total ): string {
		return '<span class="gg-courses-nav__steps" title="' . esc_attr(
			/* translators: 1: steps ticked off, 2: steps in the lesson. */
			sprintf( __( '%1$d of %2$d done', 'gather-grove-courses' ), $done, $total )
		) . '">' . esc_html( $done . '/' . $total ) . '</span>';
	}

	/**
	 * The member's saved watch state as a `data-gg-watch-state` attribute for
	 * `media.js` to seed from, or '' when there is none — so a lesson nobody
	 * has watched renders exactly the markup it always did.
	 *
	 * Shape: `{ "<block id>": { "satisfied": bool, "position": seconds,
	 * "updated": unix seconds } }`. Only the viewing member's own rows ever reach
	 * here; nothing about any other member is emitted.
	 *
	 * @param array<string, array{satisfied: bool, position: int, updated_at: int}> $watch_state
	 */
	private function watch_state_attribute( array $watch_state ): string {
		if ( array() === $watch_state ) {
			return '';
		}

		$payload = array();
		foreach ( $watch_state as $block_id => $state ) {
			$payload[ (string) $block_id ] = array(
				'satisfied' => $state['satisfied'],
				'position'  => $state['position'],
				'updated'   => $state['updated_at'],
			);
		}

		// Cast to an object: a numeric-looking block id would otherwise make PHP
		// encode the map as a JSON list.
		return ' data-gg-watch-state="' . esc_attr( (string) wp_json_encode( (object) $payload ) ) . '"';
	}

	/**
	 * Prev / next navigation across the flattened lesson order.
	 *
	 * @param array<string, mixed>       $current
	 * @param list<array<string, mixed>> $ordered
	 */
	private function render_pager( array $current, array $ordered ): string {
		$index = null;
		foreach ( $ordered as $i => $entry ) {
			if ( (int) $entry['id'] === (int) $current['id'] ) {
				$index = $i;
				break;
			}
		}
		if ( null === $index ) {
			return '';
		}

		$prev = $index > 0 ? $ordered[ $index - 1 ] : null;
		$next = $index < count( $ordered ) - 1 ? $ordered[ $index + 1 ] : null;

		$html = '<nav class="gg-courses-pager" aria-label="' . esc_attr__( 'Lesson navigation', 'gather-grove-courses' ) . '">';
		if ( null !== $prev ) {
			$html .= '<a class="gg-courses-pager__link gg-courses-pager__prev" rel="prev" href="' . esc_url( $this->lesson_url( (string) $prev['uuid'] ) ) . '">'
				. '<span class="gg-courses-pager__dir">' . esc_html__( 'Previous', 'gather-grove-courses' ) . '</span>'
				. '<span class="gg-courses-pager__title">' . esc_html( (string) $prev['title'] ) . '</span></a>';
		}
		if ( null !== $next ) {
			$html .= '<a class="gg-courses-pager__link gg-courses-pager__next" rel="next" href="' . esc_url( $this->lesson_url( (string) $next['uuid'] ) ) . '">'
				. '<span class="gg-courses-pager__dir">' . esc_html__( 'Next', 'gather-grove-courses' ) . '</span>'
				. '<span class="gg-courses-pager__title">' . esc_html( (string) $next['title'] ) . '</span></a>';
		}

		return $html . '</nav>';
	}

	/**
	 * Whether the outline (published modules only) lists this lesson.
	 *
	 * @param list<array<string, mixed>> $outline Course outline.
	 */
	private static function outline_has( array $outline, int $lesson_id ): bool {
		foreach ( $outline as $module ) {
			foreach ( (array) ( $module['lessons'] ?? array() ) as $lesson ) {
				if ( (int) ( $lesson['id'] ?? 0 ) === $lesson_id ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * The not-enrolled, locked view: description + enroll CTA + a preview-aware
	 * outline. A previewable, currently-selected lesson still renders its body.
	 *
	 * @param list<array<string, mixed>> $outline
	 * @param array<string, mixed>|null  $current
	 */
	private function render_locked( int $course_id, int $member_id, string $original_content, array $outline, ?array $current ): string {
		// Only a preview lesson the course's outline shows: the outline leaves
		// out drafted modules, and a lesson looked up by its uuid was checked
		// against the lesson's own status alone (security audit 2026-11-19,
		// L-S2; 1.52.1 closed the enrolled path).
		$preview_open = null !== $current
			&& 1 === (int) $current['is_preview']
			&& self::outline_has( $outline, (int) $current['id'] );

		$html  = $this->wrapper_open( $course_id, 'gg-courses-player--locked' );
		$html .= '<section class="gg-courses-player__main">';

		// The course's own description (already-trusted post content from the_content).
		if ( '' !== trim( $original_content ) ) {
			$html .= '<div class="gg-courses-course__description">' . $original_content . '</div>';
		}

		if ( $preview_open && null !== $current ) {
			$decoded = null !== $current['content_json'] ? $this->sanitizer->json( (string) $current['content_json'] ) : null;
			$html   .= '<article class="gg-courses-lesson gg-courses-lesson--preview">'
				. '<header class="gg-courses-lesson__header">'
				. '<p class="gg-courses-lesson__eyebrow">' . esc_html__( 'Free preview', 'gather-grove-courses' ) . '</p>'
				. '<h1 class="gg-courses-lesson__title">' . esc_html( (string) $current['title'] ) . '</h1></header>'
				. '<div class="gg-courses-lesson__content">' . $this->content->render_body(
					(string) $current['content_type'],
					is_array( $decoded ) ? $decoded : null,
					array(
						'lesson_id' => (int) $current['id'],
						'course_id' => $course_id,
					)
				) . '</div>'
				. $this->content->render_transcript( is_array( $decoded ) ? $decoded : null )
				. '</article>';
		}

		$html .= $this->render_enroll_cta( $course_id, $member_id );
		$html .= '</section>';
		$html .= '<aside class="gg-courses-player__sidebar">' . $this->render_locked_nav( $course_id, $outline ) . '</aside>';

		return $html . '</div>';
	}

	/**
	 * Enroll CTA shown in the locked view. The actual checkout wiring belongs to
	 * the Stripe-enrollment workstream; this exposes a filterable URL seam so that
	 * workstream (or a studio) supplies the destination without changing the view.
	 */
	private function render_enroll_cta( int $course_id, int $member_id ): string {
		// Application gate (workspace spec §5.2): until the viewer's application
		// is approved, the Apply state replaces the buy CTA. Null = normal CTA.
		// Open enrollment is the studio's explicit choice and bypasses the
		// application step (OpenEnrollment's docblock).
		/**
		 * Replaces the locked view's call to action when a gate has its own
		 * story to tell ('' = the usual one). Answered by the community-level
		 * gate in the full build.
		 *
		 * @param string $html      Markup ('' = none).
		 * @param int    $course_id The course.
		 * @param int    $member_id The viewing Member (0 = anonymous).
		 */
		$gate_html = (string) apply_filters( 'gather_grove/courses/locked_cta_html', '', $course_id, $member_id );
		if ( '' !== $gate_html ) {
			return wp_kses_post( $gate_html );
		}

		$application = OpenEnrollment::is_open( $course_id ) ? null : $this->applications->cta( $course_id, $member_id );
		if ( null !== $application ) {
			return $this->render_application_cta( $application );
		}

		/**
		 * The enroll / checkout URL for a locked course. Empty string hides the
		 * button (e.g. until the Stripe product workstream wires it).
		 *
		 * @param string $url       Checkout URL ('' = no button).
		 * @param int    $course_id The course (gg_course post ID).
		 * @param int    $member_id The viewing Member (0 = anonymous).
		 * @param string $surface   Who is asking (unreleased): a Buy / Enroll
		 *                          button that calls EnrollCtaSlot beside it
		 *                          ('player' | 'enroll_button' | 'catalog'),
		 *                          or 'link' for a bare URL with no slot (the
		 *                          dynamic tag, the approval email). Optional
		 *                          for answerers; '' from older callers.
		 */
		$url = (string) apply_filters( 'gather_grove/courses/enroll_url', '', $course_id, $member_id, EnrollCtaSlot::SURFACE_PLAYER );

		$notice = '<p class="gg-courses-locked__notice">' . esc_html( sprintf( /* translators: 1: the studio's word for a lesson, 2: its word for a course (both lowercase). */ __( 'Enroll to unlock every %1$s in this %2$s.', 'gather-grove-courses' ), Wording::lower( 'lesson' ), Wording::lower( 'course' ) ) ) . '</p>';
		if ( '' === $url ) {
			return '<div class="gg-courses-locked__cta">' . $notice . '</div>';
		}

		/**
		 * The locked view's Enroll button label.
		 *
		 * @param string $label     Button text.
		 * @param int    $course_id The course (gg_course post ID).
		 * @param int    $member_id The viewing Member (0 = anonymous).
		 */
		$label = (string) apply_filters( 'gather_grove/courses/enroll_label', __( 'Enroll now', 'gather-grove-courses' ), $course_id, $member_id );

		return '<div class="gg-courses-locked__cta">' . $notice
			. '<a class="gg-courses-button gg-courses-button--enroll" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>'
			. EnrollCtaSlot::render( $course_id, $member_id, $url, EnrollCtaSlot::SURFACE_PLAYER )
			. '</div>';
	}

	/**
	 * The application-gate flavors of the locked CTA: Apply (with a button when
	 * an application page is configured), the pending notice, and the
	 * Forms-absent 'block' fallback notice.
	 *
	 * @param array{state: string, apply_url: string} $application The gate's CTA view model.
	 */
	private function render_application_cta( array $application ): string {
		if ( 'pending' === $application['state'] ) {
			return '<div class="gg-courses-locked__cta gg-courses-locked__cta--application">'
				. '<p class="gg-courses-locked__notice">' . esc_html__( 'Application received — we\'ll email you once it has been reviewed.', 'gather-grove-courses' ) . '</p></div>';
		}

		if ( 'blocked' === $application['state'] ) {
			return '<div class="gg-courses-locked__cta gg-courses-locked__cta--application">'
				. '<p class="gg-courses-locked__notice">' . esc_html__( 'Enrollment is currently closed.', 'gather-grove-courses' ) . '</p></div>';
		}

		$html = '<div class="gg-courses-locked__cta gg-courses-locked__cta--application">'
			. '<p class="gg-courses-locked__notice">' . esc_html( sprintf( /* translators: %s: the studio's word for a course, lowercase. */ __( 'This %s requires an application before you can enroll.', 'gather-grove-courses' ), Wording::lower( 'course' ) ) ) . '</p>';
		if ( '' !== $application['apply_url'] ) {
			$html .= '<a class="gg-courses-button gg-courses-button--enroll" href="' . esc_url( $application['apply_url'] ) . '">' . esc_html__( 'Apply now', 'gather-grove-courses' ) . '</a>';
		}

		return $html . '</div>';
	}

	/**
	 * The locked outline: preview lessons are links; the rest show a lock glyph.
	 *
	 * @param list<array<string, mixed>> $outline
	 */
	private function render_locked_nav( int $course_id, array $outline ): string {
		$html = '<nav class="gg-courses-nav gg-courses-nav--locked" data-gg-course="' . esc_attr( (string) $course_id ) . '"'
			. ' aria-label="' . esc_attr__( 'Course lessons', 'gather-grove-courses' ) . '">';

		foreach ( $outline as $module ) {
			$html .= NavModule::open_tag( $module );
			$html .= '<ul class="gg-courses-nav__lessons">';

			foreach ( $module['lessons'] as $lesson ) {
				$is_preview = 1 === (int) $lesson['is_preview'];
				$html      .= '<li class="gg-courses-nav__lesson' . ( $is_preview ? ' is-preview' : ' is-locked' ) . '">';

				if ( $is_preview ) {
					$html .= '<a href="' . esc_url( $this->lesson_url( (string) $lesson['uuid'] ) ) . '">'
						. '<span class="gg-courses-nav__check" aria-hidden="true">▸</span>'
						. '<span class="gg-courses-nav__lesson-title">' . esc_html( (string) $lesson['title'] ) . '</span>'
						. '<span class="gg-courses-nav__tag">' . esc_html__( 'Preview', 'gather-grove-courses' ) . '</span></a>';
				} else {
					$html .= '<span class="gg-courses-nav__lesson-title">'
						. '<span class="gg-courses-nav__check" aria-hidden="true">🔒</span>'
						. esc_html( (string) $lesson['title'] ) . '</span>';
				}

				$html .= '</li>';
			}

			$html .= NavModule::close_tag();
		}

		return $html . '</nav>';
	}

	/**
	 * Build the player URL for a lesson on the current course permalink.
	 */
	private function lesson_url( string $lesson_uuid ): string {
		return $this->player_url( array( self::LESSON_QUERY_VAR => $lesson_uuid ) );
	}

	/**
	 * A URL back into this course's player with the given query args — the one
	 * builder every internal link (lesson nav, pager, the Lessons / Resources
	 * tabs) goes through.
	 *
	 * Author preview is carried purely in the query string
	 * ({@see \GatherGrove\Courses\Preview\PreviewAccess}), so a link built from
	 * the bare permalink silently drops an author out of preview onto the
	 * locked view on their first click. When the current request is a preview,
	 * its token and mode are re-attached here; for a member they are absent and
	 * nothing is added.
	 *
	 * @param array<string, string> $args Query args to set.
	 */
	private function player_url( array $args, int $course_id = 0 ): string {
		$base = $course_id > 0 ? get_permalink( $course_id ) : get_permalink();
		if ( ! is_string( $base ) || '' === $base ) {
			return '';
		}

		foreach ( array( 'gather_grove_courses_preview', 'gather_grove_courses_preview_mode' ) as $preview_arg ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only carry-through of the preview selector; PreviewAccess verifies the token itself.
			if ( isset( $_GET[ $preview_arg ] ) && is_string( $_GET[ $preview_arg ] ) ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- As above.
				$args[ $preview_arg ] = sanitize_text_field( wp_unslash( $_GET[ $preview_arg ] ) );
			}
		}

		return add_query_arg( $args, $base );
	}

	/**
	 * The content area for a locked lesson: title, a lock notice that explains why
	 * and (for dated drip) when it unlocks, and the pager. No body, transcript, or
	 * complete control — a locked lesson must not leak its content.
	 *
	 * @param array<string, mixed>       $lesson
	 * @param list<array<string, mixed>> $ordered
	 */
	private function render_locked_lesson( array $lesson, Availability $availability, array $ordered ): string {
		$html  = '<article class="gg-courses-lesson gg-courses-lesson--locked" data-lesson-id="' . esc_attr( (string) $lesson['id'] ) . '">';
		$html .= '<header class="gg-courses-lesson__header">'
			. '<h1 class="gg-courses-lesson__title">' . esc_html( (string) $lesson['title'] ) . '</h1></header>';
		$html .= '<div class="gg-courses-lesson__locked-notice">'
			. '<span class="gg-courses-lesson__lock" aria-hidden="true">🔒</span> '
			. esc_html( $this->lock_message( $availability ) )
			. '</div>';
		$html .= $this->render_pager( $lesson, $ordered );

		return $html . '</article>';
	}

	/**
	 * Human sentence for why a lesson is locked: its module is drafted, a module
	 * prerequisite, a dated drip release, or attendance-relative drip (no fixed
	 * date).
	 */
	private function lock_message( Availability $availability ): string {
		if ( 'unpublished' === $availability->reason ) {
			/* translators: %s: the studio's word for a lesson, lowercase. */
			return sprintf( __( 'This %s is not available yet.', 'gather-grove-courses' ), Wording::lower( 'lesson' ) );
		}

		if ( 'prereq' === $availability->reason ) {
			/* translators: 1: the studio's word for a lesson, 2: its word for a module (both lowercase). */
			return sprintf( __( 'This %1$s unlocks once you complete the earlier %2$s.', 'gather-grove-courses' ), Wording::lower( 'lesson' ), Wording::lower( 'module' ) );
		}

		if ( null !== $availability->unlocks_at ) {
			return sprintf(
				/* translators: 1: the studio's word for a lesson (lowercase), 2: the date it becomes available. */
				__( 'This %1$s unlocks on %2$s.', 'gather-grove-courses' ),
				Wording::lower( 'lesson' ),
				Dates::format_utc( $availability->unlocks_at )
			);
		}

		/* translators: %s: the studio's word for a lesson, lowercase. */
		return sprintf( __( 'This %s unlocks after you attend the live session.', 'gather-grove-courses' ), Wording::lower( 'lesson' ) );
	}

	/**
	 * Compact "Unlocks {date}" nav badge for a locked lesson — a date for dated
	 * drip, else a generic "Locked" tag (prereq / attendance-relative).
	 */
	private function unlock_badge( Availability $availability ): string {
		$label = null !== $availability->unlocks_at
			? sprintf(
				/* translators: %s: the date the lesson becomes available. */
				__( 'Unlocks %s', 'gather-grove-courses' ),
				Dates::format_utc( $availability->unlocks_at )
			)
			: __( 'Locked', 'gather-grove-courses' );

		return '<span class="gg-courses-nav__tag gg-courses-nav__tag--locked">' . esc_html( $label ) . '</span>';
	}


	/**
	 * A small "~N min" duration badge, or empty when no estimate is set.
	 *
	 * @param int|null $minutes
	 */
	private function duration_badge( ?int $minutes ): string {
		if ( null === $minutes || $minutes <= 0 ) {
			return '';
		}

		return '<span class="gg-courses-nav__duration">'
			. esc_html(
				sprintf(
					/* translators: %d: estimated lesson duration in minutes. */
					_n( '%d min', '%d min', $minutes, 'gather-grove-courses' ),
					$minutes
				)
			)
			. '</span>';
	}
}
