<?php
/**
 * Resolves a Member's course library + per-course progress.
 *
 * @package GatherGrove\Courses\Library
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Library;

use GatherGrove\Courses\Enrollment\AccessPolicy;
use GatherGrove\Courses\Enrollment\EnrollmentRepository;
use GatherGrove\Courses\Enrollment\TeachingAccess;
use GatherGrove\Courses\Gating\LessonGate;
use GatherGrove\Courses\Lessons\LessonRepository;
use GatherGrove\Courses\PostTypes\CoursePostType;
use GatherGrove\Courses\Progress\ProgressRepository;
use GatherGrove\Courses\Progress\StepProgress;

/**
 * The data layer behind the "My Courses" library (courses-spec §4.1 "Member
 * library page"). Resolves which courses a Member can see and assembles a
 * progress + deep-link view-model card per course.
 *
 * **Access resolution mirrors the player's** (AccessPolicy / Appendix A.3):
 *   - Explicit enrollments → `EnrollmentRepository::active_course_ids()`.
 *   - All-access `library_full` tier → the whole published library, with **no
 *     per-course enrollment rows** (resolved through the
 *     `member_has_library_access` filter, same seam the player reads).
 *
 *   - Courses the Member **teaches** (instructor of record —
 *     {@see TeachingAccess}) → appended after those, once each, with
 *     `teaches` set on the card. Also no enrollment row. A course the Member
 *     is enrolled in AND teaches appears once, as a learner card that also
 *     carries `teaches`; `is_learner` is false only for a teaching-only card,
 *     which is how the view knows not to draw progress for it.
 *
 * Each card's "Continue" target is the next-incomplete lesson — the same
 * "Today's practice" rule the player defaults to (Appendix A.1) — so the library
 * and the player agree on where a Member resumes.
 *
 * Each card also names the next lesson (`next_lesson`: its number in the
 * course, title and module) and, for a member in a calendar cohort, where
 * the class is on the schedule (`class_lesson`, from
 * {@see LessonGate::class_lesson_id()}) — the library's Continue strip and
 * the Next-Lesson Hero read both. No streaks: a studio's members practise
 * on their own rhythm, and a broken streak reads as a scolding.
 *
 * Progress is computed per course (a count read each) — fine for the alpha's
 * course counts; the §8.3 transient cache layers on later without shape change.
 */
final class LibraryService {

	public function __construct(
		private readonly EnrollmentRepository $enrollments,
		private readonly LessonRepository $lessons,
		private readonly ProgressRepository $progress,
		private readonly ?TeachingAccess $teaching = null,
		private readonly ?StepProgress $steps = null,
		private readonly ?LessonGate $gate = null
	) {}

	/**
	 * The Member's library as ordered course cards (enrolled first, by recency;
	 * then any all-access courses not already enrolled). Empty for member_id <= 0.
	 *
	 * @return list<array{course_id:int, title:string, permalink:string, total:int, completed:int, percent:int, is_complete:bool, continue_url:string, next_lesson:?array{number:int, title:string, module:string}, class_lesson:?array{number:int, title:string, module:string}, teaches:bool, is_learner:bool}>
	 */
	public function courses_for_member( int $member_id ): array {
		if ( $member_id <= 0 ) {
			return array();
		}

		// 🚨 **Every course card cost six queries.** `get_post()`, a lesson
		// count, a completed count, an outline (two queries) and a completed
		// map — none batched. A member enrolled in twelve courses paid ~72
		// queries to draw one grid, and an all-access member ~241 for a
		// forty-course catalog, because `all_published_course_ids()` asks for
		// `fields => 'ids'` and so does not prime the post cache. Three mounts
		// ask this independently — `LibraryView::render_grid()`,
		// `CoursesSwitcher::add_rows()` (which fires on EVERY page inside the
		// Classroom section, just to fill a dock dropdown) and
		// `NextLessonHeroWidget` — so a page carrying all three tripled it.
		//
		// ⚠ Batched, deliberately NOT memoized across calls. A per-request memo
		// would collapse those three calls into one, but this service is a
		// container singleton with no invalidation: a lesson completed earlier
		// in the same request would render stale cards afterwards. Batching is
		// the part that is unconditionally correct, and it is most of the win —
		// twelve courses go from ~72 queries to five, three mounts from ~216 to
		// fifteen. The memo needs an invalidation story and belongs with one.
		$learning   = $this->ordered_course_ids( $member_id );
		$taught     = null !== $this->teaching ? $this->teaching->taught_course_ids( $member_id ) : array();
		$course_ids = array_values( array_unique( array_merge( $learning, $taught ) ) );
		if ( array() === $course_ids ) {
			return array();
		}
		$is_learner = array_flip( $learning );
		$teaches    = array_flip( $taught );

		// One read each, for the whole page, instead of one per card.
		//
		// ⚠ `_prime_post_caches()` matters most for the all-access tier:
		// `all_published_course_ids()` asks for `fields => 'ids'`, which
		// deliberately does NOT prime the post cache, so the `get_post()` in
		// build_card() was a real query per course rather than a cache hit.
		_prime_post_caches( $course_ids, false, false );

		// Each card reads its course's step check-off setting (post meta);
		// one read for every card, not one per card.
		if ( null !== $this->steps ) {
			update_postmeta_cache( $course_ids );
		}

		$totals    = $this->lessons->published_lesson_counts( $course_ids );
		$outlines  = $this->lessons->course_outlines( $course_ids );
		$completed = $this->progress->completed_lesson_maps( $member_id, $course_ids );

		// Only a cohort enrollment can have a class to keep pace with; one read
		// finds them, and only those courses ask the gate.
		$in_cohort = null !== $this->gate
			? array_flip( array_intersect( $this->enrollments->cohort_course_ids( $member_id ), $learning ) )
			: array();

		$cards = array();
		foreach ( $course_ids as $course_id ) {
			$card = $this->build_card(
				$course_id,
				$totals[ $course_id ] ?? 0,
				$outlines[ $course_id ] ?? array(),
				$completed[ $course_id ] ?? array(),
				$member_id
			);

			if ( null !== $card ) {
				$card['teaches']      = isset( $teaches[ $course_id ] );
				$card['is_learner']   = isset( $is_learner[ $course_id ] );
				$card['class_lesson'] = isset( $in_cohort[ $course_id ] ) && null !== $this->gate
					? self::lesson_ref( $outlines[ $course_id ] ?? array(), (int) $this->gate->class_lesson_id( $member_id, $course_id ) )
					: null;
				$cards[]              = $card;
			}
		}

		return $cards;
	}

	/**
	 * The cards for courses the member is TAKING — every card except a
	 * teaching-only one. For surfaces that answer a learner's question ("your
	 * next lesson"), which a course they only teach has no answer to. Pure.
	 *
	 * @param list<array<string, mixed>> $cards From {@see self::courses_for_member()}.
	 * @return list<array<string, mixed>>
	 */
	public static function learning_cards( array $cards ): array {
		return array_values(
			array_filter(
				$cards,
				static fn ( $card ): bool => is_array( $card ) && ( empty( $card['teaches'] ) || ! empty( $card['is_learner'] ) )
			)
		);
	}

	/**
	 * Enrolled course IDs (recency order) followed by the all-access library when
	 * the Member holds `library_full`. Deduplication happens in the caller.
	 *
	 * @return list<int>
	 */
	private function ordered_course_ids( int $member_id ): array {
		$ids = $this->enrollments->active_course_ids( $member_id );

		/**
		 * Same all-access seam the player's AccessPolicy reads (Appendix A.3). When
		 * true, the whole published library is part of this Member's courses with
		 * no enrollment rows.
		 *
		 * @param bool $has_library_access Whether the Member holds all-access.
		 * @param int  $member_id          The Member (wp_gg_members.id).
		 */
		if ( (bool) apply_filters( AccessPolicy::LIBRARY_ACCESS_FILTER, false, $member_id ) ) {
			$ids = array_merge( $ids, $this->all_published_course_ids() );
		}

		return $ids;
	}

	/**
	 * Every published course (gg_course) ID. Used only for the all-access tier.
	 *
	 * @return list<int>
	 */
	private function all_published_course_ids(): array {
		$ids = get_posts(
			array(
				'post_type'              => CoursePostType::POST_TYPE,
				'post_status'            => 'publish',
				'fields'                 => 'ids',
				'numberposts'            => -1,
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);

		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * Build one course card, or null when the course is missing / not published.
	 *
	 * @return array{course_id:int, title:string, permalink:string, total:int, completed:int, percent:int, is_complete:bool, continue_url:string}|null
	 */
	private function build_card( int $course_id, int $total, array $outline, array $completed_map, int $member_id = 0 ): ?array {
		$post = get_post( $course_id );
		if ( null === $post || CoursePostType::POST_TYPE !== $post->post_type || 'publish' !== $post->post_status ) {
			return null;
		}

		// 🔑 `count( $completed_map )` rather than a `completed_count()` query:
		// the map is the same rows, already read for the continue link.
		$completed = count( $completed_map );
		// Step check-offs add partial credit; a course without them is the
		// plain completed-of-total, and asks nothing more of the database.
		$percent   = null !== $this->steps
			? $this->steps->percent( $member_id, $course_id, $completed_map, $total )
			: ProgressRepository::percent( $completed, $total );
		$permalink = (string) get_permalink( $course_id );

		$next = self::select_next_uuid( $outline, $completed_map );

		return array(
			'course_id'    => $course_id,
			'title'        => (string) get_the_title( $course_id ),
			'permalink'    => $permalink,
			'total'        => $total,
			'completed'    => $completed,
			'percent'      => $percent,
			'is_complete'  => $total > 0 && $completed >= $total,
			'continue_url' => $this->continue_url( $outline, $completed_map, $permalink ),
			'next_lesson'  => '' === $next ? null : self::lesson_ref_by_uuid( $outline, $next ),
		);
	}

	/**
	 * A lesson as the Continue strip names it: its number in the course (1 =
	 * the first published lesson, counted across modules in outline order),
	 * title and module. Null when the id is not in the outline (or is 0).
	 * Pure.
	 *
	 * @param list<array{title?:string, lessons:list<array{id:int, uuid:string, title?:string}>}> $outline
	 * @return array{number:int, title:string, module:string}|null
	 */
	public static function lesson_ref( array $outline, int $lesson_id ): ?array {
		if ( $lesson_id <= 0 ) {
			return null;
		}

		return self::find_lesson( $outline, static fn ( array $lesson ): bool => (int) $lesson['id'] === $lesson_id );
	}

	/**
	 * {@see self::lesson_ref()} by uuid. Pure.
	 *
	 * @param list<array{title?:string, lessons:list<array{id:int, uuid:string, title?:string}>}> $outline
	 * @return array{number:int, title:string, module:string}|null
	 */
	public static function lesson_ref_by_uuid( array $outline, string $uuid ): ?array {
		return self::find_lesson( $outline, static fn ( array $lesson ): bool => (string) $lesson['uuid'] === $uuid );
	}

	/**
	 * @param list<array{title?:string, lessons:list<array<string, mixed>>}> $outline
	 * @param callable(array<string, mixed>): bool                           $is_it
	 * @return array{number:int, title:string, module:string}|null
	 */
	private static function find_lesson( array $outline, callable $is_it ): ?array {
		$number = 0;
		foreach ( $outline as $module ) {
			foreach ( $module['lessons'] as $lesson ) {
				++$number;
				if ( $is_it( $lesson ) ) {
					return array(
						'number' => $number,
						'title'  => (string) ( $lesson['title'] ?? '' ),
						'module' => (string) ( $module['title'] ?? '' ),
					);
				}
			}
		}

		return null;
	}

	/**
	 * The "Continue" / "Today's practice" deep link: the course permalink with the
	 * next-incomplete lesson selected (`?gather_grove_courses_lesson=<uuid>`), matching the player's
	 * default-lesson rule. Falls back to the plain permalink when the course has no
	 * lessons.
	 */
	private function continue_url( array $outline, array $completed_map, string $permalink ): string {
		$uuid = self::select_next_uuid( $outline, $completed_map );
		if ( '' === $uuid || '' === $permalink ) {
			return $permalink;
		}

		return add_query_arg( 'gather_grove_courses_lesson', $uuid, $permalink );
	}

	/**
	 * The pure "Today's practice" selection rule: the UUID of the first
	 * not-yet-completed lesson in outline order, else the first lesson, else ''.
	 * Static + side-effect-free so it is unit-testable without WordPress.
	 *
	 * @param list<array{lessons:list<array{id:int, uuid:string}>}> $outline   Module→lesson outline.
	 * @param array<int, true>                                      $completed Completed lesson id set.
	 */
	public static function select_next_uuid( array $outline, array $completed ): string {
		$first = '';

		foreach ( $outline as $module ) {
			foreach ( $module['lessons'] as $lesson ) {
				if ( '' === $first ) {
					$first = (string) $lesson['uuid'];
				}
				if ( ! isset( $completed[ (int) $lesson['id'] ] ) ) {
					return (string) $lesson['uuid'];
				}
			}
		}

		return $first;
	}
}
