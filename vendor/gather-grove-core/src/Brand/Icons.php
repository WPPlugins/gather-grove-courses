<?php
/**
 * Brand — the member-facing icon set.
 *
 * @package GatherGrove\Core\Brand
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Brand;

defined( 'ABSPATH' ) || exit;

/**
 * The member-facing counterpart to the admin icon family
 * (`docs/admin-icon-system.md`, locked 2026-06-11). Specced in
 * `docs/member-icon-system.md`.
 *
 * **Why this exists at all.** The admin side has had a coherent icon family
 * for months; the member shell shipped **emoji** — 🔍 🔔 ⌂ ▾. That is the same
 * asymmetry `Portal\Shell` was built to close, arriving a second time, and it
 * fails for three reasons that are not taste:
 *
 * 1. **Emoji render differently on every operating system.** Apple's bell is
 *    not Google's is not Microsoft's, so a studio's shell looks like a
 *    different product depending on the member's phone — precisely the
 *    incoherence the shell exists to remove.
 * 2. **They cannot take the brand colour.** They are full-colour glyphs, so
 *    `--gg-color-primary` does nothing to them. Every other pixel follows the
 *    studio's palette; those four did not.
 * 3. **They do not scale** to the 44×44 target the mobile shell requires.
 *
 * `▾` and `⌂` were worse again — *text* glyphs, so a studio that changed its
 * body font changed the shape of its navigation.
 *
 * 🔑 **The rules are the inverse of the admin set's, on purpose.** Admin icons
 * are 16–20px shapes WordPress uses as a CSS mask and recolours, so they are
 * FILLED (thin strokes vanish at that size) and `#000` (the fill is discarded
 * anyway). These render at 18–24px on cream inside a page that already carries
 * the studio's palette, so they are STROKED and `currentColor` — a hardcoded
 * fill here is a bug that only appears on a studio that changed its colours.
 *
 * What carries over verbatim is the admin set's rejected direction: **no leaf
 * in every glyph.** Forcing the motif into each icon "turns to mud"; the brand
 * lives in the stroke weight, the round caps and the colour. The leaf appears
 * once, as the mark.
 *
 * The paths are lifted from the approved mobile mockup (shell spec §2.7.8) so
 * the shipped shell matches the picture rather than approximating it.
 */
final class Icons {

	/** Matches the mockup exactly. Not 1.75 — the picture is the reference. */
	private const STROKE = '1.8';

	/**
	 * `name => inner SVG markup`.
	 *
	 * All shapes assume `viewBox="0 0 24 24"`, `fill="none"` and inherit the
	 * stroke attributes set on the wrapping `<svg>`.
	 *
	 * @var array<string, string>
	 */
	private const PATHS = [

		/* The studio mark — the one place the leaf belongs. */
		'leaf' => '<path d="M11 20A7 7 0 0 1 9.8 6.1C15.5 5 17 4.48 19 2c1 2 2 4.18 2 8 0 5.5-4.78 10-10 10Z"/><path d="M2 21c0-3 1.85-5.36 5.08-6C9.5 14.52 12 13 13 12"/>',

		'home'     => '<path d="M3 10.5 12 3l9 7.5"/><path d="M5 9.5V21h14V9.5"/>',
		'bell'     => '<path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/>',
		'search'   => '<circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/>',
		'calendar' => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>',

		/*
		 * The envelope. Held back unrendered until something was behind it —
		 * which turned out to be DM slice **M2a** (Communities 1.39.0, the
		 * unified inbox), not M3 as this comment used to say. Drawing it with
		 * the set while it waited is exactly why switching it on was a one-line
		 * change. The rule it was waiting on is unchanged: never a dead tab
		 * (shell spec §2.7.3) — satisfied by the control being ABSENT where
		 * there is no inbox, never by drawing a greyed one.
		 */
		'messages' => '<path d="M7.9 20A9 9 0 1 0 4 16.1L2 22Z"/>',

		/*
		 * Rooms — stacked cards, echoing the 1.9.0 rail-as-cards language
		 * rather than a generic grid. The rail, the switcher and this glyph
		 * should all say the same word.
		 */
		'rooms' => '<rect x="3" y="3" width="13" height="13" rx="2.5"/><path d="M8 21h10a3 3 0 0 0 3-3V8"/>',

		/*
		 * One chevron, rotated by CSS for up/left/right. Two drawings of the
		 * same arrow is how they drift apart.
		 */
		'chevron' => '<path d="m6 9 6 6 6-6"/>',

		'back'  => '<path d="M19 12H5"/><path d="m12 19-7-7 7-7"/>',
		'close' => '<path d="M18 6 6 18"/><path d="m6 6 12 12"/>',
	];

	private function __construct() {
	}

	/** @return list<string> */
	public static function names(): array {
		return array_keys( self::PATHS );
	}

	public static function has( string $name ): bool {
		return isset( self::PATHS[ $name ] );
	}

	/**
	 * One icon as inline SVG, or '' for an unknown name.
	 *
	 * **`aria-hidden` always, and that is not laziness.** An icon is never the
	 * only affordance: the control around it carries the label or the
	 * `aria-label`. The mobile shell's *no hover-only* rule generalises to
	 * *no icon-only* wherever the meaning is not already obvious from
	 * position — which is also why the dock labels its slots.
	 *
	 * Returning '' rather than throwing for an unknown name is deliberate: a
	 * typo'd icon should cost a missing glyph, never a fatal on a member's
	 * page.
	 *
	 * @param string               $name One of {@see self::names()}.
	 * @param array<string, mixed> $args `size` (px, default 20) and `class`.
	 */
	public static function get( string $name, array $args = [] ): string {
		if ( ! isset( self::PATHS[ $name ] ) ) {
			return '';
		}

		$size  = max( 8, min( 96, (int) ( $args['size'] ?? 20 ) ) );
		$class = trim( (string) ( $args['class'] ?? '' ) );

		return '<svg xmlns="http://www.w3.org/2000/svg"'
			. ( '' !== $class ? ' class="' . esc_attr( $class ) . '"' : '' )
			. ' width="' . $size . '" height="' . $size . '"'
			. ' viewBox="0 0 24 24" fill="none" stroke="currentColor"'
			. ' stroke-width="' . self::STROKE . '"'
			. ' stroke-linecap="round" stroke-linejoin="round"'
			. ' aria-hidden="true" focusable="false">'
			. self::PATHS[ $name ]
			. '</svg>';
	}
}
