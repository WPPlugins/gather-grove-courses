<?php
/**
 * Canonical transactional-email style bag + resolver.
 *
 * @package GatherGrove\Core
 */

declare(strict_types=1);

namespace GatherGrove\Core\Email;

defined( 'ABSPATH' ) || exit;

/**
 * The shared style contract for Gather Grove transactional emails (the
 * "StyleBridge pattern applied to email"). Booking's `EmailSettings` is the
 * studio-facing WRITER of the {@see OPTION} option; core owns the canonical
 * {@see DEFAULTS} (so every plugin's email chrome matches) and the pure
 * {@see resolve()} merge that simple consumers (e.g. Forms) use to read the
 * same option a Booking studio already styled.
 *
 * The COUPLED resolution — brand-inheritance
 * (`auto_color`/`auto_font`), Elementor globals, the runtime studio logo URL —
 * stays in Booking's `EmailSettings::get_styles()` adapter, which layers those
 * on top of this clean tier. Colours are flat hex (email clients can't resolve
 * CSS custom properties).
 */
final class Styles {

	/**
	 * The WP option Booking's Brand/Email settings write and every consumer
	 * reads. A flat `key => value` array using the {@see DEFAULTS} keys.
	 */
	public const OPTION = 'gather_grove_email';

	/**
	 * The canonical default style bag — the Gather Grove brand palette in flat
	 * hex (mirrors `tokens/palettes.md` Grove + the Georgia stack).
	 * `button_border_radius`, `base_font_size`, `content_width`,
	 * `logo_height`, `base_line_height` and `base_paragraph_gap` are
	 * integers; the rest strings.
	 * A studio that has never customised their email styles renders with these.
	 *
	 * @var array<string, string|int>
	 */
	public const DEFAULTS = array(
		'header_bg_color'      => '#254032',
		'header_text_color'    => '#ffffff',
		'body_bg_color'        => '#fefaf7',
		'card_bg_color'        => '#f5ede0',
		'body_text_color'      => '#2c2a26',
		'link_color'           => '#254032',
		'button_bg_color'      => '#254032',
		'button_text_color'    => '#ffffff',
		'button_border_radius' => 6,
		// 🔑 Georgia since 0.56.0, Verdana before it. Rob's call once studios
		// had built real emails: a serif reads as a letter, a sans as a
		// notification, and a studio's newsletter is the former. Every Gather
		// Grove email changes together, which is the point of the default
		// living here rather than in any one plugin.
		'font_family'          => 'Georgia, "Times New Roman", serif',
		'base_font_size'       => 15,
		'footer_bg_color'      => '#fefaf7',
		'footer_text_color'    => '#6b675f',
		'footer_text'          => '',
		// 🚨 **Named here or it is dropped.** `resolve()` emits only the keys in
		// this array, so a caller passing `studio_logo_url` through watched it
		// vanish — which is why every Pulse email fell back to the studio-name
		// text while Booking's showed a logo. Booking never noticed: it builds
		// its own defaults array before calling core. See `Brand\StudioLogo`.
		'studio_logo_url'      => '',
		// 🚨 **The card's own paint, and it was a literal in the template.**
		// `card_bg_color` already existed and means something different — it is
		// the surface a BLOCK sits on, which `BlockAudit` judges contrast
		// against — while the card itself was hardcoded `#ffffff`. A dark-mode
		// preview could therefore invert every block and leave the card white,
		// which is exactly what a studio reported: "still shows the light
		// background, but the inverse colors for elements".
		//
		// ⚠ Defaults to `#ffffff`, the literal it replaces, so no existing
		// email changes by a pixel.
		'card_surface_color'   => '#ffffff',
		// ── 0.56.0: the layout, not just its colours ──────────────────────
		//
		// 🔑 Studios building real newsletters asked for five things the
		// template had as literals: the card's width, the logo's size, whether
		// the name sits beside the logo or under it, where the header's
		// contents sit, and a font that is actually theirs. Each is a key here
		// so that `resolve()` carries it, a consumer can set it, and the
		// template reads one bag rather than five constants.
		//
		// ⚠ Every default is the literal it replaces, so nothing already sent
		// changes by a pixel. `header_layout` `auto` is "logo if there is one,
		// else the name" — exactly what the template always did.
		'content_width'        => self::WIDTH_DEFAULT,
		'logo_height'          => self::LOGO_HEIGHT_DEFAULT,
		'header_layout'        => 'auto',
		'header_align'         => 'center',
		// A Google Fonts family name, or ''. When set, `Layout` imports it in
		// the head for the mail clients that load web fonts (Apple Mail, iOS Mail)
		// and `font_family` is the web-safe stack the rest fall back to.
		// ⚠ The family itself is NOT prepended to `font_family` here: the
		// template does that, so a consumer that never heard of this key
		// keeps sending the plain stack it stored.
		'web_font_family'      => '',
		// ── 0.60.0: leading, and the gap between paragraphs ────────────────
		//
		// 🔑 Two more literals that studios asked to move. `line-height:1.7`
		// was hardcoded on the body cell; the gap between the `<p>` inside
		// the body was hardcoded nowhere at all, which is worse — every
		// mail client applied its own default and no two agreed. Naming it here is
		// what makes it a decision rather than an accident.
		//
		// ⚠ Line height is stored in HUNDREDTHS as an integer — 170 is 1.7.
		// The bag round-trips through an option, a JSON document and a
		// browser form, and a float is the one value that does not survive
		// all three the same way. {@see line_height_css()} does the division.
		'base_line_height'     => self::LINE_HEIGHT_DEFAULT,
		'base_paragraph_gap'   => self::PARAGRAPH_GAP_DEFAULT,
	);

	/** The card's width when nobody has set one — the literal it replaces. */
	public const WIDTH_DEFAULT = 600;

	/**
	 * 🔑 480 is a phone with the gutters gone; 800 is where a line of body
	 * text passes ~95 characters at 15px and Outlook starts to disagree with
	 * itself about the card. Anything outside is a typo, and `Layout`
	 * clamps rather than trusting it.
	 */
	public const WIDTH_MIN = 480;
	public const WIDTH_MAX = 800;

	public const LOGO_HEIGHT_DEFAULT = 80;
	public const LOGO_HEIGHT_MIN     = 24;
	public const LOGO_HEIGHT_MAX     = 200;

	/**
	 * Body leading, in hundredths — `170` is `line-height:1.7`, the literal
	 * this replaces.
	 *
	 * 🔑 100 is text on top of itself and 250 is a poem; outside that a
	 * value is a typo, and there is no reading of "0" that means anything, so
	 * zero falls back to the default the way a width does.
	 */
	public const LINE_HEIGHT_DEFAULT = 170;
	public const LINE_HEIGHT_MIN     = 100;
	public const LINE_HEIGHT_MAX     = 250;

	/**
	 * The gap below each `<p>` in the body, in pixels.
	 *
	 * 🚨 **Zero is a REAL value here, unlike every other number in this bag.**
	 * A studio who deliberately butts two paragraphs together has said
	 * something, and {@see clamp_paragraph_gap()} must not read it as "no
	 * opinion" and hand back 16. This is the same rule Pulse's `BlockStyle`
	 * encodes as `NO_SPACING = -1` for padding — written out here because the
	 * clamp beside it (`clamp_width()`, `clamp_logo_height()`) does the
	 * opposite and is the obvious thing to copy.
	 */
	public const PARAGRAPH_GAP_DEFAULT = 16;
	public const PARAGRAPH_GAP_MIN     = 0;
	public const PARAGRAPH_GAP_MAX     = 60;

	/**
	 * How the default header arranges the studio's logo and name.
	 *
	 * @var array<int, string>
	 */
	public const HEADER_LAYOUTS = array( 'auto', 'logo', 'name', 'stacked', 'stacked_reverse', 'row', 'row_reverse' );

	/**
	 * @var array<int, string>
	 */
	public const HEADER_ALIGNS = array( 'left', 'center', 'right' );

	/**
	 * A width inside the range, or the default.
	 *
	 * @param mixed $value Whatever the bag holds.
	 */
	public static function clamp_width( $value ): int {
		$width = is_numeric( $value ) ? (int) $value : 0;

		if ( $width <= 0 ) {
			return self::WIDTH_DEFAULT;
		}

		return max( self::WIDTH_MIN, min( self::WIDTH_MAX, $width ) );
	}

	/**
	 * A logo height inside the range, or the default.
	 *
	 * @param mixed $value Whatever the bag holds.
	 */
	public static function clamp_logo_height( $value ): int {
		$height = is_numeric( $value ) ? (int) $value : 0;

		if ( $height <= 0 ) {
			return self::LOGO_HEIGHT_DEFAULT;
		}

		return max( self::LOGO_HEIGHT_MIN, min( self::LOGO_HEIGHT_MAX, $height ) );
	}

	/**
	 * A line height inside the range, or the default.
	 *
	 * @param mixed $value Whatever the bag holds, in hundredths.
	 */
	public static function clamp_line_height( $value ): int {
		$height = is_numeric( $value ) ? (int) $value : 0;

		if ( $height <= 0 ) {
			return self::LINE_HEIGHT_DEFAULT;
		}

		return max( self::LINE_HEIGHT_MIN, min( self::LINE_HEIGHT_MAX, $height ) );
	}

	/**
	 * A paragraph gap inside the range, or the default.
	 *
	 * 🚨 **Deliberately NOT shaped like `clamp_width()` above.** That one
	 * treats `<= 0` as unset, which is right for a width and wrong here: `0`
	 * is a studio saying "no gap", and returning 16 for it would make the
	 * setting silently un-settable at exactly the value somebody wants most.
	 * Only a NON-NUMERIC value is unset — which is what a bag from an older
	 * consumer, holding no such key at all, actually gives.
	 *
	 * ⚠ `is_numeric( '' )` is false and `is_numeric( '0' )` is true, so a
	 * posted form field carries the distinction correctly without the caller
	 * having to cast first.
	 *
	 * @param mixed $value Whatever the bag holds, in pixels.
	 */
	public static function clamp_paragraph_gap( $value ): int {
		if ( ! is_numeric( $value ) ) {
			return self::PARAGRAPH_GAP_DEFAULT;
		}

		return max( self::PARAGRAPH_GAP_MIN, min( self::PARAGRAPH_GAP_MAX, (int) $value ) );
	}

	/**
	 * Hundredths as a CSS `line-height` — `170` becomes `1.7`, `100` becomes
	 * `1`.
	 *
	 * ⚠ Unitless, which is what makes it inherit multiplicatively: a `<p>`
	 * with its own `font-size` inside a body cell with `line-height:1.7`
	 * gets 1.7 of ITS size. `27px` would give it the body's leading at the
	 * wrong size, which is the whole reason the stored value is a ratio.
	 *
	 * @param mixed $value Whatever the bag holds, in hundredths.
	 */
	public static function line_height_css( $value ): string {
		$ratio = self::clamp_line_height( $value ) / 100;

		// ⚠ Formatted, then trimmed: `(string) 1.7` is locale-independent in
		// PHP 8 but `1.75` and `1.2` must both come out exact and short, and
		// a trailing `.` after trimming zeroes is not valid CSS.
		return rtrim( rtrim( number_format( $ratio, 2, '.', '' ), '0' ), '.' );
	}

	/**
	 * A known header layout, or `auto`.
	 *
	 * @param mixed $value Whatever the bag holds.
	 */
	public static function header_layout( $value ): string {
		$layout = is_string( $value ) ? strtolower( trim( $value ) ) : '';

		return in_array( $layout, self::HEADER_LAYOUTS, true ) ? $layout : 'auto';
	}

	/**
	 * A known alignment, or `center`.
	 *
	 * @param mixed $value Whatever the bag holds.
	 */
	public static function header_align( $value ): string {
		$align = is_string( $value ) ? strtolower( trim( $value ) ) : '';

		return in_array( $align, self::HEADER_ALIGNS, true ) ? $align : 'center';
	}

	/**
	 * A Google Fonts family name safe to put in a URL and a `font-family`, or ''.
	 *
	 * ⚠ Letters, digits and spaces only. A family name reaches a `<link href>`
	 * and an `@import url()` in the head and a `font-family:` in every inline
	 * style; nothing that could close any of those gets through.
	 *
	 * @param mixed $value Whatever the bag holds.
	 */
	public static function web_font_family( $value ): string {
		$family = is_string( $value ) ? trim( $value ) : '';
		$family = (string) preg_replace( '/[^A-Za-z0-9 ]/', '', $family );
		$family = trim( (string) preg_replace( '/\s+/', ' ', $family ) );

		return strlen( $family ) > 60 ? '' : $family;
	}

	/**
	 * The `font-family` value the template writes: the web font first when
	 * there is one, then the stack it falls back to.
	 *
	 * @param array<string, string|int> $styles A resolved bag.
	 */
	public static function font_stack( array $styles ): string {
		$stack = (string) ( $styles['font_family'] ?? self::DEFAULTS['font_family'] );
		$web   = self::web_font_family( $styles['web_font_family'] ?? '' );

		if ( '' === $web ) {
			return $stack;
		}

		// ⚠ Not doubled if a consumer already put it first.
		if ( str_starts_with( $stack, '"' . $web . '"' ) || str_starts_with( $stack, $web . ',' ) ) {
			return $stack;
		}

		return '"' . $web . '", ' . $stack;
	}

	/**
	 * The Google Fonts stylesheet URL for the bag's web font, or ''.
	 *
	 * @param array<string, string|int> $styles A resolved bag.
	 */
	public static function web_font_url( array $styles ): string {
		$web = self::web_font_family( $styles['web_font_family'] ?? '' );

		if ( '' === $web ) {
			return '';
		}

		return 'https://fonts.googleapis.com/css2?family=' . str_replace( ' ', '+', $web ) . ':wght@400;700&display=swap';
	}

	/**
	 * The default style bag.
	 *
	 * @return array<string, string|int>
	 */
	public static function defaults(): array {
		return self::DEFAULTS;
	}

	/**
	 * Resolves the effective style bag for one of the {@see DEFAULTS} keys.
	 * Per-key precedence: a non-empty `$stored` value wins, else a non-empty
	 * `$brand` value (the caller's brand-inherited / "auto" value), else the
	 * default. Keys outside {@see DEFAULTS} are ignored — the bag shape is fixed
	 * so the wrapper template can rely on every key being present. Integer
	 * defaults are cast to int, the rest to string.
	 *
	 * A simple consumer (Forms) calls `resolve( get_option( Styles::OPTION, array() ) )`
	 * — `$brand` empty, so it's "stored over defaults". Booking's adapter passes
	 * its brand-inherited values as `$brand` to mirror its `override ?: auto`
	 * resolution.
	 *
	 * @param array<string, mixed> $stored The saved option values (subset OK).
	 * @param array<string, mixed> $brand  Optional brand-inherited fallbacks per key.
	 *
	 * @return array<string, string|int>
	 */
	public static function resolve( array $stored, array $brand = array() ): array {
		$out = array();
		foreach ( self::DEFAULTS as $key => $default ) {
			$value       = self::pick(
				$stored[ $key ] ?? null,
				$brand[ $key ] ?? null,
				$default
			);
			$out[ $key ] = is_int( $default ) ? (int) $value : (string) $value;
		}
		return $out;
	}

	/**
	 * First of `$stored` / `$brand` that is set and non-empty-string, else
	 * `$default`. A literal `0` (e.g. a zero border-radius) is a real value, so
	 * only `null` and `''` count as "unset".
	 *
	 * @param mixed $stored
	 * @param mixed $brand
	 * @param mixed $default
	 *
	 * @return mixed
	 */
	private static function pick( $stored, $brand, $default ) {
		if ( null !== $stored && '' !== $stored ) {
			return $stored;
		}
		if ( null !== $brand && '' !== $brand ) {
			return $brand;
		}
		return $default;
	}
}
