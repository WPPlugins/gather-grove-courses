<?php
/**
 * Mounts the "My Courses" library on the front end.
 *
 * @package GatherGrove\Courses\Library
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Library;

use GatherGrove\Courses\Frontend\FrontendAssets;
use GatherGrove\Courses\Support\Wording;

/**
 * Front-end mounts for {@see LibraryView}, with one renderer behind two surfaces:
 *
 *   1. **Booking member-portal tab (the spec's primary home — §4.1).** Courses
 *      *subscribes* to the `gather_grove/booking/client_dashboard_tabs` filter and
 *      appends a "My Courses" tab. This is a hook subscription only — **no
 *      coupling to Booking's code** (CLAUDE.md). The filter is the contract
 *      Booking must ship for portal extensibility (it does not exist yet — the
 *      same "Booking ships the seam, Courses builds against it" pattern as the
 *      §3.5 attendance bridge). Until Booking fires it, this listener is inert.
 *
 *   2. **`[gather_grove_courses_library]` shortcode (works today).** A self-contained mount
 *      so studios can place the library on any page now, without waiting on the
 *      portal seam — mirroring how the player is self-contained.
 *
 * The tab-entry contract this registers (frozen as the proposed Booking shape):
 *
 *   [ 'id' => 'library', 'label' => string, 'order' => int, 'render' => callable():string ]
 *
 * Booking renders the tab button + panel from the entry (its existing
 * `gg-booking-dashboard__tab` / `__panel` markup) and calls `render` for the
 * panel body; the callback resolves identity through MemberContext, so it needs
 * nothing from Booking's payload.
 */
final class LibraryController {

	private const STYLE_HANDLE = 'gather-grove-courses-library';
	private const SHORTCODE    = 'gather_grove_courses_library';

	/**
	 * The suite's member-facing tab contract (core `Portal\Shell\Tabs`).
	 *
	 * 🔑 **Was `gather_grove/booking/client_dashboard_tabs` until 1.13.0.** The
	 * seam worked; the NAMESPACE was the problem — Courses does not require
	 * Booking, and a plugin that names another one in its own hook has quietly
	 * made it a dependency. Core 0.29.0 re-homed the contract (slice P4) and
	 * Booking 1.112.0 **aliases** its two filters into it, so this migration
	 * costs nothing at either end: an older Booking still delivers these panels
	 * through the old name.
	 *
	 * Declared as a literal rather than imported, like the sections filter, so
	 * this file has no load-order dependency on core.
	 */
	public const PORTAL_TABS_FILTER = 'gather_grove/portal/tabs';

	/** Core's `Portal\Shell\Bar`, named as a string so core stays optional. */
	private const BAR = 'GatherGrove\Core\Portal\Shell\Bar';

	/** Core's viewer-role seam — Booking answers it; absent, everyone is a member. */
	private const VIEWER_ROLE_FILTER = 'gather_grove/portal/viewer_role';

	/**
	 * Sections appended beneath the library inside the portal's Learning tab.
	 *
	 * Certificates is the first subscriber. Callbacks receive and return an
	 * HTML string and are responsible for their own escaping — the portal
	 * treats a tab's render output as trusted, pre-escaped markup.
	 */
	public const SECTIONS_FILTER = 'gather_grove/courses/learning_sections';

	public function __construct(
		private readonly LibraryView $view,
		private readonly FrontendAssets $assets
	) {}

	public function register_hooks(): void {
		add_shortcode( self::SHORTCODE, array( $this, 'render_shortcode' ) );
		add_filter( self::PORTAL_TABS_FILTER, array( $this, 'register_portal_tab' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'maybe_enqueue_for_shortcode' ) );
	}

	/**
	 * `[gather_grove_courses_library]` → the full library block (with heading).
	 */
	public function render_shortcode(): string {
		$this->enqueue_assets();

		return $this->shell_strip_html() . $this->view->render( true );
	}

	/**
	 * The suite's section strip, above the library — **the return trip from
	 * Classroom** (shell spec §2.7.6).
	 *
	 * That gap was named with this exact page as its worked example: N1 put
	 * Classroom one click away from anywhere *inside Communities*, and the
	 * Classroom page itself — an ordinary theme-owned page holding
	 * `[gather_grove_courses_library]` — carried no chrome, so the way back was whatever
	 * the studio's nav happened to offer. Core 0.28.0 promoted the renderer and
	 * Booking proved it on its own pages; this is the page the gap was about.
	 *
	 * 🔑 **The strip only, and no chrome of its own.** Courses renders into the
	 * theme's page and inherits its design — that is a feature here, not an
	 * accident — so this prepends a bare `<nav>` and changes nothing else about
	 * the page.
	 *
	 * ⚠ **Styles ride the TOKENS handle**, not a sheet of their own. Slice S4's
	 * lesson: a literal in a `var()` fallback is an un-overridable default for
	 * any studio who never set the variable, so the rules must land on a handle
	 * that carries the studio's palette. {@see FrontendAssets::ensure_tokens()}
	 * is exactly that, and it is idempotent.
	 *
	 * Absent, never dead: no core, no strip; no sections, no strip; logged out,
	 * no strip.
	 */
	private function shell_strip_html(): string {
		if ( ! class_exists( self::BAR ) ) {
			return '';
		}

		$viewer_id = get_current_user_id();
		if ( $viewer_id <= 0 ) {
			return '';
		}

		// Courses cannot tell an instructor from a member — that means a linked
		// ggrove_instructor post, which is Booking's to know. The seam defaults
		// to the least-privileged answer when nobody answers.
		$role = (string) apply_filters( self::VIEWER_ROLE_FILTER, 'member', $viewer_id );

		$bar   = self::BAR;
		$strip = (string) $bar::strip_html( $viewer_id, array( 'role' => $role ) );
		if ( '' === $strip ) {
			return '';
		}

		wp_add_inline_style( $this->assets->ensure_tokens(), wp_strip_all_tags( (string) $bar::styles() ) );

		return $strip;
	}

	/**
	 * Append Courses' single "Learning" tab to Booking's member-portal dashboard.
	 *
	 * Courses used to contribute TWO tabs — My Courses and My Achievements —
	 * which alongside Booking's and Communities' own made eleven across the
	 * portal. They are now one: the courses themselves lead, and anything a
	 * sibling section appends (achievements, first) follows underneath.
	 *
	 * Sections compose through {@see self::SECTIONS_FILTER} rather than this
	 * controller reaching into Certificates, so the two stay as independent as
	 * they were when each owned a tab.
	 *
	 * **The label is the studio's** ({@see Wording::learning_tab_label()}):
	 * the Courses setting `general.learning_tab_label`, else "Learning", then
	 * the `gather_grove/courses/learning_tab_label` filter. A dashboard that
	 * lets an editor rename tabs per widget (Booking's Client Dashboard)
	 * matches this entry on its stable id `library` and replaces `label` — so
	 * the per-page choice wins and this is the site-wide default beneath it.
	 *
	 * @param mixed $tabs The portal tab list (defensive: only appends to an array).
	 * @return mixed
	 */
	public function register_portal_tab( $tabs ) {
		if ( ! is_array( $tabs ) ) {
			return $tabs;
		}

		$tabs[] = array(
			'id'     => 'library',
			'label'  => Wording::learning_tab_label(),
			'order'  => 30,
			'render' => function (): string {
				$this->enqueue_assets();

				$html = $this->view->render( false );

				/**
				 * Additional sections rendered beneath the course library inside
				 * the member portal's Learning tab.
				 *
				 * @param string $sections Accumulated, already-escaped HTML.
				 */
				$sections = (string) apply_filters( self::SECTIONS_FILTER, '' );

				return $html . $sections;
			},
		);

		return $tabs;
	}

	/**
	 * Enqueue library assets in the head when a singular post embeds the shortcode,
	 * so styles load before render. The render mounts also enqueue (idempotent) to
	 * cover Elementor / portal-tab contexts the head scan can't see.
	 */
	public function maybe_enqueue_for_shortcode(): void {
		if ( ! is_singular() ) {
			return;
		}

		$post = get_post();
		if ( null !== $post && has_shortcode( (string) $post->post_content, self::SHORTCODE ) ) {
			$this->enqueue_assets();
		}
	}

	/**
	 * Enqueue the token cascade + the library stylesheet. Idempotent.
	 */
	private function enqueue_assets(): void {
		$tokens_handle = $this->assets->ensure_tokens();

		if ( ! wp_style_is( self::STYLE_HANDLE, 'enqueued' ) ) {
			wp_enqueue_style(
				self::STYLE_HANDLE,
				GATHER_GROVE_COURSES_URL . 'assets/css/frontend/library.css',
				array( $tokens_handle ),
				GATHER_GROVE_COURSES_VERSION
			);
		}
	}
}
