<?php
/**
 * Portal Shell — who owns the bottom edge of the viewport?
 *
 * @package GatherGrove\Core\Portal\Shell
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Portal\Shell;

defined( 'ABSPATH' ) || exit;

/**
 * The contract behind `two-renderings-one-declaration.md` **§4.1c** — *"GiGi
 * must not be a second bottom-fixed element"* — generalised to the rule that
 * section actually states:
 *
 * > **Whatever GiGi becomes, it does not get its own fixed bottom corner while
 * > the dock has one.**
 *
 * §4.1c reserved that before GiGi was built. GiGi is built now (Companion
 * `Surface\Chat`), so this is the piece that makes the rule enforceable by
 * something other than memory.
 *
 * ## 🔑 What this is, and what it deliberately is not
 *
 * It is **two literals and a rule**: the marker class that fixed bottom
 * furniture wears, and the breakpoint below which such furniture exists at all.
 * Both live here so that neither side of the collision has to name the other.
 *
 * It is **not** a registry, a height budget, or a CSS custom property. Those
 * were all considered and are all premature: there is exactly one claimant
 * today (the dock), the only response anyone needs is *stand down*, and a
 * height budget would be modelling a "lift" case that nothing has asked for.
 * When a second claimant appears, this file is where the answer grows.
 *
 * ## ⚠ Why a marker class and `:has()`, and not a body class
 *
 * The obvious shape — `body.gg-has-dock`, matching the existing
 * `body.gg-community` / `body.gg-member-surface` family — **cannot be made
 * honest.** `body_class` fires when the theme opens `<body>`; the dock's own
 * gate includes `RoomChrome::controls_were_rendered()`, a runtime fact that is
 * not knowable until the studio's header has rendered, which is *after* that
 * point. Asking at `body_class` time would get a confident wrong answer on
 * exactly the sites the check exists for — the same trap `ControlsSurface`
 * documents for the member-surface class it adds one hook later.
 *
 * A marker on the furniture itself, matched with `:has()`, is evaluated at
 * paint. It cannot be asked too early, and it stays true if the dock's own
 * class names are ever refactored. Communities already relies on precisely this
 * for `body:has(.gg-communities-chrome__dock) { padding-bottom: 6rem }`, which
 * is the same question asked about page content rather than about siblings.
 *
 * ⚠ **Browsers without `:has()` keep today's behaviour** — both elements
 * render, and they overlap. That is the honest degradation: the fallback for a
 * layout rule is the layout we already ship, and a JS shim for a cosmetic
 * collision would cost more than the collision does. Same posture as the
 * `@supports not (selector(:has(*)))` rail fallback in `RoomChrome`.
 *
 * ## The two sides
 *
 * **Claiming** — furniture that takes a fixed bottom corner adds
 * {@see self::CLAIM_CLASS} to its outermost element, alongside whatever classes
 * it already carries. One line, no behaviour change on its own.
 *
 * **Standing down** — anything else with a fixed bottom corner renders the rule
 * from {@see self::stand_down_css()} against its own root element.
 *
 * Neither side references the other's class names, ids, or plugin. They agree
 * on this file, which is vendored into both.
 */
final class BottomEdge {

	/**
	 * The marker worn by fixed bottom furniture that claims the edge.
	 *
	 * Deliberately generic. It belongs to the *role* ("something is fixed to
	 * the bottom corner here"), never to the component filling it — a rename of
	 * the dock, or a second claimant arriving from Courses, must not ripple
	 * into anyone's stylesheet.
	 */
	public const CLAIM_CLASS = 'gg-bottom-edge';

	/**
	 * The width below which fixed bottom furniture exists.
	 *
	 * 48em, matching the dock's own `@media (max-width: 48em)` in
	 * `RoomChrome`. Above it the controls are the bar and the rail, the bottom
	 * corner is free, and a chat bubble down there collides with nothing —
	 * which is exactly why the stand-down must be scoped rather than global.
	 *
	 * 🚨 **If the dock's breakpoint moves, this moves with it.** They are one
	 * number wearing two names until someone changes only one of them.
	 */
	public const BREAKPOINT = '48em';

	/**
	 * Static accessor — never instantiated.
	 */
	private function __construct() {
	}

	/**
	 * The claim marker, for a renderer building a class attribute.
	 */
	public static function claim_class(): string {
		return self::CLAIM_CLASS;
	}

	/**
	 * The breakpoint, for a consumer writing its own media query.
	 */
	public static function breakpoint(): string {
		return self::BREAKPOINT;
	}

	/**
	 * The stand-down rule for one element, ready to print.
	 *
	 * Returns minified CSS with no wrapping `<style>` — the caller decides
	 * whether that is inline output, an enqueued handle, or appended to a
	 * stylesheet it already owns.
	 *
	 * `!important` is deliberate and is not defensive clutter. The rule
	 * expresses a structural constraint rather than a preference — there is one
	 * bottom corner and the dock has it — so it must not lose to a theme rule
	 * that merely happens to be more specific.
	 *
	 * ⚠ **The selector is trusted-but-checked.** Callers pass a literal they
	 * own, so this validates rather than escapes: anything carrying CSS
	 * structure (braces, at-rules, comment or tag delimiters, newlines) is
	 * refused outright with an empty string, because a selector that needs
	 * those is a caller bug and a silently mangled rule is worse than none.
	 *
	 * @param string $selector A simple CSS selector for the standing-down root,
	 *                         e.g. `#gg-companion-gigi-root`.
	 * @return string CSS, or '' if the selector was refused.
	 */
	public static function stand_down_css( string $selector ): string {
		$selector = trim( $selector );

		if ( '' === $selector || ! self::is_simple_selector( $selector ) ) {
			return '';
		}

		return sprintf(
			'@media (max-width:%1$s){body:has(.%2$s) %3$s{display:none!important}}',
			self::BREAKPOINT,
			self::CLAIM_CLASS,
			$selector
		);
	}

	/**
	 * Is this a selector, or is it something wearing a selector's clothes?
	 *
	 * Allows the shapes a root element actually needs — id, class, element,
	 * attribute, and descendant/child combinators — and nothing that could
	 * close the rule or open another.
	 */
	private static function is_simple_selector( string $selector ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9_\-.#\[\]="\':> ]+$/', $selector );
	}
}
