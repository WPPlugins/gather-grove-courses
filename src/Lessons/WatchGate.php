<?php
/**
 * The one decision about whether a media block is watch-gated.
 *
 * @package GatherGrove\Courses\Lessons
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Lessons;

/**
 * Whether a video/audio block gates lesson completion — decided ONCE, here, and
 * read by every party that has an opinion about it:
 *
 *   - {@see LessonContentSanitizer} drops `watch_percent` on write when the URL
 *     cannot be tracked;
 *   - {@see \GatherGrove\Courses\Frontend\LessonContentRenderer} emits
 *     `data-gg-watch-percent` only when this says so, and takes the element
 *     branch (our own `<video>`/`<audio>`) for every trackable URL;
 *   - {@see \GatherGrove\Courses\Frontend\PlayerView} renders the mark-complete
 *     button disabled only when this finds a gated block;
 *   - {@see \GatherGrove\Courses\REST\ProgressController} requires a claim for
 *     exactly the blocks this names.
 *
 * **Why the four must agree.** A block is only gate-able if `media.js` can
 * measure coverage on it, and it can only do that on OUR element. A provider
 * embed (YouTube, youtu.be shorts, Vimeo, Spotify, …) renders as the provider's
 * iframe with no `data-gg-block`, so no coverage signal can ever come back for
 * it. Before this class existed the server still counted such a block as gated
 * and the player still disabled the button, so a lesson holding one could
 * never be completed by anybody. The rule is now: a block is gated iff its
 * threshold is in range AND its URL is trackable — and the server trust boundary
 * reads the same rule the renderer does.
 *
 * **Trackable = a direct media file that no oEmbed provider claims.** Both
 * checks are local — no network. The provider check is WordPress's own provider
 * list with discovery OFF (a pure regex match); the extension check is what
 * catches the URLs oEmbed *discovery* would turn into an iframe (Wistia, Loom,
 * any page URL). A direct URL without a media extension (a signed CDN link, say)
 * therefore reads as untrackable and ungated: that fails toward "the member can
 * press Mark complete", which is the direction every uncertainty here must fail.
 */
final class WatchGate {

	/**
	 * File extensions our element can play. Merged with WordPress's own
	 * (filterable) video/audio extension lists when they are available.
	 */
	private const MEDIA_EXTENSIONS = array(
		'mp4',
		'm4v',
		'webm',
		'ogv',
		'mov',
		'mp3',
		'm4a',
		'm4b',
		'aac',
		'oga',
		'ogg',
		'opus',
		'wav',
		'flac',
	);

	/**
	 * Every extension a URL may end in and still count as a direct media file.
	 *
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
	 * Whether this URL renders as our own `<video>`/`<audio>` — the only markup
	 * `media.js` can measure coverage on.
	 */
	public static function is_trackable_url( string $url ): bool {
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

		return ! self::is_provider_url( $url );
	}

	/**
	 * Whether a registered oEmbed provider claims this URL. Discovery is OFF, so
	 * this is a regex match against WordPress's provider list, never a request.
	 */
	public static function is_provider_url( string $url ): bool {
		if ( ! function_exists( '_wp_oembed_get_object' ) ) {
			return false;
		}

		$oembed = _wp_oembed_get_object();
		if ( ! is_object( $oembed ) || ! method_exists( $oembed, 'get_provider' ) ) {
			return false;
		}

		return false !== $oembed->get_provider( $url, array( 'discover' => false ) );
	}

	/**
	 * A video/audio block's effective gating threshold, or null when ungated.
	 *
	 * Ungated when the key is absent (D6 — every block authored without it,
	 * permanently), when it is out of range (a gate nobody can satisfy is worse
	 * than none), or when the URL is not trackable (nobody could satisfy it
	 * either).
	 *
	 * @param array<string, mixed> $data The block's `data`.
	 */
	public static function threshold( array $data ): ?int {
		if ( ! isset( $data['watch_percent'] ) || ! is_scalar( $data['watch_percent'] ) ) {
			return null;
		}

		$percent = (int) $data['watch_percent'];
		if ( $percent < 1 || $percent > 100 ) {
			return null;
		}

		return self::is_trackable_url( is_scalar( $data['url'] ?? null ) ? (string) $data['url'] : '' ) ? $percent : null;
	}

	/**
	 * The ids of every genuinely gated media block in a lesson's stored content.
	 *
	 * @param mixed $content_json The lesson's raw `content_json` column value.
	 * @return list<string>
	 */
	public static function gated_block_ids( $content_json ): array {
		if ( ! is_string( $content_json ) || '' === $content_json ) {
			return array();
		}

		$content = json_decode( $content_json, true );
		if ( ! is_array( $content ) ) {
			return array();
		}

		$blocks = is_array( $content['blocks'] ?? null ) ? $content['blocks'] : array();
		$gated  = array();

		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}

			$type = (string) ( $block['type'] ?? '' );
			if ( 'video' !== $type && 'audio' !== $type ) {
				continue;
			}

			$id   = (string) ( $block['id'] ?? '' );
			$data = is_array( $block['data'] ?? null ) ? $block['data'] : array();
			if ( '' !== $id && null !== self::threshold( $data ) ) {
				$gated[] = $id;
			}
		}

		return $gated;
	}
}
