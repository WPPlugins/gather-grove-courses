<?php
/**
 * Portal Shell — is this request a member surface?
 *
 * @package GatherGrove\Core\Portal\Shell
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Portal\Shell;

defined( 'ABSPATH' ) || exit;

/**
 * Answers the one question the mobile rendering has to ask before it does
 * anything: **is the viewer on a Gather Grove member surface, or on the
 * studio's own website?**
 *
 * Slice **R1** of `two-renderings-one-declaration.md`.
 *
 * ## 🔑 The frame this serves
 *
 * > The studio's website owns the DOORS. Gather Grove owns the ROOMS.
 *
 * | | transforms? | |
 * |---|---|---|
 * | **Marketing pages** — home, About, class pages | **never, on any device** | pure studio. A GG widget dropped on one is just a widget there. |
 * | **Member surfaces** — the registered portal sections | **yes** | GG knows it is there; the dock appears and the mobile renderer takes over. |
 *
 * The same Elementor widget can appear in both places. What decides is **the
 * surface it is on**, never the widget — the same call {@see Contract} already
 * makes for chrome, where *the mode travels with the REQUEST, never with the
 * plugin*.
 *
 * ## 🔑 The manifest already existed; there was no way to ask it
 *
 * A section that resolves `active === true` is a plugin saying *"the viewer is
 * here, in my part of the studio"* — Communities matches its own rewrite query
 * vars, Courses and Booking compare the request path against the page the
 * studio configured. Three plugins had each answered for themselves; nothing
 * could ask **all** of them without rendering a bar. That is the whole of what
 * this class adds: an accessor over resolution that already happens.
 *
 * So the boundary is a **manifest, not a heuristic**. Nothing here sniffs a
 * URL, a template or a shortcode.
 *
 * ## ⚠ It fails closed, and the direction matters
 *
 * No active section → not a member surface → no transform → today's behaviour.
 * The failure that produces is *a member surface that did not get the app
 * rendering*: visible, reported, fixed. The opposite failure is Gather Grove
 * re-rendering a studio's About page, and **nobody reports a page that merely
 * looks wrong on a phone — they report "your plugin broke my website."**
 *
 * Same call, and the same reasoning, as the `member` role default in
 * {@see Sections::role()}.
 *
 * ⚠ **`active` is optional on a section** ({@see Contract::OPTIONAL_DEFAULTS}),
 * so the boundary is only as honest as the sections are. A sibling that never
 * sets it makes its own surfaces invisible here. Fail-closed makes that safe,
 * not correct — contract §10 states the obligation.
 */
final class MemberSurface {

	/**
	 * Static accessor — never instantiated.
	 */
	private function __construct() {
	}

	/**
	 * The section the viewer is inside right now, or null.
	 *
	 * Returns the whole row rather than a bare bool because the caller that
	 * needs the boundary usually needs the container too: the dock's one
	 * contextual slot answers *"which container am I inside?"*, and that is
	 * this section's id.
	 *
	 * **First active row wins.** Two sections both claiming the request is a
	 * studio misconfiguration — a Classroom page URL set to the Schedule page,
	 * say — and picking the first matches how {@see Sections::normalize()}
	 * already resolves a collision. Ordering is registration order, which is
	 * the honest answer to a question that has no right one.
	 *
	 * @return array{id: string, label: string, url: string, icon: string, active: bool, badge_count: int}|null
	 */
	public static function current(): ?array {
		if ( ! self::query_is_parsed() ) {
			return null;
		}

		foreach ( Sections::for_current_viewer( Contract::SURFACE_BAR ) as $section ) {
			if ( true === ( $section['active'] ?? false ) ) {
				return $section;
			}
		}

		return null;
	}

	/**
	 * Whether this request is a member surface at all.
	 *
	 * 🔑 **Wider than {@see self::current()}, and deliberately so.** A page the
	 * studio assembled themselves is a member surface *by intent* while
	 * belonging to no section at all — so it is `true` here and `null` there,
	 * and the contextual slot correctly finds no container to switch within
	 * (spec §7.3).
	 *
	 * ⚠ **A member surface requires a member.** The declaration is
	 * viewer-scoped exactly as every registered section already is: logged out,
	 * nothing resolves and nothing is declared. One rule, not two.
	 */
	public static function is_current(): bool {
		if ( null !== self::current() ) {
			return true;
		}

		return self::declared();
	}

	/**
	 * Has the studio marked this page as part of the members' area?
	 *
	 * The §7.3 opt-in: registered sections cover the pages GG plugins know
	 * about, and this covers the page a studio built out of a GG widget, a
	 * members-only shortcode and their own layout — which registers nothing and
	 * was invisible to the boundary before 0.35.0.
	 *
	 * ⚠ **An explicit mark, never a heuristic.** Sniffing content for GG blocks
	 * would guess wrong in both directions: it would claim a marketing page that
	 * shows a class list, and miss a members page whose GG content sits inside a
	 * template part.
	 *
	 * ⚠ **It can only ADD a surface, never remove one.** A registered section
	 * that says it is active has already returned `true` above, so a filter
	 * cannot un-declare somebody else's page.
	 */
	public static function declared(): bool {
		if ( ! self::query_is_parsed() ) {
			return false;
		}

		// A member surface requires a member — the same scoping every section
		// applies, kept in one place rather than restated per caller.
		if ( ! function_exists( 'get_current_user_id' ) || get_current_user_id() <= 0 ) {
			return false;
		}

		$marked = false;

		if ( function_exists( 'is_singular' ) && is_singular() && function_exists( 'get_post_meta' ) ) {
			$marked = '1' === (string) get_post_meta( (int) get_the_ID(), Contract::META_MEMBER_SURFACE, true );
		}

		/**
		 * Whether this request is a member surface the studio declared.
		 *
		 * ⚠ OR-ed with the mark, never in place of it: the contract says the
		 * filter "can add a surface and never take one away", and a filter
		 * returning false must not un-tick a page the studio ticked.
		 *
		 * @param bool $marked Whether the post carries the opt-in meta.
		 */
		return $marked || (bool) apply_filters( Contract::FILTER_IS_MEMBER_SURFACE, $marked );
	}

	/**
	 * Whether the main query has been parsed yet.
	 *
	 * ⚠ **This is the trap in the whole class.** Every registrant decides
	 * `active` from the parsed request — query vars for Communities,
	 * `REQUEST_URI` against a stored setting for Courses and Booking — so
	 * asking before `wp` gets a confident `false` for a page that is in fact a
	 * member surface. Silently. The answer is refused rather than guessed.
	 *
	 * The contexts where `wp` never fires — wp-admin, cron, REST — are not
	 * premature; they are requests with no front-end page to be a member
	 * surface *of*, and `false` is the correct answer there. Only a front-end
	 * request asking too early is a mistake, so only that one is reported.
	 */
	private static function query_is_parsed(): bool {
		if ( function_exists( 'did_action' ) && did_action( 'wp' ) > 0 ) {
			return true;
		}

		if ( function_exists( '_doing_it_wrong' ) && ! self::is_queryless_request() ) {
			// Names the public entry point rather than this private guard: the
			// developer called `current()` and that is what they need to move.
			_doing_it_wrong(
				__CLASS__ . '::current',
				'Portal\Shell\MemberSurface was asked before the main query was parsed, so it answered "no". Ask on `wp` or later — `template_redirect` and `wp_enqueue_scripts` are both safe.',
				'0.33.0'
			);
		}

		return false;
	}

	/**
	 * Requests that legitimately never parse a front-end query.
	 */
	private static function is_queryless_request(): bool {
		if ( function_exists( 'is_admin' ) && is_admin() ) {
			return true;
		}

		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return true;
		}

		if ( defined( 'DOING_CRON' ) && DOING_CRON ) {
			return true;
		}

		return defined( 'WP_CLI' ) && WP_CLI;
	}
}
