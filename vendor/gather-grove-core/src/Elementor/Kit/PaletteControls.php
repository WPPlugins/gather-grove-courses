<?php
/**
 * Per-placement brand-palette control + render helper for GG Elementor widgets.
 *
 * @package GatherGrove\Core
 */

declare(strict_types=1);

namespace GatherGrove\Core\Elementor\Kit;

defined( 'ABSPATH' ) || exit;

use Elementor\Controls_Manager;
use GatherGrove\Core\Brand\Palettes;

/**
 * The reusable compose-mode seam (ADR 0001 payload 3c). Lets any GG widget offer
 * the per-placement appearance choice Forms pioneered — Inherit (compose with the
 * host Elementor Kit / studio brand), Gather Grove default (the GG look, no brand
 * override), or a named palette (Grove / Stone / River / Hearth) — without each
 * plugin re-implementing the control + render plumbing.
 *
 * Composed into a widget as a trait (sibling of the other Kit control-builders);
 * the methods are protected and called via `$this->`. The control method touches
 * Elementor only in its body, so the trait ships inert without Elementor. The
 * render helper is pure PHP (no Elementor) and delegates the actual decision to
 * {@see Palettes}.
 *
 * Render usage — the wrapper-opener seam (preferred; bakes the palette in once
 * for EVERY render path, so editor previews / empty + error states / static
 * fragment bodies never drift out of palette coverage):
 *   echo $this->gg_widget_wrapper_open( $settings, array(
 *       'base'   => 'gg-booking-widget-inner my-widget',
 *       'marker' => 'gg-booking--gg',
 *   ) );
 *   // … widget body …
 *   echo '</div>';
 *
 * The seam is `static` so render paths with no widget instance (REST / modal
 * fragments rendered from a `static` method) call it as `self::gg_widget_wrapper_open()`
 * with the same result. The lower-level {@see gg_palette_wrapper()} stays for the
 * rare site that needs the class/style PARTS rather than a built open tag.
 *
 * The marker class is passed by the consumer (e.g. `gg-booking--gg`) so each
 * plugin's future Kit-armor CSS stays scoped to its own widgets; the injected
 * `--gg-color-*` vars recolour the widget through its existing `var(--gg-color-*)`
 * cascade with no armor required.
 */
trait PaletteControls {

	/**
	 * Registers the palette SELECT (Inherit / Gather Grove default / the four
	 * named palettes). Call inside a `start_controls_section()` like the other
	 * Kit builders.
	 *
	 * @param array<string, string> $args Optional overrides: `key` (control id,
	 *                                     default `gg_palette`), `label`,
	 *                                     `description`.
	 */
	protected function gg_register_palette_control( array $args = array() ): void {
		$options = array(
			Palettes::INHERIT    => __( 'Inherit (page / studio brand)', 'gather-grove-core' ),
			Palettes::GG_DEFAULT => __( 'Gather Grove default', 'gather-grove-core' ),
		);
		foreach ( Palettes::catalog() as $preset ) {
			$options[ (string) $preset['key'] ] = (string) $preset['label'];
		}

		$this->add_control(
			$args['key'] ?? 'gg_palette',
			array(
				'label'       => $args['label'] ?? __( 'Palette', 'gather-grove-core' ),
				'type'        => Controls_Manager::SELECT,
				'options'     => $options,
				'default'     => Palettes::INHERIT,
				'label_block' => true,
				'description' => $args['description'] ?? __(
					'Inherit the page brand, use the Gather Grove default, or apply a named palette to this widget.',
					'gather-grove-core'
				),
			)
		);
	}

	/**
	 * Resolves a widget's saved palette setting into the wrapper bits a render
	 * needs: a marker `class` suffix (present only when the placement is GG-styled)
	 * and an inline `style` attribute carrying the palette's `--gg-color-*` vars
	 * (empty for Inherit / Gather Grove default).
	 *
	 * @param array<string, mixed> $settings     The widget's Elementor settings.
	 * @param string               $marker_class The plugin's wrapper marker (e.g. `gg-booking--gg`).
	 * @param string               $key          The control id ({@see gg_register_palette_control()}).
	 *
	 * @return array{class: string, style: string} `class` has a LEADING SPACE when
	 *         set; `style` is a full ` style="…"` attribute (leading space) or ''.
	 */
	protected function gg_palette_wrapper( array $settings, string $marker_class, string $key = 'gg_palette' ): array {
		$parts = self::gg_palette_parts( $settings, $marker_class, $key );

		return array(
			// Back-compat: this helper has always returned the marker with a
			// LEADING SPACE (callers concatenate it onto a class string + trim).
			'class' => '' !== $parts['class'] ? ' ' . $parts['class'] : '',
			'style' => $parts['style'],
		);
	}

	/**
	 * Builds a widget's outer wrapper open tag with the per-placement palette
	 * baked in ONCE: the always-present base class(es), any extra (state /
	 * variant) classes, the marker class (only when a palette is chosen), the
	 * inline `--gg-color-*` vars, and any extra attributes. Returns the full
	 * `<tag …>` open tag string so it composes with `echo`, `sprintf()`, or
	 * concatenation.
	 *
	 * This is THE seam every render path should use instead of hand-rolling the
	 * wrapper `<div>` — so editor previews, empty / error states, and `static`
	 * fragment bodies all carry the same palette / marker as the main render,
	 * with no per-site threading. `static` so render paths with no widget
	 * instance can call it as `self::gg_widget_wrapper_open()`.
	 *
	 * @param array<string, mixed> $settings The widget's Elementor settings.
	 * @param array{
	 *     base?: string, extra?: string, marker?: string, key?: string,
	 *     attrs?: string, palette?: bool, tag?: string
	 * } $opts {
	 *     @type string $base         Always-present wrapper class(es). Default ''.
	 *     @type string $extra        Extra classes (state / variant), caller-trusted (NOT escaped here — pass plain tokens). Default ''.
	 *     @type string $marker       Marker class added only when a palette is chosen (e.g. `gg-booking--gg`). Default ''.
	 *     @type string $key          Palette control id. Default `gg_palette`.
	 *     @type string $attrs        Extra attributes, ALREADY ESCAPED, each with a leading space (e.g. ` id="x" data-y="z"`). Default ''.
	 *     @type bool   $palette      Resolve + apply the palette. Default true; pass false for a nested / non-outer div that should share the base class but carry no palette of its own.
	 *     @type string $tag          Wrapper tag name. Default `div`.
	 * }
	 *
	 * @return string The `<tag …>` open tag.
	 */
	protected static function gg_widget_wrapper_open( array $settings, array $opts = array() ): string {
		$base   = trim( (string) ( $opts['base'] ?? '' ) );
		$extra  = trim( (string) ( $opts['extra'] ?? '' ) );
		$marker = (string) ( $opts['marker'] ?? '' );
		$attrs  = (string) ( $opts['attrs'] ?? '' );
		$tag    = (string) ( $opts['tag'] ?? 'div' );

		$apply_palette = ( $opts['palette'] ?? true ) && '' !== $marker;

		$parts = $apply_palette
			? self::gg_palette_parts( $settings, $marker, (string) ( $opts['key'] ?? 'gg_palette' ) )
			: array(
				'class' => '',
				'style' => '',
			);

		$tokens = array();
		foreach ( array( $base, $extra, $parts['class'] ) as $chunk ) {
			$chunk = trim( (string) $chunk );
			if ( '' !== $chunk ) {
				$tokens[] = $chunk;
			}
		}

		return '<' . $tag . ' class="' . esc_attr( implode( ' ', $tokens ) ) . '"' . $attrs . $parts['style'] . '>';
	}

	/**
	 * Resolves a palette setting into its raw wrapper parts: the marker `class`
	 * (NO leading space — empty when the placement is not GG-styled) and the
	 * inline ` style="…"` attribute carrying the palette's `--gg-color-*` vars
	 * (empty for Inherit / Gather Grove default). Shared by {@see gg_palette_wrapper()}
	 * and {@see gg_widget_wrapper_open()}; `static` so the instance-free render
	 * paths can use it. The actual decision is delegated to {@see Palettes}.
	 *
	 * @param array<string, mixed> $settings     The widget's Elementor settings.
	 * @param string               $marker_class The plugin's wrapper marker.
	 * @param string               $key          The control id.
	 *
	 * @return array{class: string, style: string}
	 */
	protected static function gg_palette_parts( array $settings, string $marker_class, string $key = 'gg_palette' ): array {
		$value  = isset( $settings[ $key ] ) ? (string) $settings[ $key ] : '';
		$choice = Palettes::resolve( $value, array() );

		if ( null === $choice ) {
			return array(
				'class' => '',
				'style' => '',
			);
		}

		$vars = Palettes::inline_vars( $choice );

		return array(
			'class' => $marker_class,
			'style' => '' !== $vars ? ' style="' . esc_attr( $vars ) . '"' : '',
		);
	}
}
