<?php
/**
 * Portal Shell — the section registry.
 *
 * @package GatherGrove\Core\Portal\Shell
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Portal\Shell;

defined( 'ABSPATH' ) || exit;

/**
 * Collects and normalizes the member-facing shell's sections.
 *
 * The host plugin resolves its OWN sections (its rooms, its courses) into the
 * plain shape and hands them here; this class runs the filter, validates
 * every row — its own included — and returns a list the renderer can trust.
 *
 * **It resolves nothing itself.** No repository, no post type, no query. That
 * is not an oversight: the moment the shell can look something up, it grows a
 * dependency on whoever owns that thing, and the suite is back to one shell
 * per plugin. Handing it data is the whole contract.
 *
 * Promoted from `Communities\Frontend\ShellSections` (Communities 1.4.0–1.12.0),
 * which built it movable on purpose. The filter name is unchanged, so every
 * existing caller kept working across the move.
 */
final class Sections {

	/**
	 * Per-request memo for {@see self::for_current_viewer()}, keyed by surface.
	 *
	 * Resolution runs every sibling's filter and every settings read behind
	 * them, and the callers that need it ask repeatedly within one request —
	 * `wp_setup_nav_menu_item` fires once per menu item, and a shell that both
	 * asks the boundary question and renders a bar asks twice over.
	 *
	 * ⚠ The memo is keyed by surface, **not by viewer**: it assumes one viewer
	 * per request, which is what a web request is. Anything that changes who is
	 * looking mid-request calls {@see self::flush()} — that is what it is for.
	 *
	 * @var array<string, list<array<string, mixed>>>
	 */
	private static array $for_viewer = [];

	/**
	 * Resolve the section list for a viewer.
	 *
	 * @param list<array<string, mixed>> $own     The host's own sections, already
	 *                                            in the plain shape.
	 * @param array<string, mixed>       $context Passed to the filter verbatim.
	 *                                            Conventionally carries `surface`,
	 *                                            `viewer_id` and whatever the host
	 *                                            uses to decide `active`.
	 * @return list<array{id: string, label: string, url: string, icon: string, active: bool, badge_count: int}>
	 */
	public static function resolve( array $own, array $context = [] ): array {
		/**
		 * The member-facing shell's section list.
		 *
		 * Siblings and themes may append their own sections; each must be
		 * the plain shape. Rows missing id/label/url are dropped rather than
		 * rendered broken.
		 *
		 * @param list<array<string, mixed>> $sections The resolved sections.
		 * @param array<string, mixed>       $context  Surface, viewer, and host state.
		 */
		$sections = apply_filters( Contract::FILTER_SECTIONS, $own, $context );

		return self::normalize( is_array( $sections ) ? $sections : [] );
	}

	/**
	 * Resolve the section list for one named surface.
	 *
	 * Prefer this over {@see self::resolve()}: it stamps `surface` into the
	 * context itself, so the key is always present and always spelled the way
	 * the constants spell it.
	 *
	 * 🔑 **That guarantee is the point.** Consumers are required to check
	 * `$context['surface']` (contract §7) — so a host that forgets to pass it,
	 * or passes `'Bar'`, does not get a loud error. It gets every
	 * surface-checking section silently declining to render, which reads as
	 * "the sibling plugin is broken" rather than "the host dropped a key".
	 *
	 * @param string                     $surface One of {@see Contract::VALID_SURFACES}.
	 * @param list<array<string, mixed>> $own     The host's own sections, already
	 *                                            in the plain shape.
	 * @param array<string, mixed>       $context Merged under the stamped surface.
	 * @return list<array{id: string, label: string, url: string, icon: string, active: bool, badge_count: int}>
	 */
	public static function for_surface( string $surface, array $own, array $context = [] ): array {
		$context['surface'] = $surface;
		$context['role']    = self::role( (string) ( $context['role'] ?? '' ) );

		return self::resolve( $own, $context );
	}

	/**
	 * Resolve one surface for **whoever is looking right now**.
	 *
	 * The other two resolvers are for a host that already knows its viewer and
	 * its own sections. This one is for core's own callers, which have neither:
	 * {@see NavMenu} hydrating a stored menu item, and {@see MemberSurface}
	 * asking whether this request is a member surface at all. Both were doing
	 * the same three steps — read the viewer, ask who they are, resolve — and
	 * two copies of that would drift on the day one of them grew a condition.
	 *
	 * 🔑 **The role comes from {@see Contract::FILTER_VIEWER_ROLE}, and the
	 * answer is still normalized.** A host that filters it to nonsense gets
	 * `member` back out of {@see self::for_surface()}, so the fail-closed rule
	 * survives the extra hop — an instructor-scoped section stays absent rather
	 * than leaking on a typo.
	 *
	 * ⚠ **The memo covers the plain call only.** A caller passing extra context
	 * — the switcher passes which section it is inside — changes the answer, and
	 * a memo keyed by surface alone would hand the second caller the first
	 * caller's list. Those resolve fresh; they happen once per render anyway.
	 *
	 * @param string               $surface One of {@see Contract::VALID_SURFACES}.
	 * @param array<string, mixed> $extra   Merged under the viewer and role,
	 *                                      which core always stamps itself.
	 * @return list<array{id: string, label: string, url: string, icon: string, active: bool, badge_count: int}>
	 */
	public static function for_current_viewer( string $surface = Contract::SURFACE_BAR, array $extra = [] ): array {
		$memoize = [] === $extra;

		if ( $memoize && isset( self::$for_viewer[ $surface ] ) ) {
			return self::$for_viewer[ $surface ];
		}

		$viewer_id = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;

		/**
		 * Which hat the current viewer is wearing.
		 *
		 * @param string $role      One of {@see Contract::VALID_ROLES}.
		 * @param int    $viewer_id WP user id; 0 when logged out.
		 */
		$role = (string) apply_filters( Contract::FILTER_VIEWER_ROLE, Contract::ROLE_MEMBER, $viewer_id );

		// No short-circuit for the logged-out viewer, deliberately. Every
		// registrant is already viewer-scoped and bails on 0, so the list comes
		// back empty on its own — and "logged out means no sections" is a
		// policy for the sections to hold, not for the registry to assume.
		//
		// Core's own keys are assigned after the merge, so a caller cannot
		// hand itself a different viewer or a better role through `$extra`.
		$context              = $extra;
		$context['viewer_id'] = $viewer_id;
		$context['role']      = $role;

		$resolved = self::for_surface( $surface, [], $context );

		if ( $memoize ) {
			self::$for_viewer[ $surface ] = $resolved;
		}

		return $resolved;
	}

	/**
	 * Drop the {@see self::for_current_viewer()} memo.
	 *
	 * For tests, and for anything that changes who is looking mid-request.
	 */
	public static function flush(): void {
		self::$for_viewer = [];
	}

	/**
	 * Normalize who is looking, defaulting to the least-privileged answer.
	 *
	 * 🔑 **`member` is the default and that is the entire safety property.**
	 * A section scoped to instructors asks `role === ROLE_INSTRUCTOR`; a host
	 * that forgets to stamp a role, or stamps a typo, therefore resolves to
	 * `member` and the instructor section simply does not render. The failure
	 * is a missing tab for a teacher — visible, reported, fixed in a minute.
	 *
	 * Defaulting the other way, or leaving the key absent so `?? ''` matched
	 * nothing in particular, would fail in the direction where a member sees
	 * a surface built for staff — and nobody reports seeing MORE than they
	 * should.
	 *
	 * ⚠ This normalizes; it does not authorize. The host still decides which
	 * role a viewer actually has, and a section that renders is still subject
	 * to whatever capability check its own destination enforces.
	 */
	public static function role( string $requested ): string {
		return in_array( $requested, Contract::VALID_ROLES, true )
			? $requested
			: Contract::ROLE_MEMBER;
	}

	/**
	 * Validate and coerce a raw list into the section shape.
	 *
	 * Split out from {@see self::resolve()} so a host can normalize without
	 * firing the filter — which matters at promotion time, when a host may
	 * already have run the filter itself.
	 *
	 * Duplicate ids are dropped, keeping the first: two sections with the
	 * same id are a registration mistake, and rendering both produces a bar
	 * with the same tab twice.
	 *
	 * @param list<array<string, mixed>>|array<mixed> $sections
	 * @return list<array{id: string, label: string, url: string, icon: string, active: bool, badge_count: int}>
	 */
	public static function normalize( array $sections ): array {
		$clean = [];
		$seen  = [];

		foreach ( $sections as $section ) {
			if ( ! is_array( $section ) ) {
				continue;
			}

			$missing = false;
			foreach ( Contract::REQUIRED_FIELDS as $field ) {
				if ( '' === (string) ( $section[ $field ] ?? '' ) ) {
					$missing = true;
					break;
				}
			}
			if ( $missing ) {
				continue;
			}

			$id = (string) $section['id'];
			if ( isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;

			$clean[] = [
				'id'          => $id,
				'label'       => (string) $section['label'],
				'url'         => (string) $section['url'],
				'icon'        => (string) ( $section['icon'] ?? Contract::OPTIONAL_DEFAULTS['icon'] ),
				'active'      => (bool) ( $section['active'] ?? Contract::OPTIONAL_DEFAULTS['active'] ),
				'badge_count' => max( 0, (int) ( $section['badge_count'] ?? Contract::OPTIONAL_DEFAULTS['badge_count'] ) ),
			];
		}

		return $clean;
	}

	/**
	 * The chrome mode for a request, defaulting to the theme-embedded strip.
	 *
	 * **The default is `theme`, and that is deliberate.** Taking over the
	 * document is the exceptional case — only Communities does it, and only
	 * on its own standalone routes. A shell whose default seized the page
	 * would silently regress any consumer that forgot to say otherwise, and
	 * the symptom (a plugin's page losing the studio's theme) looks like a
	 * theme bug rather than a shell one.
	 */
	public static function chrome( string $requested ): string {
		return in_array( $requested, Contract::VALID_CHROME, true )
			? $requested
			: Contract::CHROME_THEME;
	}
}
