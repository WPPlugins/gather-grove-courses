<?php
/**
 * Portal Shell — contract constants.
 *
 * The member-facing counterpart to `Admin\Shell\Contract`. See
 * ../../../docs/portal-shell-contract.md.
 *
 * @package GatherGrove\Core\Portal\Shell
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Portal\Shell;

defined( 'ABSPATH' ) || exit;

/**
 * Hook names and the section shape for the member-facing shell.
 *
 * **Why this exists.** The admin side has had one shell since core 0.2.0 —
 * one registration hook, auto-discovery, standalone fallback, five consumers.
 * The member-facing side never got the same treatment, and *that asymmetry is
 * what "the suite doesn't feel cohesive" actually is* (Communities shell spec
 * §2.5). Communities prototyped the shell where the need was sharpest; this
 * is the promotion, following ADR 0002's loop.
 */
final class Contract {

	/**
	 * The section list filter. Consumers append their own sections.
	 *
	 * Named `portal`, not `communities`, deliberately: Communities was the
	 * prototype host, not the owner. The name it shipped under in
	 * Communities 1.4.0 was already this one, so promotion changes no
	 * caller.
	 */
	public const FILTER_SECTIONS = 'gather_grove/portal/sections';

	/**
	 * Fired once, after core's shell host is up, for consumers that would
	 * rather register imperatively than filter. Payload: nothing — it is a
	 * "you may now add_filter" signal, matching the admin shell's ready
	 * dispatch.
	 */
	public const HOOK_SHELL_READY = 'gather_grove/portal_shell_ready';

	/**
	 * Which hat the current viewer is wearing, for section resolution outside
	 * a host-rendered shell (contract §5.2, core 0.30.0).
	 *
	 * Core cannot answer this itself: "is this person an instructor?" means a
	 * linked `ggrove_instructor` post, which is Booking's to know. So the
	 * default is the least-privileged answer and a host may say otherwise.
	 *
	 * Promoted from a literal in {@see NavMenu} at 0.33.0, when
	 * {@see Sections::for_current_viewer()} became its second caller. The
	 * string is unchanged; anything already filtering on it keeps working.
	 */
	public const FILTER_VIEWER_ROLE = 'gather_grove/portal/viewer_role';

	/** plugins_loaded priority at which core boots the portal shell host. */
	public const PRIORITY_HOST_BOOT = 10;

	/** plugins_loaded priority for sibling registrations. */
	public const PRIORITY_SIBLINGS_REGISTER = 20;

	/** plugins_loaded priority for the shell_ready dispatch. */
	public const PRIORITY_SHELL_READY = 21;

	/* ------------------------------------------------------------------
	 * Chrome modes — the §2.5.3 hard constraint.
	 *
	 * The three plugins do not relate to the page the same way. Communities
	 * TAKES OVER the document (own <head>, own <style>, own bar); Courses
	 * renders into `$original_content` through a content filter and inherits
	 * the studio's theme; Booking is theme-embedded.
	 *
	 * Communities is the outlier, and a shared shell that assumed its model
	 * would drag Courses into seizing the document too — which is a
	 * REGRESSION, because theme inheritance is a feature there, not an
	 * accident. So the mode travels with the REQUEST, never with the plugin.
	 * ------------------------------------------------------------------ */

	/** The shell is the top of a standalone document it owns. */
	public const CHROME_BAR = 'bar';

	/** The shell is a strip inside a page the theme owns. */
	public const CHROME_THEME = 'theme';

	/** @var list<string> */
	public const VALID_CHROME = [
		self::CHROME_BAR,
		self::CHROME_THEME,
	];

	/* ------------------------------------------------------------------
	 * Surfaces — the §2.7 two-tier split.
	 *
	 * `$context['surface']` names WHERE the registered sections will render,
	 * so one filter serves every navigational surface the shell grows.
	 *
	 * 🔑 These are two different NAVIGATION TIERS, and conflating them is a
	 * real defect with a real symptom: when Courses joined the shell (1.11.0)
	 * its Classroom section landed inside the rooms dropdown, because the
	 * switcher was the only navigational surface the shell had. "Which part
	 * of the studio am I in?" and "which room am I in?" are not the same
	 * question and must not share a menu.
	 * ------------------------------------------------------------------ */

	/** The Rooms ▾ dropdown — rooms within the community, never suite sections. */
	public const SURFACE_ROOMS_SWITCHER = 'rooms_switcher';

	/** Top-level tabs in the shell bar — suite sections: Community, Classroom, … */
	public const SURFACE_BAR = 'bar';

	/**
	 * The contextual slot — *which container am I inside?* (core 0.34.0.)
	 *
	 * 🔑 **One surface, keyed on the section, rather than a surface per
	 * switcher.** The shell has exactly one contextual slot and it always asks
	 * the same question; what changes is who answers. So a registrant checks
	 * {@see self::CONTEXT_SECTION} — rooms answer for `community`, courses for
	 * `classroom` — and the slot stays learnable because the question never
	 * moves.
	 *
	 * ⚠ **`SURFACE_ROOMS_SWITCHER` is the same tier and is NOT deprecated.** It
	 * is the rooms dropdown Communities renders and resolves for itself; this
	 * is the shared slot every section can fill. Registering a suite section
	 * here would be the tier conflation §2.7 exists to remove, exactly as
	 * registering one in the rooms surface was.
	 */
	public const SURFACE_SWITCHER = 'switcher';

	/**
	 * Context key naming the section the viewer is inside, stamped for
	 * {@see self::SURFACE_SWITCHER}. Its value is a section id — the same id
	 * `MemberSurface::current()` returns.
	 */
	public const CONTEXT_SECTION = 'section';

	/**
	 * Post meta marking a page the studio built as part of the members' area
	 * (core 0.35.0, spec §7.3).
	 *
	 * 🔑 **The boundary is a manifest, and this is how a studio adds a row to
	 * it.** Registered sections cover the pages GG plugins know about; a page a
	 * studio assembled themselves — a GG widget, a members-only shortcode, their
	 * own layout — is a member surface *by intent* and registers nothing.
	 *
	 * ⚠ **An explicit mark, never a heuristic.** The alternative was sniffing
	 * page content for GG blocks or shortcodes, which would guess wrong in both
	 * directions: a marketing page showing a class list would be claimed, and a
	 * members page whose GG content sits inside a template part would be missed.
	 * A checkbox is a studio saying so.
	 */
	public const META_MEMBER_SURFACE = '_gg_member_surface';

	/**
	 * Programmatic answer to "is this request a member surface?", for surfaces
	 * with no post behind them — a custom route, a virtual page.
	 *
	 * ⚠ Defaults **false** and is only ever consulted *in addition* to the
	 * registered sections, so it can add a surface and never take one away.
	 */
	public const FILTER_IS_MEMBER_SURFACE = 'gather_grove/portal/is_member_surface';

	/**
	 * The contextual slot's own wording — its label, its empty state, and where
	 * "browse all" goes (core 0.34.0).
	 *
	 * 🔑 **The rows are not enough to render the control.** The slot says
	 * *Rooms* inside Community and *Courses* inside the Classroom, and core
	 * cannot know either word: the plural of somebody else's container is
	 * theirs to name, exactly as `FILTER_VIEWER_ROLE` exists because "is this
	 * person an instructor?" is Booking's to know.
	 *
	 * Defaults are derived from the active section, so a section that never
	 * answers still renders a sane control rather than an unlabelled one.
	 *
	 * @see Switcher::chrome_for_current_section()
	 */
	public const FILTER_SWITCHER_CHROME = 'gather_grove/portal/switcher_chrome';

	/** @var list<string> */
	public const VALID_SURFACES = [
		self::SURFACE_ROOMS_SWITCHER,
		self::SURFACE_BAR,
		self::SURFACE_SWITCHER,
	];

	/* ------------------------------------------------------------------
	 * Roles — who is looking.
	 *
	 * Booking's member-facing tab contract has carried this since 1.64.0, as
	 * two separate filters (`…/client_dashboard_tabs` and
	 * `…/instructor_dashboard_tabs`); Communities registers into both, and
	 * "My Students" appears only on the instructor side. The `bar` surface had
	 * no equivalent, which is fine while every section is for everybody and a
	 * leak the moment one is not.
	 *
	 * 🔑 **Two values, not a surface each.** A separate `instructor` surface
	 * would double every registration and re-create exactly the tier
	 * conflation §2.7 was written to remove — an instructor looking at the
	 * Community tab is in the same PLACE as a member, wearing a different hat.
	 * ------------------------------------------------------------------ */

	/** The default, and the least-privileged answer. */
	public const ROLE_MEMBER = 'member';

	/** Booking calls this side "instructor"; Communities scopes My Students to it. */
	public const ROLE_INSTRUCTOR = 'instructor';

	/**
	 * Studio staff who do not teach — the people who run the front desk
	 * (core 0.78.0, Booking's Front Desk spec §7 Phase 3).
	 *
	 * 🔑 **Still one hat per viewer, and a teacher keeps theirs.** The host
	 * answers {@see self::FILTER_VIEWER_ROLE} with the MOST specific hat:
	 * instructor beats staff beats member. So a teacher who also works the desk
	 * stays `instructor` and keeps every instructor-scoped section; a section
	 * for desk work is gated on the capability its destination checks, not on
	 * this value, which is how that person sees both.
	 *
	 * What `staff` buys is a hat for the desk-only person: they stop being
	 * indistinguishable from a client, and a sibling that wants a staff-only
	 * section has a value to ask for (`in_array( $role, [ ROLE_INSTRUCTOR,
	 * ROLE_STAFF ] )` for "anyone on the team").
	 *
	 * ⚠ Nothing in core or the suite scopes a section to `=== member`, so a
	 * desk person who is also a client keeps every member section. Keep it that
	 * way: member sections are for everybody logged in.
	 */
	public const ROLE_STAFF = 'staff';

	/** @var list<string> */
	public const VALID_ROLES = [
		self::ROLE_MEMBER,
		self::ROLE_INSTRUCTOR,
		self::ROLE_STAFF,
	];

	/**
	 * Required keys on every section. A row missing any of them is dropped
	 * rather than rendered broken — a half-section in a navigation bar is
	 * worse than no section.
	 *
	 * @var list<string>
	 */
	public const REQUIRED_FIELDS = [
		'id',
		'label',
		'url',
	];

	/**
	 * 🔑 **No plugin's own types may cross this boundary.** A section is
	 * `{ id, label, url, icon, active, badge_count }` — never `{ space }`,
	 * never `{ course }`. This single rule is what made the promotion a file
	 * move instead of a rewrite, and it is what keeps the next consumer
	 * cheap.
	 *
	 * @var array<string, mixed> Defaults for the optional half.
	 */
	public const OPTIONAL_DEFAULTS = [
		'icon'        => '',
		'active'      => false,
		'badge_count' => 0,
	];
}
