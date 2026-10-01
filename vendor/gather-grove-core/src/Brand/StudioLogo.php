<?php
/**
 * The studio's logo, for anything that needs to draw it.
 *
 * @package GatherGrove\Core\Brand
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Brand;

use GatherGrove\Core\Email\SafeImage;

defined( 'ABSPATH' ) || exit;

/**
 * One reader for the studio logo, because there was nearly none.
 *
 * 🚨 **The logo was reachable by exactly one plugin, and it was not the one
 * sending the newsletters.** Booking resolved it inside its own
 * `EmailSettings::get_styles()`, so `Core\Email\Layout` got a logo in a booking
 * confirmation and nothing in a Pulse broadcast — every Pulse email fell
 * through to the studio-name text branch, and a studio building a header block
 * with "show the logo" ticked got an empty coloured band.
 *
 * ⚠ **It was worse than a missing value: the key was being DROPPED.**
 * `Email\Styles::resolve()` emits only the keys named in its `DEFAULTS`, so
 * even a caller that passed `studio_logo_url` through would have watched it
 * vanish. Booking never noticed because it assembles its own defaults array
 * before calling core. That is why `studio_logo_url` is now in `DEFAULTS`
 * alongside this class — a value with no key is not readable by anyone.
 *
 * 🔑 The option is `gather_grove_branding`, and the prefix is the SUITE's
 * rather than Booking's — which is what makes this core's to read rather than
 * a cross-plugin dependency. Booking still writes it; nothing about the
 * settings screen changes.
 *
 * @since 0.50.0
 */
final class StudioLogo {

	private const OPTION = 'gather_grove_branding';

	/**
	 * The configured logo, as a URL an email can draw, or '' when unset.
	 *
	 * ⚠ Resolved at the `medium` size — 300px, which is plenty for a header
	 * band and a fraction of a flyer-sized original — and then through
	 * `SafeImage`, because `medium` is an INTERMEDIATE size and on a site with
	 * an image optimiser every intermediate is a WebP that classic Outlook
	 * cannot decode. That is the same trap Booking fell into; reading the logo
	 * in one place is what stops it being fallen into twice.
	 */
	public static function url(): string {
		$id = self::id();

		if ( $id <= 0 || ! function_exists( 'wp_get_attachment_image_url' ) ) {
			return '';
		}

		$url = (string) wp_get_attachment_image_url( $id, 'medium' );

		return '' !== $url ? SafeImage::url( $url ) : '';
	}

	public static function id(): int {
		$branding = get_option( self::OPTION, array() );

		if ( ! is_array( $branding ) ) {
			return 0;
		}

		return (int) ( $branding['studio_logo_id'] ?? 0 );
	}
}
