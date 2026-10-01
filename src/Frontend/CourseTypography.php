<?php
/**
 * Per-course typography: which fonts the player's headings and body text use.
 *
 * @package GatherGrove\Courses\Frontend
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Frontend;

use GatherGrove\Core\Settings\SettingsManager;

/**
 * Resolves a course's heading + body fonts and turns them into the two CSS
 * custom properties the player already consumes (`--gg-type-heading`,
 * `--gg-type-body` — tokens.css). Nothing in the stylesheet changes: a font
 * choice is a pair of variables set on the `.gg-courses-player` wrapper, which
 * then cascades over the token defaults for that one course.
 *
 * Resolution: course meta → the studio-wide default (Settings → Typography) →
 * '' (the token cascade: studio brand → Elementor global → GG default).
 *
 * A stored value is a **key**, never a font-family string, and the CSS is
 * built from the whitelist here — so no author input ever reaches a `style`
 * attribute. Three families of key:
 *
 *   elementor:<id>   an Elementor Global Font (primary / secondary / text /
 *                    accent, or a custom one) — emitted as
 *                    `var(--e-global-typography-<id>-font-family)`, so the
 *                    course follows the site's Elementor setting if it changes.
 *   google:<Family>  one of the curated Google Fonts below. The faces ship
 *                    with the plugin (assets/fonts/<slug>/, latin subset,
 *                    each family's OFL.txt beside it) and are served from the
 *                    site itself — no request to a font CDN.
 *   system:sans|serif the reader's system stack; loads nothing.
 */
final class CourseTypography {

	public const META_HEADING = 'gg_course_font_heading';
	public const META_BODY    = 'gg_course_font_body';

	/** Settings keys (dot-notation, under SettingsManager::for('gather_grove_courses')). */
	public const KEY_DEFAULT_HEADING = 'typography.font_heading';
	public const KEY_DEFAULT_BODY    = 'typography.font_body';

	private const PREFIX = 'gather_grove_courses';

	/**
	 * Curated Google Fonts: family => generic fallback. Deliberately short —
	 * a list of a thousand faces is a worse control than a list of twenty — and
	 * the names here are the ONLY Google families a key may name.
	 *
	 * @var array<string, string>
	 */
	private const GOOGLE = array(
		'Cormorant Garamond' => 'serif',
		'EB Garamond'        => 'serif',
		'Playfair Display'   => 'serif',
		'Lora'               => 'serif',
		'Merriweather'       => 'serif',
		'Libre Baskerville'  => 'serif',
		'Crimson Pro'        => 'serif',
		'Spectral'           => 'serif',
		'Inter'              => 'sans-serif',
		'Jost'               => 'sans-serif',
		'Montserrat'         => 'sans-serif',
		'Nunito'             => 'sans-serif',
		'Open Sans'          => 'sans-serif',
		'Poppins'            => 'sans-serif',
		'Raleway'            => 'sans-serif',
		'Work Sans'          => 'sans-serif',
		'DM Sans'            => 'sans-serif',
		'Red Hat Display'    => 'sans-serif',
		'Karla'              => 'sans-serif',
		'Quicksand'          => 'sans-serif',
		'Lato'               => 'sans-serif',
		'Josefin Sans'       => 'sans-serif',
	);

	private const SYSTEM_SANS  = "system-ui, -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif";
	private const SYSTEM_SERIF = "Georgia, 'Iowan Old Style', 'Times New Roman', Times, serif";

	/**
	 * Whitelist a stored/submitted key. Anything not recognised becomes ''
	 * (the cascade default) — never a partial value.
	 */
	public static function sanitize( mixed $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}

		if ( 'system:sans' === $value || 'system:serif' === $value ) {
			return $value;
		}

		if ( str_starts_with( $value, 'google:' ) ) {
			$family = substr( $value, 7 );
			return isset( self::GOOGLE[ $family ] ) ? $value : '';
		}

		if ( str_starts_with( $value, 'elementor:' ) ) {
			$id = strtolower( substr( $value, 10 ) );
			return 1 === preg_match( '/^[a-z0-9_-]{1,40}$/', $id ) ? 'elementor:' . $id : '';
		}

		return '';
	}

	/**
	 * The CSS `font-family` value for a key ('' for the cascade default).
	 * Built purely from the whitelist — the key was sanitized on the way in and
	 * is re-checked here, so the output is safe to place in a style attribute.
	 */
	public static function stack( string $key ): string {
		$key = self::sanitize( $key );
		if ( '' === $key ) {
			return '';
		}

		if ( 'system:sans' === $key ) {
			return self::SYSTEM_SANS;
		}
		if ( 'system:serif' === $key ) {
			return self::SYSTEM_SERIF;
		}

		if ( str_starts_with( $key, 'google:' ) ) {
			$family = substr( $key, 7 );
			return "'" . $family . "', " . self::GOOGLE[ $family ];
		}

		// elementor:<id> — the variable Elementor's kit CSS defines on the
		// frontend. The system stack rides OUTSIDE the var() for the same
		// reason tokens.css does it: if the global is unset, the declaration
		// still resolves to a sane face instead of the browser default serif.
		$id = substr( $key, 10 );
		return 'var(--e-global-typography-' . $id . '-font-family), ' . self::SYSTEM_SANS;
	}

	/**
	 * The inline declarations for a (heading, body) pair — for the player
	 * wrapper's `style` attribute. '' when both are the cascade default, so an
	 * untouched course emits exactly the markup it always has.
	 */
	public static function inline_style( string $heading, string $body ): string {
		$rules = array();

		$heading_stack = self::stack( $heading );
		if ( '' !== $heading_stack ) {
			$rules[] = '--gg-type-heading: ' . $heading_stack . ';';
		}

		$body_stack = self::stack( $body );
		if ( '' !== $body_stack ) {
			$rules[] = '--gg-type-body: ' . $body_stack . ';';
		}

		return implode( ' ', $rules );
	}

	/**
	 * The Google families named by a set of keys (deduplicated, whitelisted).
	 *
	 * @param list<string> $keys
	 * @return list<string>
	 */
	public static function google_families( array $keys ): array {
		$families = array();
		foreach ( $keys as $key ) {
			$key = self::sanitize( $key );
			if ( str_starts_with( $key, 'google:' ) ) {
				$families[ substr( $key, 7 ) ] = true;
			}
		}

		return array_keys( $families );
	}

	/**
	 * The bundled @font-face stylesheets for a set of families, as
	 * `style handle => path relative to the plugin root`; empty when there is
	 * nothing to load. Each family ships the weights the player uses (400,
	 * 500, 600, 700 and 400 italic, where the family has them) as latin-subset
	 * woff2 files beside its stylesheet.
	 *
	 * @param list<string> $families
	 * @return array<string, string>
	 */
	public static function font_stylesheets( array $families ): array {
		$sheets = array();
		foreach ( $families as $family ) {
			if ( ! isset( self::GOOGLE[ $family ] ) ) {
				continue;
			}
			$slug = strtolower( str_replace( ' ', '-', $family ) );

			$sheets[ 'gather-grove-courses-font-' . $slug ] = 'assets/fonts/' . $slug . '/font.css';
		}

		return $sheets;
	}

	/**
	 * The heading + body keys in force for a course: its own meta, else the
	 * studio default from Settings, else ''.
	 *
	 * @return array{heading:string, body:string}
	 */
	public function resolve_for_course( int $course_id ): array {
		$defaults = self::defaults();

		$heading = self::sanitize( get_post_meta( $course_id, self::META_HEADING, true ) );
		$body    = self::sanitize( get_post_meta( $course_id, self::META_BODY, true ) );

		return array(
			'heading' => '' !== $heading ? $heading : $defaults['heading'],
			'body'    => '' !== $body ? $body : $defaults['body'],
		);
	}

	/**
	 * The studio-wide defaults (Settings → Typography).
	 *
	 * @return array{heading:string, body:string}
	 */
	public static function defaults(): array {
		$settings = SettingsManager::for( self::PREFIX );

		return array(
			'heading' => self::sanitize( $settings->get( self::KEY_DEFAULT_HEADING, '' ) ),
			'body'    => self::sanitize( $settings->get( self::KEY_DEFAULT_BODY, '' ) ),
		);
	}

	/**
	 * The choices for a font select, grouped for `<optgroup>`s:
	 * `[ group label => [ key => option label ] ]`. The first group is the
	 * inherit option, whose label the caller supplies ("Studio default" on a
	 * course, "Theme / brand default" site-wide).
	 *
	 * @return array<string, array<string, string>>
	 */
	public static function grouped_choices( string $inherit_label ): array {
		$groups = array(
			'' => array( '' => $inherit_label ),
		);

		$elementor = self::elementor_options();
		if ( array() !== $elementor ) {
			$groups[ __( 'Elementor global fonts', 'gather-grove-courses' ) ] = $elementor;
		}

		$google = array();
		foreach ( array_keys( self::GOOGLE ) as $family ) {
			$google[ 'google:' . $family ] = $family;
		}
		$groups[ __( 'Google Fonts', 'gather-grove-courses' ) ] = $google;

		$groups[ __( 'System', 'gather-grove-courses' ) ] = array(
			'system:sans'  => __( 'System sans-serif', 'gather-grove-courses' ),
			'system:serif' => __( 'System serif', 'gather-grove-courses' ),
		);

		return $groups;
	}

	/**
	 * The active Elementor kit's Global Fonts as `elementor:<id> => title`,
	 * with the font family in the label so the author knows what they are
	 * picking. Empty when Elementor is absent or the kit has no typography.
	 *
	 * Reads the kit the same way core's `Brand\ElementorGlobals` does (a
	 * frontend-safe, admin-safe lookup); the four system entries carry no
	 * title in Elementor's data, so they are named here.
	 *
	 * @return array<string, string>
	 */
	public static function elementor_options(): array {
		if ( ! did_action( 'elementor/loaded' ) || ! class_exists( '\\Elementor\\Plugin' ) ) {
			return array();
		}
		$plugin = \Elementor\Plugin::$instance ?? null;
		if ( null === $plugin || ! isset( $plugin->kits_manager ) || ! method_exists( $plugin->kits_manager, 'get_active_kit_for_frontend' ) ) {
			return array();
		}
		$kit = $plugin->kits_manager->get_active_kit_for_frontend();
		if ( ! is_object( $kit ) || ! method_exists( $kit, 'get_settings_for_display' ) ) {
			return array();
		}
		$settings = (array) $kit->get_settings_for_display();

		$system_titles = array(
			'primary'   => __( 'Primary', 'gather-grove-courses' ),
			'secondary' => __( 'Secondary', 'gather-grove-courses' ),
			'text'      => __( 'Text', 'gather-grove-courses' ),
			'accent'    => __( 'Accent', 'gather-grove-courses' ),
		);

		$options = array();
		foreach ( array( 'system_typography', 'custom_typography' ) as $bucket ) {
			foreach ( (array) ( $settings[ $bucket ] ?? array() ) as $entry ) {
				if ( ! is_array( $entry ) ) {
					continue;
				}
				$id = strtolower( trim( (string) ( $entry['_id'] ?? '' ) ) );
				if ( 1 !== preg_match( '/^[a-z0-9_-]{1,40}$/', $id ) ) {
					continue;
				}
				$family = trim( (string) ( $entry['typography_font_family'] ?? '' ) );
				$title  = trim( (string) ( $entry['title'] ?? '' ) );
				if ( '' === $title ) {
					$title = $system_titles[ $id ] ?? $id;
				}
				$options[ 'elementor:' . $id ] = '' !== $family ? $title . ' — ' . $family : $title;
			}
		}

		return $options;
	}
}
