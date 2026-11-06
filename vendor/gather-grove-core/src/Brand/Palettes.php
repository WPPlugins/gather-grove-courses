<?php
/**
 * The canonical Gather Grove named brand palettes.
 *
 * @package GatherGrove\Core
 */

declare(strict_types=1);

namespace GatherGrove\Core\Brand;

defined( 'ABSPATH' ) || exit;

/**
 * The four canonical Gather Grove palettes — Grove (default), Stone, River,
 * Hearth — as the single source any GG plugin consumes (ADR 0001 payload 3b).
 * It replaces the two former per-plugin copies that mirrored the same hexes:
 * Booking's `Admin\Brand\Palettes` (the studio-brand *setting* model, flat
 * `gather_grove_style` keys) and Forms' `PalettePresets` (the *render* model,
 * categorized `--gg-color-*` tokens + compose-mode).
 *
 * **Canonical store = categorized tokens** (the superset, verified WCAG 2.2 AA
 * + matching `tokens/palettes.md`). The flat `gather_grove_style` keys Booking's
 * Brand tab writes are a PROJECTION via {@see FLAT_MAP} — the inverse of
 * `StyleBridge::KEY_MAP`'s brand+neutral subset — so the two shapes can never
 * drift again.
 *
 * **Themed scope:** a palette re-themes the BRAND + NEUTRAL tokens only —
 * `primary` (+ derived `primary-strong`/`primary-soft`), `secondary`, `accent`
 * (+ `accent-soft`), `text`, `text-muted`, `background`, `border`. The SEMANTIC
 * tokens (`success`/`error`/`warning`) are deliberately NOT emitted — they carry
 * meaning, not brand, and stay constant across palettes.
 */
final class Palettes {

	/**
	 * The sentinel for "no preset" — inherit the studio brand / global cascade.
	 * In this mode a render surface COMPOSES with the host (Elementor Kit +
	 * globals → studio brand → GG fallback): the Kit-armor steps aside.
	 */
	public const INHERIT = 'inherit';

	/**
	 * "Gather Grove default" appearance — the calm GG look without a specific
	 * brand-colour override. Emits NO colour vars (colours still cascade from the
	 * studio brand / GG fallback) but, unlike INHERIT, it IS styled — it turns the
	 * Kit-armor ON so the GG button/field design wins over the host Kit.
	 */
	public const GG_DEFAULT = 'gather-grove';

	/** Default palette slug — the canonical Gather Grove (Grove) theme. */
	public const DEFAULT_SLUG = 'grove';

	/**
	 * The flat `gather_grove_style` keys a palette writes, in render/baked order.
	 * Booking's Brand tab uses these flat names; {@see colors()} projects to them.
	 *
	 * @var list<string>
	 */
	public const THEMED_KEYS = array( 'primary', 'primary_dark', 'accent', 'background', 'text', 'text_light', 'border' );

	/**
	 * The subset of themed keys that are also Elementor 4 brand Variables —
	 * synced when a palette is applied on a Variables-capable site. Excludes
	 * `text_light` + `border` (no Variable counterpart).
	 *
	 * @var list<string>
	 */
	public const VARIABLE_KEYS = array( 'primary', 'primary_dark', 'accent', 'background', 'text' );

	/**
	 * Flat `gather_grove_style` key => canonical categorized token name. Drives
	 * {@see colors()} / {@see variable_values()} / {@see match()}. Note
	 * `primary_dark` is the SECONDARY brand colour (Booking's historical flat
	 * name) → `color-secondary`; the inverse of `StyleBridge::KEY_MAP`'s
	 * brand+neutral subset.
	 *
	 * @var array<string, string>
	 */
	private const FLAT_MAP = array(
		'primary'      => 'color-primary',
		'primary_dark' => 'color-secondary',
		'accent'       => 'color-accent',
		'background'   => 'color-background',
		'text'         => 'color-text',
		'text_light'   => 'color-text-muted',
		'border'       => 'color-border',
	);

	/**
	 * slug => [ label, mood, tokens => [ categorized name => hex ] ]. Categorized
	 * names are WITHOUT the `--gg-` prefix. Mirrors `tokens/palettes.md`.
	 *
	 * @var array<string, array{label: string, mood: string, tokens: array<string, string>}>
	 */
	/**
	 * The label every preset's primary fill takes: `--gg-color-text-inverse`'s
	 * value. Each preset primary clears AA against it ({@see inline_vars()}).
	 */
	public const ON_PRIMARY = '#fefaf7';

	private const PALETTES = array(
		'grove'  => array(
			'label'  => 'Grove',
			'mood'   => 'Sunlit, calm, intentional — the canonical Gather Grove feel.',
			'tokens' => array(
				'color-primary'        => '#254032',
				'color-primary-strong' => '#1a2e1a',
				'color-primary-soft'   => '#e8efe5',
				'color-secondary'      => '#8eb18c',
				'color-accent'         => '#c4a484',
				'color-accent-soft'    => '#f5ede0',
				'color-text'           => '#2c2a26',
				'color-text-muted'     => '#6b675f',
				'color-background'     => '#fefaf7',
				'color-border'         => '#e8e3d8',
			),
		),
		'stone'  => array(
			'label'  => 'Stone',
			'mood'   => 'Quiet, architectural, considered — pebble, slate, sandstone.',
			'tokens' => array(
				'color-primary'        => '#3f4b54',
				'color-primary-strong' => '#2c353c',
				'color-primary-soft'   => '#e9ecef',
				'color-secondary'      => '#8a98a3',
				'color-accent'         => '#b8a48b',
				'color-accent-soft'    => '#f0eae2',
				'color-text'           => '#26292d',
				'color-text-muted'     => '#646a70',
				'color-background'     => '#f7f6f4',
				'color-border'         => '#e2e0db',
			),
		),
		'river'  => array(
			'label'  => 'River',
			'mood'   => 'Cool, fluid, restorative — soft teal, driftwood, chalk.',
			'tokens' => array(
				'color-primary'        => '#2c5a5a',
				'color-primary-strong' => '#1f4140',
				'color-primary-soft'   => '#e3efee',
				'color-secondary'      => '#7fa6a3',
				'color-accent'         => '#c2a981',
				'color-accent-soft'    => '#f1ebde',
				'color-text'           => '#233030',
				'color-text-muted'     => '#5f6f6e',
				'color-background'     => '#f7faf9',
				'color-border'         => '#dde7e5',
			),
		),
		'hearth' => array(
			'label'  => 'Hearth',
			'mood'   => 'Warm, grounded, intimate — terracotta, cream, warm brown.',
			'tokens' => array(
				'color-primary'        => '#6e3f2e',
				'color-primary-strong' => '#532e21',
				'color-primary-soft'   => '#f1e3da',
				'color-secondary'      => '#c98a6b',
				'color-accent'         => '#d4774e',
				'color-accent-soft'    => '#f8e6da',
				'color-text'           => '#2f261f',
				'color-text-muted'     => '#6f6258',
				'color-background'     => '#fdf6ef',
				'color-border'         => '#ece0d3',
			),
		),
	);

	// ---------------------------------------------------------------------------
	// Metadata / identity.
	// ---------------------------------------------------------------------------

	/**
	 * The preset slugs, in canonical (display) order.
	 *
	 * @return list<string>
	 */
	public static function keys(): array {
		return array_keys( self::PALETTES );
	}

	/**
	 * Alias of {@see keys()} — Booking's historical name.
	 *
	 * @return list<string>
	 */
	public static function slugs(): array {
		return self::keys();
	}

	/** Whether the key names a real preset (excludes INHERIT / GG_DEFAULT / unknowns). */
	public static function has( string $key ): bool {
		return isset( self::PALETTES[ $key ] );
	}

	/** Alias of {@see has()} — Booking's historical name. */
	public static function exists( string $key ): bool {
		return self::has( $key );
	}

	/** Human label for a preset, or '' for an unknown key. */
	public static function label( string $key ): string {
		return self::PALETTES[ $key ]['label'] ?? '';
	}

	/** One-line mood description for a preset, or '' for an unknown key. */
	public static function mood( string $key ): string {
		return self::PALETTES[ $key ]['mood'] ?? '';
	}

	/**
	 * Every palette, in display order, as `slug => [label, mood, colors(flat)]`
	 * — the shape Booking's Brand picker iterates.
	 *
	 * @return array<string, array{label: string, mood: string, colors: array<string, string>}>
	 */
	public static function all(): array {
		$out = array();
		foreach ( self::PALETTES as $slug => $cfg ) {
			$out[ $slug ] = array(
				'label'  => $cfg['label'],
				'mood'   => $cfg['mood'],
				'colors' => self::colors( $slug ),
			);
		}
		return $out;
	}

	// ---------------------------------------------------------------------------
	// Token projections — categorized (render) + flat (setting).
	// ---------------------------------------------------------------------------

	/**
	 * The brand+neutral categorized `--gg-color-*` map for a preset (name => hex,
	 * no `--gg-` prefix), or [] for an unknown key / INHERIT / GG_DEFAULT.
	 *
	 * @return array<string, string>
	 */
	public static function tokens( string $key ): array {
		return self::PALETTES[ $key ]['tokens'] ?? array();
	}

	/**
	 * The flat `gather_grove_style` key => hex map for a palette (the 7 brand +
	 * neutral fields Booking's Brand tab writes). Empty array for an unknown slug.
	 *
	 * @return array<string, string>
	 */
	public static function colors( string $slug ): array {
		$tokens = self::tokens( $slug );
		if ( array() === $tokens ) {
			return array();
		}

		$out = array();
		foreach ( self::FLAT_MAP as $flat => $canonical ) {
			if ( isset( $tokens[ $canonical ] ) ) {
				$out[ $flat ] = $tokens[ $canonical ];
			}
		}
		return $out;
	}

	/**
	 * The subset of palette colors that map to Elementor 4 brand Variables
	 * (primary / secondary / accent / background / text). Empty for unknown slug.
	 *
	 * @return array<string, string>
	 */
	public static function variable_values( string $slug ): array {
		$colors = self::colors( $slug );
		if ( array() === $colors ) {
			return array();
		}

		$out = array();
		foreach ( self::VARIABLE_KEYS as $key ) {
			if ( isset( $colors[ $key ] ) ) {
				$out[ $key ] = $colors[ $key ];
			}
		}
		return $out;
	}

	/**
	 * Detects whether a stored `gather_grove_style` array exactly matches a
	 * palette's themed (flat) values — i.e. unmodified. Returns the matching slug,
	 * or '' when the values diverge from every palette (hand-tuned, or none set).
	 *
	 * @param array<string, mixed> $stored
	 */
	public static function match( array $stored ): string {
		foreach ( self::PALETTES as $slug => $_cfg ) {
			$matches = true;
			foreach ( self::colors( $slug ) as $key => $hex ) {
				$have = isset( $stored[ $key ] ) ? strtolower( trim( (string) $stored[ $key ] ) ) : '';
				if ( $have !== strtolower( $hex ) ) {
					$matches = false;
					break;
				}
			}
			if ( $matches ) {
				return $slug;
			}
		}
		return '';
	}

	// ---------------------------------------------------------------------------
	// Render / compose-mode.
	// ---------------------------------------------------------------------------

	/**
	 * Resolve the effective preset for a render: a valid per-placement override
	 * wins, else the form's `settings.palette`, else null (inherit). Returns a
	 * real preset key (or GG_DEFAULT) or null — never INHERIT/unknown.
	 *
	 * @param string|null          $override Per-placement override (Elementor/block), if any.
	 * @param array<string, mixed> $settings The form's settings array.
	 */
	public static function resolve( ?string $override, array $settings ): ?string {
		$override = is_string( $override ) ? $override : '';
		if ( self::is_choice( $override ) ) {
			return $override;
		}
		$form_palette = isset( $settings['palette'] ) ? (string) $settings['palette'] : '';
		if ( self::is_choice( $form_palette ) ) {
			return $form_palette;
		}
		return null;
	}

	/**
	 * Whether the value names a real styling choice (a named preset OR the GG
	 * default) — anything that turns the GG look ON. Excludes INHERIT + unknowns.
	 */
	public static function is_choice( string $key ): bool {
		return self::has( $key ) || self::GG_DEFAULT === $key;
	}

	/**
	 * Is this placement GG-styled ({@see resolve()} returns a real choice, not
	 * inherit)? Drives the consumer's wrapper marker that gates the Kit-armor.
	 *
	 * @param array<string, mixed> $settings The form's settings array.
	 */
	public static function is_styled( ?string $override, array $settings ): bool {
		return null !== self::resolve( $override, $settings );
	}

	/**
	 * The CSS custom-property declarations for a preset (no selector), e.g.
	 * `--gg-color-primary: #254032; --gg-color-secondary: #8eb18c; …`. Returns ''
	 * for an unknown key / INHERIT / GG_DEFAULT (callers emit nothing → clean
	 * fall-through to the cascade).
	 */
	public static function inline_vars( string $key ): string {
		$tokens = self::tokens( $key );
		if ( array() === $tokens ) {
			return '';
		}
		$rules = array();
		foreach ( $tokens as $name => $value ) {
			$rules[] = sprintf( '--gg-%s: %s;', $name, $value );
		}

		// 🚨 A preset re-scopes --gg-color-primary on its element, so it must
		// re-scope the primary's LABEL too. Without this, a site whose own
		// primary is light (StyleBridge emits a dark --gg-color-on-primary at
		// :root, core#136) would hand that dark ink down onto this preset's
		// dark fill. Every preset's primary is dark — pinned by
		// PalettesTest — so its label is the pale one.
		$rules[] = sprintf( '--gg-color-on-primary: %s;', self::ON_PRIMARY );

		return implode( ' ', $rules );
	}

	/**
	 * A ready-to-interpolate ` style="…"` attribute (LEADING SPACE included) for
	 * a preset, fully escaped, or '' for an unknown key / INHERIT / GG_DEFAULT.
	 * Renderers drop this on the form wrapper so the palette is scoped to the form.
	 */
	public static function style_attr( ?string $key ): string {
		$vars = self::inline_vars( is_string( $key ) ? $key : '' );
		if ( '' === $vars ) {
			return '';
		}
		return ' style="' . esc_attr( $vars ) . '"';
	}

	/**
	 * A localizable catalog for builder / block / widget pickers: each preset's
	 * key, label, and four representative swatches. Presentation-only.
	 *
	 * @return list<array{key: string, label: string, swatches: array<string, string>}>
	 */
	public static function catalog(): array {
		$catalog = array();
		foreach ( self::PALETTES as $key => $palette ) {
			$tokens    = $palette['tokens'];
			$catalog[] = array(
				'key'      => $key,
				'label'    => $palette['label'],
				'swatches' => array(
					'primary'    => $tokens['color-primary'],
					'secondary'  => $tokens['color-secondary'],
					'accent'     => $tokens['color-accent'],
					'background' => $tokens['color-background'],
				),
			);
		}
		return $catalog;
	}
}
