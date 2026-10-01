<?php
/**
 * Portal Shell — the contextual slot.
 *
 * @package GatherGrove\Core\Portal\Shell
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Portal\Shell;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves the shell's **one contextual control**: *which container am I
 * inside?*
 *
 * Slice **R3** of `two-renderings-one-declaration.md`.
 *
 * ## 🔑 One slot, one question, many answerers
 *
 * The dock is `[Home] · [Context] · [Messages] · [Bell]` plus `(Search)`. Three
 * slots never change; **exactly one is contextual**, and it always asks the
 * same thing. What changes is who answers it:
 *
 * | inside | the slot offers |
 * |---|---|
 * | Community | its rooms |
 * | Classroom | your courses |
 *
 * That the *question* never moves is what makes the slot learnable rather than
 * a surprise per screen. So this is **one surface keyed on the section**
 * ({@see Contract::SURFACE_SWITCHER} + {@see Contract::CONTEXT_SECTION}), not a
 * surface per switcher — a surface each would double every registration and
 * re-create the tier conflation the shell exists to remove, which is the same
 * call §7.1 made for roles and §9.3 made for tabs.
 *
 * ## ⚠ A switcher, never a filter
 *
 * A switcher moves you **between containers**. It never narrows a list. The
 * distinction is not stylistic: a filter in this slot breaks the one-question
 * rule, and the place for one is the page it filters.
 *
 * 🚨 This is the test *Locations* failed. A studio has exactly one Schedule page
 * (`general.schedule_page_url` is a single setting), so there is nothing to
 * switch between — location on the schedule is a filter control on the widget,
 * and a Locations slot would have named a container nothing creates. See the
 * spec §4.2.1 before proposing a third answerer.
 *
 * ## 🔑 Why this needed the boundary first
 *
 * *"Which container am I inside?"* is unanswerable without *"which section am I
 * on?"*, and until {@see MemberSurface} nothing in the suite could answer that
 * across plugins. Communities could only ever answer for Communities.
 *
 * **It resolves nothing itself**, like everything else here: it asks who is
 * inside, then asks the registry. No repository, no post type, no query.
 */
final class Switcher {

	/**
	 * Static resolver — never instantiated.
	 */
	private function __construct() {
	}

	/**
	 * The contextual slot's rows for this request, or `[]`.
	 *
	 * **Absent, never dead** (contract §7.1). Off a member surface, on a
	 * section whose owner registers no switcher, or for a logged-out viewer,
	 * this is empty and the caller renders *nothing* — not a disabled control,
	 * not an empty dropdown. A studio with one location getting a three-slot
	 * dock is the honest rendering.
	 *
	 * @return list<array{id: string, label: string, url: string, icon: string, active: bool, badge_count: int}>
	 */
	public static function for_current_section(): array {
		$section = self::current_section();

		if ( '' === $section ) {
			return [];
		}

		return Sections::for_current_viewer(
			Contract::SURFACE_SWITCHER,
			[ Contract::CONTEXT_SECTION => $section ]
		);
	}

	/**
	 * The slot's own wording for this request, or `[]` off a member surface.
	 *
	 * 🔑 **The rows are not enough to render the control.** It says *Rooms*
	 * inside Community and *Courses* inside the Classroom, and core cannot know
	 * either word — the plural of somebody else's container is theirs to name.
	 * So the owner answers {@see Contract::FILTER_SWITCHER_CHROME}, and every
	 * default here is derived from the active section:
	 *
	 * | key | default |
	 * |---|---|
	 * | `label` | the section's own label |
	 * | `empty` | a neutral "nothing here yet" |
	 * | `filter` | the placeholder for the filter box a long list grows |
	 * | `browse_url` | the section's own url — where "browse all" goes |
	 * | `browse_label` | a neutral "browse all" |
	 *
	 * ⚠ **A section that never answers still renders.** It gets its own label
	 * ("Classroom") rather than a blank control — worse wording than the owner
	 * would have chosen, and never a broken affordance.
	 *
	 * @return array{label: string, empty: string, filter: string, browse_url: string, browse_label: string}|array{}
	 */
	public static function chrome_for_current_section(): array {
		$section = MemberSurface::current();

		if ( null === $section ) {
			return [];
		}

		$defaults = [
			'label'        => (string) $section['label'],
			'empty'        => __( 'Nothing here yet.', 'gather-grove-core' ),
			'filter'       => __( 'Filter…', 'gather-grove-core' ),
			'browse_url'   => (string) $section['url'],
			'browse_label' => __( 'Browse all →', 'gather-grove-core' ),
		];

		/**
		 * The contextual slot's wording, for whoever owns the current section.
		 *
		 * @param array<string, string> $chrome  The derived defaults.
		 * @param string                $section The active section id.
		 */
		$chrome = apply_filters( Contract::FILTER_SWITCHER_CHROME, $defaults, (string) $section['id'] );

		return self::normalize_chrome( is_array( $chrome ) ? $chrome : [], $defaults );
	}

	/**
	 * Coerce a filtered chrome array back into the shape a renderer can trust.
	 *
	 * 🔑 **Unknown keys are dropped and empty answers fall back.** A filter that
	 * returns junk, or blanks the label trying to hide the control, must not
	 * produce an unlabelled dropdown — the way to have no switcher is to
	 * register no rows, not to erase its name.
	 *
	 * @param array<string, mixed>  $chrome
	 * @param array<string, string> $defaults
	 * @return array{label: string, empty: string, filter: string, browse_url: string, browse_label: string}
	 */
	private static function normalize_chrome( array $chrome, array $defaults ): array {
		$out = [];

		foreach ( $defaults as $key => $default ) {
			$value       = isset( $chrome[ $key ] ) ? trim( (string) $chrome[ $key ] ) : '';
			$out[ $key ] = '' === $value ? $default : $value;
		}

		return $out;
	}

	/**
	 * The section id the viewer is inside, or `''`.
	 *
	 * Thin on purpose, and public because a host rendering the slot usually
	 * wants to label it (*"Rooms"* vs *"Courses"*) without resolving the rows
	 * twice.
	 */
	public static function current_section(): string {
		$section = MemberSurface::current();

		return null === $section ? '' : (string) $section['id'];
	}
}
