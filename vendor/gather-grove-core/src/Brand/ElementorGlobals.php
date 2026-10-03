<?php
/**
 * Reads the active Elementor kit's globals and emits them as CSS variables.
 *
 * @package GatherGrove\Core
 */

declare(strict_types=1);

namespace GatherGrove\Core\Brand;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the active Elementor kit's global colors and typography and emits them
 * as `--e-global-color-*` / `--e-global-typography-*` CSS variables — the §7
 * brand-cascade tier-2 source (ADR 0001). Context-agnostic: the kit lookup works
 * in admin too. Booking's former front-end-only `Frontend::inject_elementor_globals()`
 * is now a thin wrapper over this (it owns only the stylesheet handle + enqueue);
 * its "untouched kit" guard converged into {@see active_kit()} here.
 *
 * Cascade order is the CALLER's responsibility (later rules win):
 *
 *   plugin stylesheet            (defines --gg-color-* as `var(--e-global-*, hex)`)
 *     → ElementorGlobals::inline_css()  (fills in --e-global-* from the active kit)
 *       → StyleBridge::inline_css()     (fills in --gg-color-* studio overrides)
 *
 * so studio overrides beat Elementor globals, which beat the stylesheet's hex
 * fallbacks. Returns '' when Elementor isn't loaded or no kit is configured.
 */
final class ElementorGlobals {

	/**
	 * The inline `<style>` body — a `:root { … }` block of `--e-global-*`
	 * declarations for every system + custom color and typography entry on the
	 * active kit. '' when Elementor isn't loaded or no kit is configured.
	 */
	/**
	 * The kit's colours as RESOLVED HEX, keyed by Elementor's slot id.
	 *
	 * 🚨 **`inline_css()` cannot serve email, and that is not a detail.** It
	 * emits `--e-global-color-*` custom properties, which work on the front end
	 * for exactly one reason: a browser resolves `var()`. **No email client
	 * does** — Outlook has no concept of custom properties and Gmail strips
	 * them — so an email that inherited the Elementor tier through CSS would
	 * inherit nothing at all and silently fall back.
	 *
	 * That is precisely what happened. `ecosystem-conventions.md` documents the
	 * cascade as *studio brand → Elementor global → Gather Grove default*, and
	 * the front end really does honour all three. Email only ever consulted the
	 * first and the last, because the middle tier existed solely as CSS. A
	 * studio whose whole site was coral sent deep-forest-green newsletters and
	 * nothing anywhere reported a problem.
	 *
	 * 🔑 So the middle tier has to be readable as VALUES, in PHP, by anything
	 * that renders without a browser. That is this method.
	 *
	 * @return array<string, string> e.g. `[ 'primary' => '#F16B71', 'secondary' => '#E89B1F' ]`.
	 */
	public static function colors(): array {
		$kit = self::active_kit();

		if ( null === $kit ) {
			return array();
		}

		$settings = method_exists( $kit, 'get_settings_for_display' )
			? (array) $kit->get_settings_for_display()
			: array();

		$out = array();

		foreach ( array( 'system_colors', 'custom_colors' ) as $bucket ) {
			foreach ( (array) ( $settings[ $bucket ] ?? array() ) as $entry ) {
				if ( ! is_array( $entry ) ) {
					continue;
				}

				$id  = self::sanitize_id( (string) ( $entry['_id'] ?? '' ) );
				$hex = self::sanitize_hex( (string) ( $entry['color'] ?? '' ) );

				// ⚠ System colours are read first and not overwritten by a
				// custom colour that happens to share an id. `primary` means
				// the kit's primary.
				if ( '' !== $id && '' !== $hex && ! isset( $out[ $id ] ) ) {
					$out[ $id ] = $hex;
				}
			}
		}

		return $out;
	}

	/**
	 * The kit's typography as FAMILY NAMES, keyed by Elementor's slot id.
	 *
	 * 🔑 The counterpart of {@see colors()}, and it exists for the same reason:
	 * `inline_css()` emits `--e-global-typography-*` custom properties that
	 * no mail client resolves, so "the Elementor global fonts do not work in the
	 * emails" was a report about a bridge that was CSS-only. This returns the
	 * family a studio chose (`Playfair Display`, `Open Sans`) so an email
	 * consumer can import it for the mail clients that load web fonts and pair it
	 * with a web-safe stack for the ones that do not.
	 *
	 * ⚠ A family name, not a stack. Elementor stores the bare name and the
	 * caller decides the fallback; guessing serif-versus-sans from a name is
	 * a heuristic that belongs beside the choice, not here.
	 *
	 * @return array<string, string> e.g. `[ 'primary' => 'Playfair Display', 'text' => 'Open Sans' ]`.
	 */
	public static function typography(): array {
		$kit = self::active_kit();

		if ( null === $kit ) {
			return array();
		}

		$settings = method_exists( $kit, 'get_settings_for_display' )
			? (array) $kit->get_settings_for_display()
			: array();

		$out = array();

		foreach ( array( 'system_typography', 'custom_typography' ) as $bucket ) {
			foreach ( (array) ( $settings[ $bucket ] ?? array() ) as $entry ) {
				if ( ! is_array( $entry ) ) {
					continue;
				}

				$id     = self::sanitize_id( (string) ( $entry['_id'] ?? '' ) );
				$family = self::sanitize_family( (string) ( $entry['typography_font_family'] ?? '' ) );

				// ⚠ System slots first, never overwritten by a custom entry
				// sharing an id — the same rule `colors()` keeps.
				if ( '' !== $id && '' !== $family && ! isset( $out[ $id ] ) ) {
					$out[ $id ] = $family;
				}
			}
		}

		return $out;
	}

	/**
	 * A family name as letters, digits and spaces — what a Google Fonts URL
	 * and a `font-family` declaration can both carry safely.
	 */
	private static function sanitize_family( string $family ): string {
		$family = (string) preg_replace( '/[^A-Za-z0-9 ]/', '', $family );

		return trim( (string) preg_replace( '/\s+/', ' ', $family ) );
	}

	public static function inline_css(): string {
		$kit = self::active_kit();
		if ( null === $kit ) {
			return '';
		}
		$settings = method_exists( $kit, 'get_settings_for_display' )
			? (array) $kit->get_settings_for_display()
			: array();
		if ( array() === $settings ) {
			return '';
		}

		$rules = array();

		foreach ( array( 'system_colors', 'custom_colors' ) as $bucket ) {
			foreach ( (array) ( $settings[ $bucket ] ?? array() ) as $entry ) {
				if ( ! is_array( $entry ) ) {
					continue;
				}
				$id  = self::sanitize_id( (string) ( $entry['_id'] ?? '' ) );
				$hex = self::sanitize_hex( (string) ( $entry['color'] ?? '' ) );
				if ( '' === $id || '' === $hex ) {
					continue;
				}
				$rules[] = sprintf( '--e-global-color-%s: %s;', $id, $hex );
			}
		}

		foreach ( array( 'system_typography', 'custom_typography' ) as $bucket ) {
			foreach ( (array) ( $settings[ $bucket ] ?? array() ) as $entry ) {
				if ( ! is_array( $entry ) ) {
					continue;
				}
				$id     = self::sanitize_id( (string) ( $entry['_id'] ?? '' ) );
				$family = trim( (string) ( $entry['typography_font_family'] ?? '' ) );
				$weight = trim( (string) ( $entry['typography_font_weight'] ?? '' ) );
				if ( '' === $id ) {
					continue;
				}
				if ( '' !== $family ) {
					$rules[] = sprintf( '--e-global-typography-%s-font-family: %s;', $id, self::css_font_family( $family ) );
				}
				if ( '' !== $weight && ctype_digit( $weight ) ) {
					$rules[] = sprintf( '--e-global-typography-%s-font-weight: %s;', $id, $weight );
				}
			}
		}

		if ( array() === $rules ) {
			return '';
		}
		return ':root { ' . implode( ' ', $rules ) . ' }';
	}

	/**
	 * The kit's Gather Grove brand VARIABLES as resolved hex, keyed by the
	 * label with its `gg-brand-` prefix dropped.
	 *
	 * 🔑 Tier 2 of the cascade is two things on a modern site: the classic
	 * globals {@see colors()} reads, and the Elementor 4 colour Variables
	 * labelled `gg-brand-*` (Booking's "Adopt my site brand" writes them, and
	 * Elementor prints each as `--gg-brand-*`, which `tokens.css` consumes).
	 * A studio whose whole substrate arrives that way — dark background, cream
	 * text, dark cards — sets nothing in the Brand tab, so a server-side
	 * decision that only read the Brand tab could not tell the page was dark.
	 * This makes the Variable tier readable as VALUES, the same way colors()
	 * does for the globals.
	 *
	 * Soft-deleted Variables (`deleted` / `deleted_at`) are skipped, as are
	 * non-colour Variables and anything that is not a plain hex.
	 *
	 * @return array<string, string> e.g. `[ 'background' => '#1E1607', 'surface' => '#33240B' ]`.
	 */
	public static function brand_variables(): array {
		$kit = self::active_kit();

		if ( null === $kit || ! function_exists( 'get_post_meta' ) ) {
			return array();
		}

		return self::parse_brand_variables( get_post_meta( (int) $kit->get_id(), '_elementor_global_variables', true ) );
	}

	/**
	 * The storage-shape half of {@see brand_variables()}, split out so it is
	 * testable without a live kit. Reads the kit meta directly rather than
	 * Elementor's Variables service, so it works wherever the meta exists —
	 * including WP-CLI and requests where the Variables module never booted.
	 *
	 * Accepts the meta as stored (a JSON string: `{data, watermark, version}`)
	 * or already decoded, and a bare `id => variable` map.
	 *
	 * @param mixed $raw `_elementor_global_variables` post meta.
	 * @return array<string, string>
	 */
	public static function parse_brand_variables( $raw ): array {
		if ( is_string( $raw ) ) {
			$raw = json_decode( $raw, true );
		}
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$list = isset( $raw['data'] ) && is_array( $raw['data'] ) ? $raw['data'] : $raw;
		$out  = array();

		foreach ( $list as $variable ) {
			if ( ! is_array( $variable ) || ! empty( $variable['deleted'] ) || ! empty( $variable['deleted_at'] ) ) {
				continue;
			}
			if ( 'global-color-variable' !== ( $variable['type'] ?? '' ) ) {
				continue;
			}

			$label = (string) ( $variable['label'] ?? '' );
			if ( 0 !== strpos( $label, 'gg-brand-' ) ) {
				continue;
			}

			// Elementor 4 stores `{ "$$type": "color", "value": "#hex" }`; older
			// builds stored the bare string. Accept both.
			$value = $variable['value'] ?? '';
			if ( is_array( $value ) ) {
				$value = $value['value'] ?? '';
			}

			$key = self::sanitize_id( substr( $label, strlen( 'gg-brand-' ) ) );
			$hex = self::sanitize_hex( (string) $value );

			if ( '' !== $key && '' !== $hex && ! isset( $out[ $key ] ) ) {
				$out[ $key ] = $hex;
			}
		}

		return $out;
	}

	/**
	 * The active Elementor kit object, or null when Elementor isn't loaded /
	 * no kit is available.
	 */
	private static function active_kit(): ?object {
		if ( ! did_action( 'elementor/loaded' ) ) {
			return null;
		}
		if ( ! class_exists( '\\Elementor\\Plugin' ) ) {
			return null;
		}
		$plugin = \Elementor\Plugin::$instance ?? null;
		if ( null === $plugin || ! isset( $plugin->kits_manager ) ) {
			return null;
		}
		$manager = $plugin->kits_manager;
		if ( ! is_object( $manager ) || ! method_exists( $manager, 'get_active_kit_for_frontend' ) ) {
			return null;
		}
		$kit = $manager->get_active_kit_for_frontend();
		if ( ! is_object( $kit ) || ! method_exists( $kit, 'get_id' ) ) {
			return null;
		}

		// Skip an UNTOUCHED kit. Elementor's get_settings_for_display() returns its
		// hardcoded stock palette (#6EC1E4 primary blue, etc.) for a kit the studio
		// has never customized — that's not their intended brand and would silently
		// override GG defaults across every widget on a fresh install. The postmeta
		// `_elementor_page_settings` is written when Site Settings → Global Colors /
		// Global Fonts are saved; empty/absent = untouched. (Booking's former
		// front-end-only inject_elementor_globals() carried this guard; it converges
		// here so every consumer — Booking, notion-sync — inherits the protection.)
		$kit_id = (int) $kit->get_id();
		if ( $kit_id <= 0 ) {
			return null;
		}
		if ( function_exists( 'get_post_meta' ) && empty( get_post_meta( $kit_id, '_elementor_page_settings', true ) ) ) {
			return null;
		}

		return $kit;
	}

	/** Lower-cases + strips an Elementor global `_id` to `[a-z0-9_-]`. */
	private static function sanitize_id( string $id ): string {
		$id = strtolower( trim( $id ) );
		return (string) preg_replace( '/[^a-z0-9_-]/', '', $id );
	}

	/** Validates a hex colour (3/6/8 digit), preferring WP's sanitizer when present. */
	private static function sanitize_hex( string $hex ): string {
		$hex = trim( $hex );
		if ( '' === $hex ) {
			return '';
		}
		if ( function_exists( 'sanitize_hex_color' ) ) {
			$clean = sanitize_hex_color( $hex );
			return is_string( $clean ) ? $clean : '';
		}
		return 1 === preg_match( '/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/', $hex ) ? $hex : '';
	}

	/**
	 * Elementor stores font-family as a raw family name (e.g. `Open Sans`).
	 * Multi-word names are quoted; single-token names pass through unquoted so
	 * they merge with downstream stacks cleanly.
	 */
	private static function css_font_family( string $family ): string {
		// A kit is admin-written, but a family name is still a raw string on
		// its way into a `:root{}` block: nothing that could close the
		// declaration or the block gets through.
		$family = (string) preg_replace( '/[;{}\\\\"\'\r\n]|\/\*/', '', $family );
		$family = trim( preg_replace( '/\s+/u', ' ', $family ) ?? $family );
		if ( str_contains( $family, ' ' ) ) {
			return '"' . str_replace( '"', '', $family ) . '"';
		}
		return $family;
	}
}
