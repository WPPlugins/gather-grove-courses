<?php
/**
 * Whether a media URL plays in our own element or a provider's iframe.
 *
 * @package GatherGrove\Core\Player
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Player;

defined( 'ABSPATH' ) || exit;

/**
 * Moved from Courses' `WatchGate` (core 0.74.0, spec Part 3), which now asks
 * this class.
 *
 * **Direct = a media file no oEmbed provider claims.** Both checks are local,
 * with no network request: the provider check is WordPress's own provider list
 * with discovery OFF (a regex match), and the extension check catches URLs
 * oEmbed *discovery* would have turned into an iframe (Wistia, Loom, any page
 * URL). A direct URL without a media extension (a signed CDN link) reads as
 * not direct, which fails toward the provider branch: still a working player,
 * just not ours.
 */
final class MediaUrl {

	/** Extensions our element can play, merged with WordPress's own lists. */
	private const MEDIA_EXTENSIONS = array( 'mp4', 'm4v', 'webm', 'ogv', 'mov', 'mp3', 'm4a', 'm4b', 'aac', 'oga', 'ogg', 'opus', 'wav', 'flac' );

	private function __construct() {
	}

	/**
	 * @return list<string>
	 */
	public static function media_extensions(): array {
		$extensions = self::MEDIA_EXTENSIONS;
		if ( function_exists( 'wp_get_video_extensions' ) ) {
			$extensions = array_merge( $extensions, (array) wp_get_video_extensions() );
		}
		if ( function_exists( 'wp_get_audio_extensions' ) ) {
			$extensions = array_merge( $extensions, (array) wp_get_audio_extensions() );
		}

		return array_values( array_unique( array_map( 'strtolower', array_map( 'strval', $extensions ) ) ) );
	}

	/**
	 * Whether this URL renders as our own `<video>` / `<audio>`.
	 */
	public static function is_direct( string $url ): bool {
		$url = trim( $url );
		if ( '' === $url ) {
			return false;
		}

		$path = wp_parse_url( $url, PHP_URL_PATH );
		if ( ! is_string( $path ) || '' === $path ) {
			return false;
		}

		$extension = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		if ( '' === $extension || ! in_array( $extension, self::media_extensions(), true ) ) {
			return false;
		}

		return ! self::is_provider( $url );
	}

	/**
	 * Whether a registered oEmbed provider claims this URL. Discovery is OFF.
	 */
	public static function is_provider( string $url ): bool {
		if ( ! function_exists( '_wp_oembed_get_object' ) ) {
			return false;
		}

		$oembed = _wp_oembed_get_object();
		if ( ! is_object( $oembed ) || ! method_exists( $oembed, 'get_provider' ) ) {
			return false;
		}

		return false !== $oembed->get_provider( $url, array( 'discover' => false ) );
	}
}
