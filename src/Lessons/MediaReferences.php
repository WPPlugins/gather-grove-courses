<?php
/**
 * Does a lesson body reference a given Media Library file?
 *
 * @package GatherGrove\Courses\Lessons
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Lessons;

defined( 'ABSPATH' ) || exit;

/**
 * Pure string logic behind {@see MediaUsage}: turns an attachment's stored
 * file path into the substrings a lesson's `content_json` would contain if a
 * block pointed at it, and tests a body against them.
 *
 * Lesson blocks store media by URL (`video.data.url`, `poster`, materials
 * `items[].url`), never by attachment id — so the path under `uploads/` is the
 * only join there is.
 *
 * ⚠ Both spellings. `wp_json_encode()` writes `/` as `\/` unless told
 * otherwise, and lessons saved by different code paths over the plugin's
 * life hold both forms.
 *
 * ⚠ The needle keeps its leading slash (`/2026/09/Foo.mp4`), so `Foo.mp4`
 * cannot match inside `XFoo.mp4` — which matters on a site that does not
 * organize uploads into year/month folders.
 */
final class MediaReferences {

	/**
	 * Needles for one attachment.
	 *
	 * @param string              $attached_file The `_wp_attached_file` meta value.
	 * @param array<string,mixed> $metadata      `wp_get_attachment_metadata()` — its image
	 *                                           `sizes` are matched too, so a poster used at
	 *                                           a resized URL still counts.
	 * @return list<string>
	 */
	public static function needles( string $attached_file, array $metadata = array() ): array {
		$relative = self::relative_path( $attached_file );
		if ( '' === $relative ) {
			return array();
		}

		$paths = array( $relative );

		$dir = dirname( $relative );
		$dir = '.' === $dir ? '' : $dir . '/';
		foreach ( (array) ( $metadata['sizes'] ?? array() ) as $size ) {
			$file = is_array( $size ) ? (string) ( $size['file'] ?? '' ) : '';
			if ( '' !== $file ) {
				$paths[] = $dir . $file;
			}
		}

		$needles = array();
		foreach ( array_unique( $paths ) as $path ) {
			$needles[] = '/' . $path;
			$needles[] = '\\/' . str_replace( '/', '\\/', $path );
		}

		return array_values( array_unique( $needles ) );
	}

	/**
	 * @param list<string> $needles From {@see self::needles()}.
	 */
	public static function matches( string $content_json, array $needles ): bool {
		foreach ( $needles as $needle ) {
			if ( '' !== $needle && str_contains( $content_json, $needle ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * `_wp_attached_file` is normally relative to the uploads dir, but a file
	 * registered with `wp media import --skip-copy` stores the path from the
	 * site root (`wp-content/uploads/2026/08/…`). Normalize both to the part
	 * after `uploads/`.
	 */
	private static function relative_path( string $attached_file ): string {
		$path = ltrim( str_replace( '\\', '/', trim( $attached_file ) ), '/' );
		$pos  = strpos( $path, 'uploads/' );
		if ( false !== $pos ) {
			$path = substr( $path, $pos + strlen( 'uploads/' ) );
		}

		return $path;
	}
}
