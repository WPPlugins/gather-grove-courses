<?php
/**
 * Escape-at-output allow-lists for the markup Courses builds in helpers.
 *
 * @package GatherGrove\Courses\Support
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Support;

defined( 'ABSPATH' ) || exit;

/**
 * The Elementor widgets, the admin UI helpers and the discussion presenter
 * build their HTML in render helpers that escape every attribute and text
 * node where it is assembled, and return the finished markup. The wp.org
 * scanner runs PHPCS with annotations ignored and cannot trace escaping
 * across a method boundary, so it reports the `echo` of that markup as
 * unescaped (Booking Round 14 — an annotated oEmbed echo). Routing each echo
 * through `wp_kses( $html, Kses::allowed() )` makes the escaping happen AT
 * the output, which is what the scanner (and a reviewer) can see.
 *
 * Why not plain `wp_kses_post()`: its list has no form controls and no
 * inline SVG, and its `<img>` has no `srcset`/`sizes`, all of which Courses
 * renders. `allowed()` is the post list extended with exactly those, so
 * nothing the widgets emit is stripped. Same shape as Booking's
 * `Utilities\WidgetKses`.
 *
 * ⚠ wp_kses honours `data-*` and `aria-*` only when they are in the element's
 * OWN attribute list; core adds them to every post-list element through
 * `_wp_add_global_attributes()`. Entries built here REPLACE or extend the
 * core entry, so each one carries `$common` explicitly — omitting it strips
 * the `data-gg-*` hooks every Courses script reads.
 */
final class Kses {

	/**
	 * Allowed-HTML map: wp_kses_post + form controls + inline SVG + responsive
	 * images + the media attributes the players emit. Memoised per request.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function allowed(): array {
		static $allowed = null;
		if ( null !== $allowed ) {
			return $allowed;
		}

		$allowed = wp_kses_allowed_html( 'post' );
		$common  = self::common();

		// Form controls (enrol button, reflection form, admin filters).
		$allowed['form']     = array_merge(
			$common,
			array(
				'action'       => true,
				'method'       => true,
				'enctype'      => true,
				'novalidate'   => true,
				'autocomplete' => true,
			)
		);
		$allowed['input']    = array_merge(
			$common,
			array(
				'type'         => true,
				'name'         => true,
				'value'        => true,
				'placeholder'  => true,
				'checked'      => true,
				'disabled'     => true,
				'readonly'     => true,
				'required'     => true,
				'min'          => true,
				'max'          => true,
				'step'         => true,
				'minlength'    => true,
				'maxlength'    => true,
				'pattern'      => true,
				'autocomplete' => true,
				'inputmode'    => true,
				'list'         => true,
				'accept'       => true,
				'multiple'     => true,
				'size'         => true,
			)
		);
		$allowed['select']   = array_merge(
			$common,
			array(
				'name'         => true,
				'multiple'     => true,
				'disabled'     => true,
				'required'     => true,
				'size'         => true,
				'autocomplete' => true,
			)
		);
		$allowed['option']   = array_merge(
			$common,
			array(
				'value'    => true,
				'selected' => true,
				'disabled' => true,
				'label'    => true,
			)
		);
		$allowed['optgroup'] = array_merge(
			$common,
			array(
				'label'    => true,
				'disabled' => true,
			)
		);
		$allowed['textarea'] = array_merge(
			$common,
			array(
				'name'        => true,
				'rows'        => true,
				'cols'        => true,
				'placeholder' => true,
				'disabled'    => true,
				'readonly'    => true,
				'required'    => true,
				'minlength'   => true,
				'maxlength'   => true,
				'wrap'        => true,
			)
		);
		$allowed['button']   = array_merge(
			$common,
			array(
				'type'     => true,
				'name'     => true,
				'value'    => true,
				'disabled' => true,
				'form'     => true,
			)
		);
		$allowed['label']    = array_merge( $common, array( 'for' => true ) );
		$allowed['fieldset'] = $common;
		$allowed['legend']   = $common;
		$allowed['time']     = array_merge( $common, array( 'datetime' => true ) );

		// Responsive images and the media players' own attributes.
		$allowed['img']    = array_merge(
			$allowed['img'] ?? array(),
			$common,
			array(
				'srcset'        => true,
				'sizes'         => true,
				'decoding'      => true,
				'fetchpriority' => true,
				'width'         => true,
				'height'        => true,
			)
		);
		$allowed['video']  = array_merge(
			$allowed['video'] ?? array(),
			$common,
			array(
				'playsinline'  => true,
				'poster'       => true,
				'crossorigin'  => true,
				'controlslist' => true,
			)
		);
		$allowed['audio']  = array_merge(
			$allowed['audio'] ?? array(),
			$common,
			array(
				'crossorigin'  => true,
				'controlslist' => true,
			)
		);
		$allowed['source'] = array_merge(
			$common,
			array(
				'src'   => true,
				'type'  => true,
				'media' => true,
			)
		);
		$allowed['track']  = array_merge(
			$common,
			array(
				'src'     => true,
				'kind'    => true,
				'srclang' => true,
				'label'   => true,
				'default' => true,
			)
		);

		// Inline SVG (progress rings, icons).
		$svg = array_merge(
			$common,
			array(
				'viewbox'             => true,
				'xmlns'               => true,
				'width'               => true,
				'height'              => true,
				'fill'                => true,
				'stroke'              => true,
				'stroke-width'        => true,
				'stroke-linecap'      => true,
				'stroke-linejoin'     => true,
				'stroke-miterlimit'   => true,
				'stroke-dasharray'    => true,
				'stroke-dashoffset'   => true,
				'd'                   => true,
				'cx'                  => true,
				'cy'                  => true,
				'r'                   => true,
				'rx'                  => true,
				'ry'                  => true,
				'x'                   => true,
				'y'                   => true,
				'x1'                  => true,
				'y1'                  => true,
				'x2'                  => true,
				'y2'                  => true,
				'points'              => true,
				'transform'           => true,
				'opacity'             => true,
				'fill-rule'           => true,
				'clip-rule'           => true,
				'preserveaspectratio' => true,
				'focusable'           => true,
				'offset'              => true,
				'stop-color'          => true,
				'gradientunits'       => true,
				'pathlength'          => true,
				'vector-effect'       => true,
			)
		);
		foreach ( array( 'svg', 'path', 'g', 'circle', 'ellipse', 'rect', 'line', 'polyline', 'polygon', 'use', 'defs', 'title', 'lineargradient', 'radialgradient', 'stop' ) as $el ) {
			$allowed[ $el ] = $svg;
		}

		return $allowed;
	}

	/**
	 * Allowed-HTML map for oEmbed provider output: allowed() + `<iframe>`.
	 *
	 * `wp_oembed_get()` returns provider HTML — an `<iframe>` for YouTube and
	 * Vimeo, a `<blockquote>` + `<script>` for some others — and is not on
	 * WPCS's auto-escaped list. This keeps the iframe with the attributes those
	 * providers emit; `src` still passes wp_kses's protocol check (http/https
	 * only), and a provider `<script>` is dropped (the blockquote keeps the
	 * link). Memoised per request.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function embed(): array {
		static $embed = null;
		if ( null !== $embed ) {
			return $embed;
		}

		$embed           = self::allowed();
		$embed['iframe'] = array(
			'src'             => true,
			'width'           => true,
			'height'          => true,
			'title'           => true,
			'class'           => true,
			'id'              => true,
			'style'           => true,
			'name'            => true,
			'frameborder'     => true,
			'allow'           => true,
			'allowfullscreen' => true,
			'loading'         => true,
			'referrerpolicy'  => true,
			'sandbox'         => true,
			'scrolling'       => true,
			'marginwidth'     => true,
			'marginheight'    => true,
			'security'        => true,
			'data-*'          => true,
			'aria-label'      => true,
		);

		return $embed;
	}

	/**
	 * The global attributes every element built here must re-declare.
	 *
	 * @return array<string, bool>
	 */
	private static function common(): array {
		return array(
			'class'            => true,
			'id'               => true,
			'style'            => true,
			'title'            => true,
			'role'             => true,
			'tabindex'         => true,
			'hidden'           => true,
			'lang'             => true,
			'dir'              => true,
			'data-*'           => true,
			'aria-atomic'      => true,
			'aria-busy'        => true,
			'aria-controls'    => true,
			'aria-current'     => true,
			'aria-describedby' => true,
			'aria-details'     => true,
			'aria-disabled'    => true,
			'aria-expanded'    => true,
			'aria-hidden'      => true,
			'aria-label'       => true,
			'aria-labelledby'  => true,
			'aria-live'        => true,
			'aria-modal'       => true,
			'aria-pressed'     => true,
			'aria-selected'    => true,
			'aria-valuemax'    => true,
			'aria-valuemin'    => true,
			'aria-valuenow'    => true,
			'aria-valuetext'   => true,
		);
	}
}
