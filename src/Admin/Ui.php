<?php
/**
 * The shared admin primitives, rendered one way.
 *
 * @package GatherGrove\Courses\Admin
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Admin;

use GatherGrove\Courses\Support\Kses;

defined( 'ABSPATH' ) || exit;

/**
 * Cards, badges, banners, empty states, panels and tables — core's component
 * layer, as the handful of helpers every Courses admin screen renders through.
 *
 * ## 🔑 Why a helper and not a convention
 *
 * Courses enqueued all five of core's component sheets and its markup named
 * none of their classes: a repo-wide grep for `gg-card`, `gg-badge`,
 * `gg-banner` and `gg-empty-state` across `src/` and `templates/` returned
 * nothing, while five screens hand-echoed `<table class="widefat striped">`
 * and `<div class="notice">`. So the plugin paid for 87 KB of CSS that styled
 * nothing and read as stock WordPress beside Booking. Same diagnosis Pulse
 * got in `pulse-admin-component-adoption-spec-draft.md` §2, same fix: the
 * screens need restyling, not a stylesheet bolted on.
 *
 * A convention hopes every screen emits the same markup for the same idea. A
 * helper guarantees it — and gives the parity test one place to point at.
 *
 * ⚠ **Every string is escaped here, at the point of echo.** Callers pass
 * plain text. The documented exceptions are the `$actions_html` parameters,
 * which are already-escaped markup because a button is markup.
 *
 * @since 1.26.0
 */
final class Ui {

	/**
	 * Opens a card. Pair with {@see card_close()}.
	 *
	 * @param string $title        Heading, or '' for a plain surface.
	 * @param string $help         Muted line under the heading.
	 * @param string $actions_html Already-escaped markup for the head's right side.
	 * @param string $extra_class  Extra classes on the section.
	 */
	public static function card_open( string $title = '', string $help = '', string $actions_html = '', string $extra_class = '' ): void {
		printf( '<section class="gg-card gg-courses-card%s">', '' !== $extra_class ? ' ' . esc_attr( $extra_class ) : '' );

		if ( '' !== $title || '' !== $actions_html ) {
			echo '<header class="gg-courses-card__head">';

			if ( '' !== $title ) {
				printf( '<h2 class="gg-card__title">%s</h2>', esc_html( $title ) );
			}

			if ( '' !== $actions_html ) {
				// Built and escaped by the caller (a button is markup); filtered again at the echo.
				echo '<div class="gg-courses-card__actions">' . wp_kses( $actions_html, Kses::allowed() ) . '</div>';
			}

			echo '</header>';
		}

		if ( '' !== $help ) {
			printf( '<p class="gg-card__help">%s</p>', esc_html( $help ) );
		}
	}

	/**
	 * Closes a card opened with {@see card_open()}.
	 */
	public static function card_close(): void {
		echo '</section>';
	}

	/**
	 * A status pill.
	 *
	 * 🔑 Echoed, not returned. A helper that returns escaped markup is safe
	 * and reads as unescaped at every `printf( '%s', Ui::badge() )` — exactly
	 * the shape wp.org's automated pass flags. Echoing here makes the escape
	 * and the output the same statement.
	 *
	 * @param string $label   Plain text.
	 * @param string $variant success | warning | error | info | neutral | muted | accent | violet.
	 */
	public static function badge( string $label, string $variant = 'neutral' ): void {
		printf(
			'<span class="gg-badge gg-badge--%s">%s</span>',
			esc_attr( $variant ),
			esc_html( $label )
		);
	}

	/**
	 * An inline banner — for state that belongs to a section, not the page.
	 *
	 * A warning or error is `role="alert"`, the rest `role="status"`, so a
	 * screen reader announces a change of state the way core's `components.md`
	 * asks.
	 *
	 * @param string $message Plain text.
	 * @param string $variant success | warning | error | info.
	 * @param string $title   Short lead-in, announced first.
	 */
	public static function banner( string $message, string $variant = 'info', string $title = '' ): void {
		printf(
			'<div class="gg-banner gg-banner--%1$s" role="%2$s"><div class="gg-banner__body">%3$s%4$s</div></div>',
			esc_attr( $variant ),
			in_array( $variant, array( 'warning', 'error' ), true ) ? 'alert' : 'status',
			'' !== $title ? '<strong class="gg-banner__title">' . esc_html( $title ) . '</strong>' : '',
			esc_html( $message )
		);
	}

	/**
	 * The nothing-here-yet state, with the way out of it.
	 *
	 * @param string $title        Plain text.
	 * @param string $description  Plain text.
	 * @param string $actions_html Already-escaped markup, usually one button.
	 * @param bool   $compact      Inline variant, for an empty card body.
	 */
	public static function empty_state( string $title, string $description = '', string $actions_html = '', bool $compact = false ): void {
		printf( '<div class="gg-empty-state%s">', $compact ? ' gg-empty-state--compact' : '' );
		printf( '<h3 class="gg-empty-state__title">%s</h3>', esc_html( $title ) );

		if ( '' !== $description ) {
			printf( '<p class="gg-empty-state__description">%s</p>', esc_html( $description ) );
		}

		if ( '' !== $actions_html ) {
			echo '<div class="gg-empty-state__actions">' . wp_kses( $actions_html, Kses::allowed() ) . '</div>';
		}

		echo '</div>';
	}

	/**
	 * Opens a collapsible panel. Pair with {@see panel_close()}.
	 *
	 * `<details>`/`<summary>`, for the reason the lesson player's nav modules
	 * are (CLAUDE.md, 1.18.0): collapsing works with no JS at all and the
	 * keyboard and screen-reader behaviour comes from the platform.
	 *
	 * @param string   $title Heading.
	 * @param int|null $count Shown beside the title when known.
	 * @param bool     $open  Expanded on load.
	 * @param string   $key   Stable id, for a script that remembers open state.
	 */
	public static function panel_open( string $title, ?int $count = null, bool $open = false, string $key = '' ): void {
		printf(
			'<details class="gg-courses-panel"%s%s><summary><h3 class="gg-courses-panel__title">%s</h3>',
			'' !== $key ? sprintf( ' id="gg-courses-panel-%1$s" data-panel="%1$s"', esc_attr( $key ) ) : '',
			$open ? ' open' : '',
			esc_html( $title )
		);

		if ( null !== $count ) {
			printf( '<span class="gg-courses-panel__count">%s</span>', esc_html( number_format_i18n( $count ) ) );
		}

		echo '</summary><div class="gg-courses-panel__body">';
	}

	/**
	 * Closes a panel opened with {@see panel_open()}.
	 */
	public static function panel_close(): void {
		echo '</div></details>';
	}

	/**
	 * Opens a table. Pair with {@see table_close()}.
	 *
	 * ⚠ Not `widefat striped`. That markup is WP's list-table vocabulary, and
	 * it is what makes a purpose-built screen read as a settings page; these
	 * rows are ours and sit inside a card. `AdminComponentParityTest` fails
	 * the build if a screen reaches for it again.
	 *
	 * @param array<int, string> $headings Column headings; '' for an unlabelled column.
	 */
	public static function table_open( array $headings ): void {
		echo '<div class="gg-courses-table__scroll"><table class="gg-courses-table"><thead><tr>';

		foreach ( $headings as $heading ) {
			printf( '<th scope="col">%s</th>', esc_html( $heading ) );
		}

		echo '</tr></thead><tbody>';
	}

	/**
	 * Closes a table opened with {@see table_open()}.
	 */
	public static function table_close(): void {
		echo '</tbody></table></div>';
	}

	/**
	 * Opens a banner whose body is markup — a list, usually. Pair with
	 * {@see banner_close()}.
	 *
	 * ⚠ Exists because {@see banner()} takes plain text, and the import
	 * screen's warnings are a `<ul>`. Without this the screen hand-wrote the
	 * banner markup beside the helper that owns it, and hardcoded
	 * `role="alert"` rather than deriving it from the variant — a second copy
	 * of the accessibility rule, free to drift from the first.
	 *
	 * @param string $variant success | warning | error | info.
	 * @param string $title   Short lead-in, announced first.
	 */
	public static function banner_open( string $variant = 'info', string $title = '' ): void {
		printf(
			'<div class="gg-banner gg-banner--%1$s" role="%2$s"><div class="gg-banner__body">%3$s',
			esc_attr( $variant ),
			in_array( $variant, array( 'warning', 'error' ), true ) ? 'alert' : 'status',
			'' !== $title ? '<strong class="gg-banner__title">' . esc_html( $title ) . '</strong>' : ''
		);
	}

	/**
	 * Closes a banner opened with {@see banner_open()}.
	 */
	public static function banner_close(): void {
		echo '</div></div>';
	}

	/**
	 * Muted secondary text — a course under a lesson, a date under a name.
	 * Echoed, for the reason {@see badge()} is.
	 *
	 * @param string $text Plain text.
	 */
	public static function muted( string $text ): void {
		printf( '<span class="gg-courses-muted">%s</span>', esc_html( $text ) );
	}
}
