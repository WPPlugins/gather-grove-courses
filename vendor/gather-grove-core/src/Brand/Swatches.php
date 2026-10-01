<?php
/**
 * The colours a studio can pick from, as swatches.
 *
 * @package GatherGrove\Core
 */

declare(strict_types=1);

namespace GatherGrove\Core\Brand;

defined( 'ABSPATH' ) || exit;

/**
 * One swatch row for every colour picker in the suite.
 *
 * ## 🔑 Why this is in core
 *
 * Booking carried a curated earth-tone list in `ClassColorHelper::palette()`,
 * offered under its category and class pickers; Pulse's email design panel
 * had no swatches at all. Rob, 2026-09-06: *"can we re-use that for the swatch
 * in Pulse? Perhaps that means it goes in core for all swatches?"* Yes. The
 * data lives here, the look in `assets/css/components/swatches.css`, the
 * behaviour in `assets/js/components/swatches.js`, and a consumer renders a
 * row with {@see html()} beside any text input a colour goes into.
 *
 * ## Three groups, in the order a studio would reach for them
 *
 * 1. **The site's own colours** — the Elementor kit's globals, resolved to
 *    hex by {@see ElementorGlobals::colors()}. Present only when a kit is.
 * 2. **The Gather Grove palettes** — Grove, Stone, River and Hearth, the
 *    primary, secondary and accent of each.
 * 3. **Earth tones** — Booking's twelve, unchanged.
 *
 * ⚠ Data only. Nothing here reads or writes a setting; a swatch is a
 * suggestion, and the field it fills is still the field.
 *
 * @since 0.56.0
 */
final class Swatches {

	/**
	 * Booking's curated list, verbatim, lower-cased.
	 *
	 * @return array<string, string> hex => label.
	 */
	public static function earthtone(): array {
		return array(
			'#5c7a5c' => __( 'Forest green', 'gather-grove-core' ),
			'#3d5c3d' => __( 'Deep forest', 'gather-grove-core' ),
			'#8eb18c' => __( 'Sage', 'gather-grove-core' ),
			'#c4a484' => __( 'Warm sand', 'gather-grove-core' ),
			'#a0785a' => __( 'Terracotta', 'gather-grove-core' ),
			'#7a5c44' => __( 'Bark brown', 'gather-grove-core' ),
			'#6b8fa6' => __( 'Slate blue', 'gather-grove-core' ),
			'#4a6b7a' => __( 'Deep slate', 'gather-grove-core' ),
			'#9b7eb8' => __( 'Lavender', 'gather-grove-core' ),
			'#c4956a' => __( 'Amber', 'gather-grove-core' ),
			'#d4891a' => __( 'Saffron', 'gather-grove-core' ),
			'#5c7a6b' => __( 'Teal moss', 'gather-grove-core' ),
		);
	}

	/**
	 * The four palettes' brand colours.
	 *
	 * @return array<string, string> hex => label, e.g. `'#254032' => 'Grove primary'`.
	 */
	public static function palettes(): array {
		$out = array();

		foreach ( Palettes::slugs() as $slug ) {
			$colors = Palettes::colors( $slug );
			$label  = Palettes::label( $slug );

			foreach ( array( 'primary', 'primary_dark', 'accent' ) as $key ) {
				$hex = strtolower( (string) ( $colors[ $key ] ?? '' ) );

				if ( '' === $hex || isset( $out[ $hex ] ) ) {
					continue;
				}

				$out[ $hex ] = sprintf(
					/* translators: 1: palette name (Grove, Stone…), 2: which colour of it. */
					__( '%1$s %2$s', 'gather-grove-core' ),
					$label,
					self::role_label( $key )
				);
			}
		}

		return $out;
	}

	/**
	 * The site's Elementor globals, when there are any.
	 *
	 * @return array<string, string> hex => label.
	 */
	public static function site(): array {
		$out = array();

		foreach ( ElementorGlobals::colors() as $id => $hex ) {
			$hex = strtolower( $hex );

			if ( isset( $out[ $hex ] ) ) {
				continue;
			}

			$out[ $hex ] = ucfirst( str_replace( array( '-', '_' ), ' ', $id ) );
		}

		return $out;
	}

	/**
	 * Every group, in display order. Empty groups are left out.
	 *
	 * @return array<int, array{id: string, label: string, swatches: array<string, string>}>
	 */
	public static function groups(): array {
		$groups = array(
			array(
				'id'       => 'site',
				'label'    => __( 'Your site', 'gather-grove-core' ),
				'swatches' => self::site(),
			),
			array(
				'id'       => 'palettes',
				'label'    => __( 'Gather Grove', 'gather-grove-core' ),
				'swatches' => self::palettes(),
			),
			array(
				'id'       => 'earthtone',
				'label'    => __( 'Earth tones', 'gather-grove-core' ),
				'swatches' => self::earthtone(),
			),
		);

		return array_values(
			array_filter(
				$groups,
				static fn( array $group ): bool => array() !== $group['swatches']
			)
		);
	}

	/**
	 * The swatch row, as escaped markup, for the input with id `$input_id`.
	 *
	 * 🔑 Returned rather than echoed, unlike a screen helper, because the
	 * consumers are settings screens that build a field from several parts
	 * with `printf()`. Every value is escaped here; the caller echoes the
	 * result with a `phpcs:ignore` that says so.
	 *
	 * ## Compact
	 *
	 * 🔑 Rob, 2026-09-06, on a Sending tab that had grown three rows of dots
	 * under each of ten colours: *"I don't want it to be super busy, but do
	 * want people to be able to easily access their site brand colors."* So
	 * `$compact` shows ONLY the site's own colours inline — the ones a studio
	 * reaches for — and a "More colours" button that opens the whole library
	 * as a popover. Without a site palette the first group stands in.
	 *
	 * @param string                                                                             $input_id The id of the input a click fills.
	 * @param array<int, array{id: string, label: string, swatches: array<string, string>}>|null $groups   Defaults to {@see groups()}.
	 * @param bool                                                                               $compact  The site's colours inline, the rest behind a button.
	 */
	public static function html( string $input_id, ?array $groups = null, bool $compact = false ): string {
		$groups = $groups ?? self::groups();

		if ( array() === $groups || '' === $input_id ) {
			return '';
		}

		if ( $compact ) {
			return self::compact_html( $input_id, $groups );
		}

		$html = sprintf( '<div class="gg-swatches" data-gg-swatches-for="%s">', esc_attr( $input_id ) );

		foreach ( $groups as $group ) {
			$html .= sprintf(
				'<span class="gg-swatches__group" role="group" aria-label="%s"><span class="gg-swatches__label" aria-hidden="true">%s</span>',
				esc_attr( (string) $group['label'] ),
				esc_html( (string) $group['label'] )
			);

			foreach ( (array) $group['swatches'] as $hex => $label ) {
				$hex = strtolower( (string) $hex );

				if ( 1 !== preg_match( '/^#[0-9a-f]{6}$/', $hex ) ) {
					continue;
				}

				$html .= sprintf(
					'<button type="button" class="gg-swatch" data-gg-swatch="%1$s" title="%2$s" aria-label="%2$s" style="background-color:%1$s"></button>',
					esc_attr( $hex ),
					esc_attr( sprintf( '%s %s', (string) $label, $hex ) )
				);
			}

			$html .= '</span>';
		}

		return $html . '</div>';
	}

	/**
	 * @param array<int, array{id: string, label: string, swatches: array<string, string>}> $groups
	 */
	private static function compact_html( string $input_id, array $groups ): string {
		$inline = $groups[0]['swatches'];

		foreach ( $groups as $group ) {
			if ( 'site' === $group['id'] ) {
				$inline = $group['swatches'];
				break;
			}
		}

		$html  = sprintf( '<div class="gg-swatches gg-swatches--compact" data-gg-swatches-for="%s">', esc_attr( $input_id ) );
		$html .= '<span class="gg-swatches__inline">';

		foreach ( array_slice( $inline, 0, 8, true ) as $hex => $label ) {
			$html .= self::swatch( (string) $hex, (string) $label );
		}

		$html .= '</span>';
		$html .= sprintf(
			'<button type="button" class="gg-swatches__more" aria-expanded="false">%s</button>',
			esc_html__( 'More colours', 'gather-grove-core' )
		);
		$html .= '<div class="gg-swatches__all" hidden>';

		foreach ( $groups as $group ) {
			$html .= sprintf(
				'<span class="gg-swatches__group" role="group" aria-label="%s"><span class="gg-swatches__label" aria-hidden="true">%s</span>',
				esc_attr( (string) $group['label'] ),
				esc_html( (string) $group['label'] )
			);

			foreach ( (array) $group['swatches'] as $hex => $label ) {
				$html .= self::swatch( (string) $hex, (string) $label );
			}

			$html .= '</span>';
		}

		return $html . '</div></div>';
	}

	/** One dot, or '' for a value that is not a six-digit hex. */
	private static function swatch( string $hex, string $label ): string {
		$hex = strtolower( $hex );

		if ( 1 !== preg_match( '/^#[0-9a-f]{6}$/', $hex ) ) {
			return '';
		}

		return sprintf(
			'<button type="button" class="gg-swatch" data-gg-swatch="%1$s" title="%2$s" aria-label="%2$s" style="background-color:%1$s"></button>',
			esc_attr( $hex ),
			esc_attr( sprintf( '%s %s', $label, $hex ) )
		);
	}

	private static function role_label( string $key ): string {
		switch ( $key ) {
			case 'primary_dark':
				return __( 'secondary', 'gather-grove-core' );
			case 'accent':
				return __( 'accent', 'gather-grove-core' );
			default:
				return __( 'primary', 'gather-grove-core' );
		}
	}
}
