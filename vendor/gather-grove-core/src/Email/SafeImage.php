<?php
/**
 * Images an email client can actually draw, at a size it will actually honour.
 *
 * @package GatherGrove\Core\Email
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Email;

defined( 'ABSPATH' ) || exit;

/**
 * Two things every image in every Gather Grove email has to survive.
 *
 * 🚨 **Classic Outlook renders through the Word engine**, and the Word engine
 * is not a browser. It has no WebP decoder, and it ignores `max-width`,
 * `max-height` and every percentage you hand it. Both of those turned into
 * real, shipped bugs before this class existed:
 *
 * 1. **Format.** A studio newsletter went out with fourteen images and every
 *    one arrived as *"The linked image cannot be displayed."* The URLs were
 *    fine — `HTTP 200`, `content-type: image/webp`, straight from the media
 *    library. An image optimiser had made 734 of that site's 766 attachments
 *    WebP-canonical, so there was no JPEG to pick. See
 *    `gather-grove-media-spec-draft.md`.
 *
 * 2. **Size.** `Layout`'s header logo was styled `max-height:80px;
 *    max-width:300px` with **no `width` attribute** — so a 300×300 logo drew
 *    at 80px tall in every browser and at **300px tall in Outlook**, blowing
 *    the header out on every booking confirmation the suite sent. Nobody saw
 *    it, because the people who see it are recipients.
 *
 * 🔑 **This lives in core, and `Layout` calls it, so a consumer cannot forget
 * to.** Booking hit both bugs by doing something entirely reasonable —
 * resolving its logo with `wp_get_attachment_image_url( $id, 'medium' )` — and
 * the next plugin to set a logo would have hit them the same way. A guard that
 * each caller has to remember is a guard that eventually nobody remembers.
 *
 * @since 0.48.0
 */
final class SafeImage {

	/**
	 * Formats no email client is safe to be handed.
	 *
	 * ⚠ AVIF rides along with WebP deliberately. It is the next format an
	 * optimiser reaches for, its mail-client support is worse rather than better,
	 * and finding that out the way WebP was found out costs a studio a send.
	 */
	private const UNSAFE = array( 'webp', 'avif' );

	/**
	 * Where the generated copy's URL is remembered, per attachment.
	 *
	 * 🚨 **`_v2` because v1's answers are wrong, not stale.** The first cut
	 * always wrote JPEG, which has no alpha channel — so a studio's transparent
	 * PNG logo came back with a BLACK box behind it, in a real newsletter. A
	 * cache is keyed on the question; when the answer changes meaning, the key
	 * has to change with it or every already-converted image keeps its bug
	 * forever. The v1 rows are harmless orphans.
	 */
	private const META_KEY = '_gg_email_safe_url_v3';

	/**
	 * 🔑 Twice the 600px email card, for retina — phones and Retina Macs draw
	 * every CSS pixel with two. It was 1040 (twice the 520px text column),
	 * which stopped being the widest an image gets once Pulse let a picture
	 * bleed to the card's edge: a full-bleed image was stretched 15% on every
	 * phone, on top of the encode below.
	 */
	private const MAX_WIDTH = 1200;

	/**
	 * JPEG quality for the email copy.
	 *
	 * 🚨 **82 was fine for photographs and visibly wrong for everything a
	 * studio actually sends.** Newsletters are mostly Canva exports: flat
	 * colour, fine lines and lettering. At 82 JPEG rings around every letter,
	 * and the source had usually been through a lossy WebP pass already, so
	 * the artefacts stacked. Inspire Roots' newsletter flyers read "not as
	 * crisp as Canva" for exactly this reason (2026-09-27). 90 removes the
	 * ringing for roughly +40% bytes — still well under a megabyte for a
	 * full-page flyer at 1200px.
	 */
	private const JPEG_QUALITY = 90;

	/**
	 * The suffix on the generated copy's filename.
	 *
	 * ⚠ **Changed with `META_KEY`, never reused.** A copy re-encoded under the
	 * old name keeps the old URL, and Gmail's image proxy caches by URL — so a
	 * better file behind the same address would keep serving the old one to
	 * exactly the mail clients that matter. A new name is a new URL.
	 */
	private const SUFFIX = 'ggemail-1200';

	/**
	 * Returns a URL safe to put in an `<img src>` in an email.
	 *
	 * ⚠ Anything already drawable is returned byte-identical, and anything
	 * unresolvable is returned as it arrived. Failing to a working WebP is
	 * strictly better than failing to nothing — most recipients' clients read
	 * WebP perfectly well, and only Outlook needs rescuing.
	 *
	 * @param string $url Any image URL.
	 */
	public static function url( string $url ): string {
		if ( '' === $url ) {
			return $url;
		}

		if ( ! self::is_unsafe( $url ) ) {
			return self::bounded( $url );
		}

		// ⚠ Guards the LOOKUP, not the method. An early return here would skip
		// the sibling fallback below too — and that fallback is the one path
		// that needs no WordPress at all. (Caught by a test, which is the only
		// place the difference is visible: on a real site the function always
		// exists.)
		$attachment_id = function_exists( 'attachment_url_to_postid' )
			? attachment_url_to_postid( $url )
			: 0;

		if ( $attachment_id > 0 ) {
			$safe = self::for_attachment( $attachment_id );

			if ( '' !== $safe ) {
				return $safe;
			}
		}

		// ⚠ The no-attachment path. An image can reach an email by URL alone —
		// pasted, or carried from another site — and an optimiser that converts
		// in place usually leaves the file it converted FROM beside the result.
		$sibling = self::sibling_original( $url );

		return '' !== $sibling ? $sibling : $url;
	}

	/**
	 * A logo resolved for an email header: safe format, and real pixel
	 * dimensions Outlook will honour.
	 *
	 * 🚨 **Returns integers, not CSS.** The `width` and `height` attributes are
	 * the only sizing the Word engine reads. They are emitted alongside the
	 * `max-width`/`max-height` the browsers use, because each engine ignores
	 * the other's answer.
	 *
	 * @param string $url        The configured logo URL.
	 * @param int    $max_width  Box width in pixels.
	 * @param int    $max_height Box height in pixels.
	 * @return array{url:string, width:int, height:int} Width/height are 0 when
	 *         the file could not be measured — the caller then omits the
	 *         attributes rather than inventing a shape.
	 */
	public static function logo( string $url, int $max_width = 300, int $max_height = 80 ): array {
		$url = self::url( $url );

		if ( '' === $url ) {
			return array(
				'url'    => '',
				'width'  => 0,
				'height' => 0,
			);
		}

		$size = self::measure( $url );

		if ( null === $size ) {
			// ⚠ Unmeasurable is not a failure worth hiding the logo over — a
			// remote URL is the common case. The picture still renders; it just
			// renders the way it did before this method existed.
			return array(
				'url'    => $url,
				'width'  => 0,
				'height' => 0,
			);
		}

		list( $width, $height ) = $size;

		if ( $width < 1 || $height < 1 ) {
			return array(
				'url'    => $url,
				'width'  => 0,
				'height' => 0,
			);
		}

		// 🔑 `min()` of both ratios and never above 1 — the logo is fitted
		// inside the box, and a logo already smaller than the box is left
		// alone rather than stretched up into a blurry one.
		$scale = min( $max_width / $width, $max_height / $height, 1.0 );

		return array(
			'url'    => $url,
			'width'  => max( 1, (int) round( $width * $scale ) ),
			'height' => max( 1, (int) round( $height * $scale ) ),
		);
	}

	/**
	 * A drawable image, bounded to what an email can use.
	 *
	 * 🚨 **A safe format is not a safe size.** A studio that keeps its Canva
	 * PNG — which is the point of exempting newsletter uploads from WebP
	 * conversion — would otherwise mail the untouched 2318×3000, 4 MB export
	 * to every member, once per image. Anything wider than `MAX_WIDTH` gets
	 * the same bounded copy an unsafe image does, made from the same untouched
	 * source.
	 *
	 * ⚠ Only for this site's own media library. A file that is not an
	 * attachment has nowhere to remember its copy, and writing an orphan beside
	 * it on every render would be worse than sending it as it is.
	 */
	private static function bounded( string $url ): string {
		$size = self::measure( $url );

		if ( null === $size || $size[0] <= self::MAX_WIDTH ) {
			return $url;
		}

		$attachment_id = function_exists( 'attachment_url_to_postid' )
			? attachment_url_to_postid( $url )
			: 0;

		if ( $attachment_id < 1 ) {
			return $url;
		}

		$safe = self::for_attachment( $attachment_id );

		return '' !== $safe ? $safe : $url;
	}

	private static function is_unsafe( string $url ): bool {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );

		return in_array(
			strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ),
			self::UNSAFE,
			true
		);
	}

	/**
	 * Pixel dimensions of a URL inside this site's uploads folder.
	 *
	 * @return array{0:int, 1:int}|null
	 */
	private static function measure( string $url ): ?array {
		$path = self::local_path( $url );

		if ( null === $path ) {
			return null;
		}

		$size = @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		if ( ! is_array( $size ) || ! isset( $size[0], $size[1] ) ) {
			return null;
		}

		return array( (int) $size[0], (int) $size[1] );
	}

	/**
	 * The remembered JPEG for an attachment, making one if there is none.
	 */
	private static function for_attachment( int $attachment_id ): string {
		$cached = (string) get_post_meta( $attachment_id, self::META_KEY, true );

		// ⚠ Verified on disk, not trusted from meta. A regenerate, a media
		// cleanup plugin or a restored backup can delete the file and leave the
		// row — and a remembered URL that 404s is the exact failure this class
		// exists to prevent, arriving through a different door.
		if ( '' !== $cached && null !== self::local_path( $cached ) ) {
			return $cached;
		}

		$made = self::make_copy( $attachment_id );

		if ( '' === $made ) {
			return '';
		}

		update_post_meta( $attachment_id, self::META_KEY, $made );

		return $made;
	}

	/**
	 * Encodes a bounded, email-safe copy beside the attachment and returns its URL.
	 *
	 * 🚨 **PNG when the source is transparent, JPEG otherwise — and getting
	 * this wrong is visible from across the room.** JPEG has no alpha channel,
	 * so the first cut of this method turned a studio's transparent logo into a
	 * logo on a black rectangle and mailed it to their list. PNG is drawable in
	 * every email client including Outlook, so the only cost of choosing it is
	 * bytes, and the only images that pay are the flat ones that compress well
	 * anyway.
	 *
	 * 🔑 Prefers `wp_get_original_image_path()` — the untouched upload. When an
	 * optimiser has converted the canonical file, WordPress records the real
	 * one in `original_image`, so the JPEG here comes from the photographer's
	 * pixels rather than from a WebP that has already been through a lossy
	 * pass. Falls back to the attached file when there is no separate original,
	 * which is the case for anything genuinely uploaded as WebP.
	 */
	private static function make_copy( int $attachment_id ): string {
		$source = wp_get_original_image_path( $attachment_id );

		if ( ! is_string( $source ) || ! file_exists( $source ) ) {
			$source = get_attached_file( $attachment_id );
		}

		if ( ! is_string( $source ) || ! file_exists( $source ) ) {
			return '';
		}

		$editor = wp_get_image_editor( $source );

		if ( is_wp_error( $editor ) ) {
			return '';
		}

		$size = $editor->get_size();

		if ( isset( $size['width'] ) && (int) $size['width'] > self::MAX_WIDTH ) {
			$editor->resize( self::MAX_WIDTH, null, false );
		}

		$editor->set_quality( self::JPEG_QUALITY );

		$transparent = self::has_alpha( $source );
		$extension   = $transparent ? 'png' : 'jpg';
		$mime        = $transparent ? 'image/png' : 'image/jpeg';

		if ( ! $transparent ) {
			self::full_colour_detail( $editor );
		}

		// 🚨 The destination is named and the mime is forced. A save with a null
		// filename routes straight back through whatever
		// `image_editor_output_format` filter converted this library to WebP in
		// the first place, and this method would cheerfully write a `.webp`
		// called email-safe. Naming the file and asking for a mime explicitly is
		// what makes that impossible.
		$target = $editor->generate_filename( self::SUFFIX, null, $extension );
		$saved  = $editor->save( $target, $mime );

		if ( is_wp_error( $saved ) || empty( $saved['path'] ) ) {
			return '';
		}

		$uploads = wp_get_upload_dir();

		if ( ! empty( $uploads['error'] ) || 0 !== strpos( (string) $saved['path'], (string) $uploads['basedir'] ) ) {
			return '';
		}

		return $uploads['baseurl'] . substr( (string) $saved['path'], strlen( (string) $uploads['basedir'] ) );
	}

	/**
	 * Keeps every pixel's colour in the JPEG, not one per 2×2 block.
	 *
	 * 🔑 **Chroma subsampling is what blurs coloured lettering.** JPEG's
	 * default (4:2:0) stores colour at quarter resolution — invisible in a
	 * photograph, and exactly the soft green-on-cream edge a Canva headline
	 * gets. 4:4:4 keeps it sharp.
	 *
	 * ⚠ Imagick only, and best effort. `WP_Image_Editor` exposes quality but
	 * not sampling, so this reaches the editor's own `Imagick` through a bound
	 * closure. GD cannot do 4:4:4 at all; there the copy is simply 4:2:0, as
	 * before. Nothing here may stop an email going out.
	 *
	 * @param object $editor A `WP_Image_Editor`.
	 */
	private static function full_colour_detail( object $editor ): void {
		if ( ! class_exists( '\\WP_Image_Editor_Imagick' ) || ! $editor instanceof \WP_Image_Editor_Imagick ) {
			return;
		}

		try {
			\Closure::bind(
				function (): void {
					if ( $this->image instanceof \Imagick ) {
						$this->image->setSamplingFactors( array( '1x1', '1x1', '1x1' ) );
					}
				},
				$editor,
				\WP_Image_Editor_Imagick::class
			)();
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Whether an image actually uses transparency.
	 *
	 * 🔑 **"Has an alpha channel" and "is transparent" are different questions,
	 * and the cheap one gives the wrong answer.** Design tools export RGBA
	 * routinely, so a photograph saved as PNG usually declares alpha and never
	 * uses a pixel of it. Trusting the declaration would push every such photo
	 * down the PNG path and turn a 150 KB newsletter image into a megabyte.
	 *
	 * So the colour type is only the fast REJECT: type 0 and 2 cannot be
	 * transparent, and JPEG never can. Anything still standing is sampled.
	 *
	 * ⚠ Sampled on a grid, not scanned. A 1146px logo is 1.3M pixels and this
	 * runs during a send; stepping to at most ~10k reads bounds the cost while
	 * still finding the transparent margin every logo has. A design that hides
	 * its transparency from a grid this dense is not one an email will show
	 * either.
	 *
	 * ⚠ Unknown formats answer TRUE. The failure modes are not symmetric: a
	 * wrong "no" mails a black box to a studio's whole list, a wrong "yes"
	 * mails a slightly larger picture.
	 */
	private static function has_alpha( string $path ): bool {
		$info = @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$mime = is_array( $info ) ? (string) ( $info['mime'] ?? '' ) : '';

		if ( 'image/jpeg' === $mime ) {
			return false;
		}

		if ( 'image/png' === $mime ) {
			// Byte 25 of a PNG is the IHDR colour type. 4 = grey+alpha,
			// 6 = RGBA; 0, 2 and 3 carry no alpha channel at all.
			$type = file_get_contents( $path, false, null, 25, 1 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( false === $type || ! in_array( ord( $type ), array( 4, 6 ), true ) ) {
				return false;
			}
		}

		return self::samples_any_transparent_pixel( $path, $mime );
	}

	/**
	 * Reads a bounded grid of pixels, answering true at the first see-through one.
	 */
	private static function samples_any_transparent_pixel( string $path, string $mime ): bool {
		$loaders = array(
			'image/png'  => 'imagecreatefrompng',
			'image/webp' => 'imagecreatefromwebp',
			'image/gif'  => 'imagecreatefromgif',
		);

		$loader = $loaders[ $mime ] ?? '';

		if ( '' === $loader || ! function_exists( $loader ) ) {
			return true;
		}

		$image = @$loader( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		if ( ! $image ) {
			return true;
		}

		$width  = imagesx( $image );
		$height = imagesy( $image );
		$step   = max( 1, (int) ceil( sqrt( ( $width * $height ) / 10000 ) ) );

		for ( $x = 0; $x < $width; $x += $step ) {
			for ( $y = 0; $y < $height; $y += $step ) {
				// GD packs alpha into bits 24-30: 0 is opaque, 127 fully clear.
				if ( ( ( imagecolorat( $image, $x, $y ) >> 24 ) & 0x7F ) > 0 ) {
					imagedestroy( $image );

					return true;
				}
			}
		}

		imagedestroy( $image );

		return false;
	}

	/**
	 * A same-stem `.jpg`/`.jpeg`/`.png` sitting beside an unsafe URL.
	 */
	private static function sibling_original( string $url ): string {
		foreach ( array( 'jpg', 'jpeg', 'png' ) as $extension ) {
			$candidate = preg_replace( '/\.[^.\/]+$/', '.' . $extension, $url );

			if ( is_string( $candidate ) && null !== self::local_path( $candidate ) ) {
				return $candidate;
			}
		}

		return '';
	}

	/**
	 * The file behind a URL, when that URL is inside this site's uploads.
	 *
	 * ⚠ Answers null for anything outside `uploads/`. A remote URL cannot be
	 * checked without a network call on a render, and a render can be one of
	 * four hundred.
	 */
	private static function local_path( string $url ): ?string {
		if ( ! function_exists( 'wp_get_upload_dir' ) ) {
			return null;
		}

		$uploads = wp_get_upload_dir();

		if ( ! empty( $uploads['error'] ) ) {
			return null;
		}

		// ⚠ Compared scheme-blind. A site reachable over both http and https, or
		// one whose `siteurl` changed after an image was configured, stores a
		// URL whose scheme no longer matches `baseurl` — and answering "not on
		// disk" there would silently skip a file sitting right where it should.
		$normalise = static fn ( string $value ): string => (string) preg_replace( '#^https?://#', '//', $value );

		$normalised_url  = $normalise( $url );
		$normalised_base = $normalise( (string) $uploads['baseurl'] );

		if ( 0 !== strpos( $normalised_url, $normalised_base ) ) {
			return null;
		}

		$path = $uploads['basedir'] . substr( $normalised_url, strlen( $normalised_base ) );

		return file_exists( $path ) ? $path : null;
	}
}
