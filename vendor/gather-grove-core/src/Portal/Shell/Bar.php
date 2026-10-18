<?php
/**
 * Portal Shell — the section strip renderer.
 *
 * @package GatherGrove\Core\Portal\Shell
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Portal\Shell;

use GatherGrove\Core\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the `bar` surface: the suite's top-level sections, as a strip of
 * tabs. *Which part of the studio am I in?*
 *
 * **The renderer promotion** (Communities shell spec §2.5 / §2.7.6). Core
 * 0.24.0 promoted the section *contract* and deliberately left rendering with
 * the host, on the stated grounds that one renderer with one consumer is not
 * yet a shared thing. Courses joining as a registrant did not change that;
 * Booking rendering the strip on its own pages does, so the trigger condition
 * the contract named is now met and the markup moves here.
 *
 * 🔑 **What moved is the strip, and only the strip.** Communities' bar also
 * carries a rooms rail, a rooms switcher and a notification bell; none of that
 * is here, because none of it is shared — rooms are a CONTROL, not a section,
 * and a control that only means something inside one plugin belongs to that
 * plugin. Promoting the whole bar would have handed core a bell it cannot
 * populate and a rail with nothing to put in it. The host keeps its chrome and
 * asks core for the tabs.
 *
 * **It resolves nothing about any plugin's domain**, exactly like
 * {@see Sections}: hand it a viewer and it asks the filter; hand it rows and it
 * draws them. No repository, no post type, no query.
 *
 * ## Chrome
 *
 * The strip is deliberately chrome-less — a `<nav>` and a list, no positioning,
 * no background, no sticky. That is what lets one renderer serve both modes of
 * {@see Contract}: Communities drops it into a standalone bar it owns
 * (`CHROME_BAR`), Booking drops it into a page the theme owns
 * (`CHROME_THEME`). A renderer that brought its own bar would work for exactly
 * one of them.
 */
final class Bar {

	/**
	 * CSS class base. Neutral on purpose — `gg-communities-chrome__tab` named
	 * the prototype host, and a class name that names one plugin is a promise
	 * the next consumer cannot keep.
	 */
	public const CLASS_BASE = 'gg-portal-shell';

	/**
	 * Style handle for `assets/css/gg-portal-bar.css` — the strip's CSS as a
	 * real file, so a host enqueues it instead of passing {@see styles()} to
	 * `wp_add_inline_style()` (wp.org Communities Round 2 flagged generated
	 * CSS there as unescaped output). The file and {@see styles()} are pinned
	 * equal by BarTest.
	 */
	public const STYLE_HANDLE = 'gg-portal-bar';

	/**
	 * Static renderer — never instantiated.
	 */
	private function __construct() {
	}

	/**
	 * The section strip for a viewer, resolved and rendered.
	 *
	 * **Absent, never dead** (contract §7): no sections, no markup — not an
	 * empty bar, not a placeholder. A logged-out viewer resolves to nothing
	 * because the shell's sections are viewer-scoped throughout.
	 *
	 * @param int                  $viewer_id WP user id; 0 renders nothing.
	 * @param array<string, mixed> $context   Merged into the sections context.
	 *                                        `role` defaults to the least
	 *                                        privileged answer in {@see Sections}.
	 */
	public static function strip_html( int $viewer_id, array $context = [] ): string {
		if ( $viewer_id <= 0 ) {
			return '';
		}

		$context['viewer_id'] = $viewer_id;

		$sections = Sections::for_surface( Contract::SURFACE_BAR, [], $context );
		$tabs     = self::tabs_html( $sections );

		if ( '' === $tabs ) {
			return '';
		}

		return '<nav class="' . self::CLASS_BASE . '" aria-label="' . esc_attr__( 'Sections', 'gather-grove-core' ) . '">'
			. $tabs
			. '</nav>';
	}

	/**
	 * The tabs themselves, from rows already resolved.
	 *
	 * 🔑 **Tabs, not a rail, and no overflow menu — both on purpose.** A
	 * horizontal strip survives both chrome modes: a rail cannot exist inside a
	 * theme-owned page, and sections must be reachable from every shell
	 * surface. And a "More" menu would rebuild the exact defect this tier was
	 * split out to remove — sections hiding inside a dropdown. Past the
	 * available width the strip scrolls horizontally instead, which is also the
	 * mobile rendering.
	 *
	 * Badges here are **dots, never counts** — counts live on the bell alone,
	 * and the bell is the host's. A section with nothing to say renders no
	 * decoration at all.
	 *
	 * @param list<array{id: string, label: string, url: string, icon: string, active: bool, badge_count: int}> $sections
	 *        Rows in the normalized shape {@see Sections::for_surface()} returns.
	 */
	public static function tabs_html( array $sections ): string {
		if ( [] === $sections ) {
			return '';
		}

		$base = self::CLASS_BASE;
		$html = '<ul class="' . $base . '__tabs">';

		foreach ( $sections as $section ) {
			$active = ! empty( $section['active'] );
			$icon   = (string) ( $section['icon'] ?? '' );
			$badge  = (int) ( $section['badge_count'] ?? 0 );

			$html .= '<li><a class="' . $base . '__tab' . ( $active ? ' is-here' : '' ) . '"'
				. ( $active ? ' aria-current="page"' : '' )
				. ' href="' . esc_url( (string) ( $section['url'] ?? '' ) ) . '">'
				. ( '' !== $icon ? '<span class="' . $base . '__tab-icon" aria-hidden="true">' . esc_html( $icon ) . '</span>' : '' )
				. '<span>' . esc_html( (string) ( $section['label'] ?? '' ) ) . '</span>'
				. ( $badge > 0 && ! $active ? '<span class="' . $base . '__dot" aria-label="' . esc_attr__( 'Unread', 'gather-grove-core' ) . '"></span>' : '' )
				. '</a></li>';
		}

		return $html . '</ul>';
	}

	/**
	 * Register `gg-portal-bar` from the winning core copy. Idempotent.
	 *
	 * @param array<int, string> $deps Handles the strip's CSS must follow
	 *                                 (the host's tokens), so the cascade
	 *                                 order holds.
	 */
	public static function register_style( array $deps = array() ): string {
		if ( ! wp_style_is( self::STYLE_HANDLE, 'registered' ) ) {
			wp_register_style( self::STYLE_HANDLE, Core::asset_url( 'assets/css/gg-portal-bar.css' ), $deps, Core::VERSION );
		}

		return self::STYLE_HANDLE;
	}

	/**
	 * The strip's CSS, promoted verbatim from Communities 1.19.0 so the
	 * rendering does not change on the way here — a promotion that also
	 * restyles is two changes wearing one commit.
	 *
	 * ⚠ **Single-quoted, and it must stay that way is not the trap — the trap
	 * is the apostrophe.** An apostrophe anywhere in this string, comments
	 * included, ends it early and breaks the file. Write "the studio mark", not
	 * a possessive.
	 *
	 * Every custom property here is a REAL token with a real fallback. An
	 * invented one does not error; it silently falls through to the fallback,
	 * which is how a sage tab once landed on a brown studio.
	 *
	 * ⚠ The `48em` breakpoint is Communities-inherited and deliberately NOT
	 * rounded to something tidier: changing it here would restyle the shipped
	 * mobile bar, which is the one thing a promotion must not do. A host
	 * wanting a different breakpoint overrides the rule; it does not get a
	 * different default.
	 *
	 * Kept for hosts built against core < 0.76.1; new code enqueues
	 * {@see STYLE_HANDLE} instead. Edit this and `assets/css/gg-portal-bar.css`
	 * together — BarTest fails when they differ.
	 */
	public static function styles(): string {
		$base = self::CLASS_BASE;

		return '
		.' . $base . ' { min-width: 0; }
		.' . $base . '__tabs { list-style: none; margin: 0; padding: 0; display: flex; align-items: center; gap: 0.25rem; min-width: 0; overflow-x: auto; scrollbar-width: none; -webkit-overflow-scrolling: touch; }
		.' . $base . '__tabs::-webkit-scrollbar { display: none; }
		.' . $base . '__tab { display: inline-flex; align-items: center; gap: 0.35rem; white-space: nowrap; padding: 0.4rem 0.75rem; border-radius: 999px; font-weight: 600; color: var(--gg-color-text-muted, var(--gg-color-text-light, #8EB18C)); }
		.' . $base . '__tab:hover { background: var(--gg-color-background, #FEFAF7); color: var(--gg-color-text, #254032); text-decoration: none !important; }
		.' . $base . '__tab.is-here { background: var(--gg-color-primary, #254032); color: var(--gg-color-text-inverse, #FEFAF7); }
		.' . $base . '__tab-icon { flex: none; }
		.' . $base . '__dot { width: 0.5rem; height: 0.5rem; border-radius: 50%; background: var(--gg-color-primary, #254032); flex: none; }
		@media (max-width: 48em) {
			.' . $base . '__tab { padding: 0.5rem 0.9rem; min-height: 2.75rem; box-sizing: border-box; align-items: center; background: var(--gg-color-background, #FEFAF7); }
		}
		';
	}
}
