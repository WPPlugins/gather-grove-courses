<?php
/**
 * The Classroom section Courses contributes to the member-facing shell.
 *
 * @package GatherGrove\Courses\Library
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Library;

use GatherGrove\Core\Settings\SettingsManager;

/**
 * Courses' tab in the suite's member-facing shell — *Community · Classroom ·
 * Calendar · Members*, the A.1 structure the Skool teardown named and the
 *
 * **A hook subscription only — no coupling to core's or Communities' code.**
 * The filter name is a string; nothing here requires the class that defines
 * it, so Courses does not need a re-vendored core to participate and stays
 * inert on a site with no shell. Same posture as {@see LibraryController}'s
 * subscription to Booking's dashboard-tab filter, and the same reason: the
 * seam is the contract, not the implementation.
 *
 * The contract (core `Portal\Shell\Contract`, documented in
 * `portal-shell-contract.md`): a section is
 * `{ id, label, url, icon, active, badge_count }` and carries **no plugin's
 * own types** — never a course, never an enrollment. That rule is what lets
 * three plugins share one shell.
 */
final class ClassroomSection {

	/**
	 * Core's member-facing section filter. Declared as a literal rather than
	 * imported so this file has no load-order or version dependency on core.
	 */
	public const SECTIONS_FILTER = 'gather_grove/portal/sections';

	/**
	 * The surface Classroom belongs on — core's `Contract::SURFACE_BAR`,
	 * declared as a literal for the same reason the filter name is.
	 *
	 * 🔑 **Checking this is what moves Classroom out of the rooms dropdown.**
	 * Courses 1.11.0 registered unconditionally, and the shell had exactly one
	 * navigational surface at the time — the rooms switcher — so Classroom
	 * landed inside a rooms menu. That was never a Courses bug or a switcher
	 * bug; it was two navigation tiers sharing one list (shell spec §2.7).
	 * Suite sections answer "which part of the studio am I in?", rooms answer
	 * "which room am I in?", and a section that skips this check volunteers
	 * itself for every surface the shell ever grows.
	 */
	public const SURFACE_BAR = 'bar';

	public const SECTION_ID = 'classroom';

	/** Option-name prefix shared with {@see \GatherGrove\Courses\Admin\SettingsPage}. */
	private const PREFIX = 'gather_grove_courses';

	/** Dot-notation key of the page the Classroom tab points at. */
	public const KEY_CLASSROOM_URL = 'general.classroom_page_url';

	public function register_hooks(): void {
		add_filter( self::SECTIONS_FILTER, array( $this, 'add_section' ), 10, 2 );
	}

	/**
	 * Append the Classroom section.
	 *
	 * **Absent until the studio has somewhere to send people.** The section
	 * renders only when `classroom_page_url` is set, because a tab is a
	 * promise: a Classroom tab that lands on a 404 — or on an empty page a
	 * studio has not built yet — is worse than no tab, and a studio using
	 * Communities without Courses content must not grow a dead one. The
	 * setting is the studio saying "yes, this exists."
	 *
	 * Logged-out viewers get nothing: the classroom is where *your* courses
	 * are, and the shell's other sections are viewer-scoped too.
	 *
	 * @param list<array<string, mixed>> $sections The resolved sections.
	 * @param array<string, mixed>       $context  Surface, viewer, host state.
	 * @return list<array<string, mixed>>
	 */
	public function add_section( $sections, $context = array() ): array {
		$sections = is_array( $sections ) ? array_values( $sections ) : array();

		if ( self::SURFACE_BAR !== ( $context['surface'] ?? '' ) ) {
			return $sections;
		}

		if ( (int) ( $context['viewer_id'] ?? 0 ) <= 0 ) {
			return $sections;
		}

		$url = self::classroom_url();
		if ( '' === $url ) {
			return $sections;
		}

		foreach ( $sections as $existing ) {
			if ( is_array( $existing ) && self::SECTION_ID === ( $existing['id'] ?? '' ) ) {
				return $sections;
			}
		}

		$sections[] = array(
			'id'     => self::SECTION_ID,
			'label'  => __( 'Classroom', 'gather-grove-courses' ),
			'url'    => $url,
			'icon'   => '',
			'active' => self::is_current( $url ),
		);

		return $sections;
	}

	/**
	 * The configured classroom page, or '' when the studio has not named one.
	 */
	public static function classroom_url(): string {
		if ( ! class_exists( SettingsManager::class ) ) {
			return '';
		}

		return trim( (string) SettingsManager::for( self::PREFIX )->get( self::KEY_CLASSROOM_URL, '' ) );
	}

	/**
	 * Whether the viewer is looking at the classroom right now.
	 *
	 * Compared on path alone: the stored setting and the live request can
	 * legitimately differ on scheme, host casing or a trailing slash (a
	 * studio pasting an http:// URL onto an https:// site is the common
	 * one), and a highlight that silently never lights is the kind of thing
	 * nobody reports and everybody feels.
	 */
	private static function is_current( string $url ): bool {
		$here = isset( $_SERVER['REQUEST_URI'] )
			? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) )
			: '';
		if ( '' === $here ) {
			return false;
		}

		$target = (string) wp_parse_url( $url, PHP_URL_PATH );
		$actual = (string) wp_parse_url( $here, PHP_URL_PATH );

		return '' !== $target && untrailingslashit( $target ) === untrailingslashit( $actual );
	}
}
