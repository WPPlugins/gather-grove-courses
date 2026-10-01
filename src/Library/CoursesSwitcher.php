<?php
/**
 * The Courses switcher Courses contributes to the shell's contextual slot.
 *
 * @package GatherGrove\Courses\Library
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Library;

use GatherGrove\Courses\PostTypes\CoursePostType;
use GatherGrove\Courses\Support\MemberContext;
use GatherGrove\Courses\Support\Wording;

/**
 * Fills the shell's **one contextual control** while the viewer is inside the
 * Classroom — *which container am I inside?* (core `Portal\Shell\Switcher`,
 * slice R3 of `two-renderings-one-declaration.md`).
 *
 * ## 🔑 The exact structural mirror of Communities' Rooms
 *
 * The dock has three fixed slots and one contextual one, and the contextual one
 * always asks the same question — which is what makes it learnable. Inside
 * Community it offers rooms; inside the Classroom it offers **your courses**.
 * The question never moves; only the answerer does.
 *
 * That is why this registers on `switcher` **scoped to the `classroom`
 * section**, and not on the rooms surface. Registering here for somebody else's
 * section — or registering a suite section into a switcher at all — rebuilds
 * precisely the defect N1 was built to fix, when Classroom landed inside a
 * rooms dropdown because the switcher was the only navigational surface the
 * shell had.
 *
 * ## ⚠ A switcher, never a filter
 *
 * Each row moves the member **into a different container** — a course is a
 * `ggrove_course` post with its own URL, so switching is navigation, not
 * narrowing. A control that narrowed the library in place would belong on the
 * page, not in the dock.
 *
 * **A hook subscription only — no coupling to core's or Communities' code.**
 * The filter and surface names are literals, so this file has no load-order or
 * version dependency on core and stays inert on a site with no shell. Same
 * posture as {@see ClassroomSection}, and the same reason: the seam is the
 * contract, not the implementation.
 */
final class CoursesSwitcher {

	/**
	 * Core's member-facing section filter. A literal for the same reason
	 * {@see ClassroomSection::SECTIONS_FILTER} is one.
	 */
	public const SECTIONS_FILTER = 'gather_grove/portal/sections';

	/** Core's `Contract::SURFACE_SWITCHER` — the shared contextual slot. */
	public const SURFACE_SWITCHER = 'switcher';

	/** Core's `Contract::CONTEXT_SECTION` — which section the viewer is inside. */
	public const CONTEXT_SECTION = 'section';

	/** Core's `Contract::FILTER_SWITCHER_CHROME` — what the slot calls itself. */
	public const CHROME_FILTER = 'gather_grove/portal/switcher_chrome';

	/**
	 * The section this answers for. Deliberately the same id
	 * {@see ClassroomSection::SECTION_ID} registers on the bar: one place, one
	 * name, whichever tier is asking.
	 */
	public const FOR_SECTION = ClassroomSection::SECTION_ID;

	/** Row id prefix, so a course can never collide with another answerer's row. */
	public const ROW_PREFIX = 'course-';

	public function __construct(
		private readonly LibraryService $library,
		private readonly MemberContext $member_context
	) {}

	public function register_hooks(): void {
		add_filter( self::SECTIONS_FILTER, array( $this, 'add_rows' ), 10, 2 );
		add_filter( self::CHROME_FILTER, array( self::class, 'chrome' ), 10, 2 );
	}

	/**
	 * What the slot calls itself inside the Classroom.
	 *
	 * 🔑 **Core cannot know the word "Courses".** It derives a default from the
	 * section, which would read *"Classroom"* — the name of the place rather
	 * than of the things inside it. The plural of a container is its owner's to
	 * name, and this is where Courses names it.
	 *
	 * `browse_url` is left alone deliberately: core already defaults it to the
	 * Classroom page, which is exactly where "browse all" should go.
	 *
	 * @param mixed $chrome  The derived defaults.
	 * @param mixed $section The active section id.
	 * @return mixed
	 */
	public static function chrome( $chrome, $section = '' ) {
		if ( ! is_array( $chrome ) || self::FOR_SECTION !== $section ) {
			return $chrome;
		}

		$chrome['label'] = Wording::plural( 'course' );
		$chrome['empty'] = LibraryView::not_enrolled_text();
		/* translators: %s: the studio's word for courses, lowercase plural. */
		$chrome['filter'] = sprintf( __( 'Filter %s…', 'gather-grove-courses' ), Wording::lower( 'course', true ) );
		/* translators: %s: the studio's word for courses, lowercase plural. */
		$chrome['browse_label'] = sprintf( __( 'Browse all %s →', 'gather-grove-courses' ), Wording::lower( 'course', true ) );

		return $chrome;
	}

	/**
	 * Append the viewer's courses when the slot is asking for the Classroom.
	 *
	 * **Absent, never dead.** A member enrolled in nothing contributes no rows,
	 * so the slot renders nothing at all rather than an empty dropdown — the
	 * same rule that keeps the Classroom tab itself away until the studio has
	 * named a page.
	 *
	 * @param list<array<string, mixed>> $sections The accumulating rows.
	 * @param array<string, mixed>       $context  Surface, section, viewer, role.
	 * @return list<array<string, mixed>>
	 */
	public function add_rows( $sections, $context = array() ): array {
		$sections = is_array( $sections ) ? array_values( $sections ) : array();

		if ( ! self::answers_for( is_array( $context ) ? $context : array() ) ) {
			return $sections;
		}

		$member_id = $this->member_context->current_member_id();
		if ( $member_id <= 0 ) {
			return $sections;
		}

		return array_merge(
			$sections,
			self::rows_from_cards( $this->library->courses_for_member( $member_id ), self::current_course_id() )
		);
	}

	/**
	 * Is this slot asking us?
	 *
	 * Both halves are required and neither is optional politeness: a
	 * registrant that skips the surface check volunteers itself for every
	 * surface the shell ever grows, and one that skips the section check
	 * answers *somebody else's* question — which would put courses in the
	 * Community slot, the tier conflation from the other direction.
	 *
	 * @param array<string, mixed> $context
	 */
	public static function answers_for( array $context ): bool {
		return self::SURFACE_SWITCHER === ( $context['surface'] ?? '' )
			&& self::FOR_SECTION === ( $context[ self::CONTEXT_SECTION ] ?? '' );
	}

	/**
	 * Map library cards onto the shell's plain section shape.
	 *
	 * Pure, and separated from {@see self::add_rows()} for that reason: the
	 * mapping is where every decision lives, while the method above is wiring.
	 *
	 * @param list<array<string, mixed>> $cards Rows from {@see LibraryService::courses_for_member()}.
	 * @param int                        $here  The course being viewed, or 0.
	 * @return list<array<string, mixed>>
	 */
	public static function rows_from_cards( array $cards, int $here = 0 ): array {
		$rows = array();

		foreach ( $cards as $card ) {
			if ( ! is_array( $card ) ) {
				continue;
			}

			$course_id = (int) ( $card['course_id'] ?? 0 );
			$permalink = (string) ( $card['permalink'] ?? '' );
			$title     = (string) ( $card['title'] ?? '' );

			// A row missing any of these is dropped rather than half-rendered
			// — core drops it anyway, and dropping it here means the reason is
			// visible at the place that knows what a course is.
			if ( $course_id <= 0 || '' === $permalink || '' === $title ) {
				continue;
			}

			$rows[] = array(
				'id'          => self::ROW_PREFIX . $course_id,
				'label'       => $title,
				// 🔑 The COURSE, not the resume deep link. A switcher moves you
				// between containers; `continue_url` points at a lesson inside
				// one, and it is empty for a course nobody has started — so it
				// is the right target for a Continue button and the wrong one
				// for a switcher.
				'url'         => $permalink,
				'icon'        => '',
				// "You're here" — the row for the course being read right now.
				'active'      => $here > 0 && $here === $course_id,
				// Progress rides along as the badge a renderer may draw. Zero
				// renders no decoration at all, which is right for a course
				// nobody has started.
				'badge_count' => max( 0, min( 100, (int) ( $card['percent'] ?? 0 ) ) ),
			);
		}

		return $rows;
	}

	/**
	 * The course the viewer is looking at, or 0.
	 *
	 * Lessons are blocks within the course post rather than a post type of
	 * their own, so "inside a course" is exactly `is_singular( ggrove_course )`
	 * — no parent walk, and no path comparison to go stale.
	 */
	private static function current_course_id(): int {
		if ( ! function_exists( 'is_singular' ) || ! is_singular( CoursePostType::POST_TYPE ) ) {
			return 0;
		}

		return (int) get_the_ID();
	}
}
