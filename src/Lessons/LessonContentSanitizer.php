<?php
/**
 * Sanitizes a lesson's editor payload into the stored content_json shape.
 *
 * @package GatherGrove\Courses\Lessons
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Lessons;

use GatherGrove\Core\Interactive\Config as InteractiveConfig;
use GatherGrove\Core\Interactive\WidgetRegistry;
use GatherGrove\Courses\Support\Sanitizer;

/**
 * The write-side mirror of {@see \GatherGrove\Courses\Frontend\LessonContentRenderer}:
 * the renderer reads the `content_json` shape, this builds + sanitizes it from the
 * builder's editor payload. Keeping the two paired means the shape is defined in
 * exactly two places that move together.
 *
 * Produces the versioned shape (the migration convention that JSON columns carry
 * a `version` key — Migration_001), v2 as of the multi-block lessons work:
 *
 *   { "version": 2,
 *     "blocks": [ { "id": "<short unique string>", "type": "<block type>", "data": { … } } ],
 *     "transcript"?: "<rich html>",
 *     "image"?: "<url>" }                                    (the lesson's thumbnail)
 *
 * Block types and their `data` (each maps 1:1 onto the v1 per-type logic AND
 * onto a core Gutenberg block, so a future block-editor authoring surface is a
 * UI swap, not a data migration):
 *
 *   text      — { format: 'html'|'md', source?, html }   (core/paragraph…)
 *   video     — { url, watch_percent?, poster?, in_resources? } (core/embed, core/video)
 *   audio     — { url, watch_percent?, cover?, title?, teacher?, description?, in_resources? } (core/audio)
 *   file      — { url, label, in_resources? }            (core/file)
 *   gallery   — { images: [ { url, alt } ] }              (core/gallery)
 *   materials — { items: [ { url, label } ], in_resources? } (core/file list)
 *   form      — { form_uuid, completes_lesson }           (GG Forms embed)
 *   interactive — { widget, config, caption?, completes_lesson? } (gather-grove/interactive)
 *   spacer    — { size: 'sm'|'md'|'lg'|'xl' }             (core/spacer)
 *   divider   — { style: 'line'|'dots'|'short' }          (core/separator)
 *
 * Accepts v1 OR v2 input — v1 payloads (old rows, the LearnDash importer) are
 * first mapped through the shared {@see LessonContentMigration} — and ALWAYS
 * emits v2. Per-block sanitization is exactly the v1 treatment: rich text →
 * `wp_kses_post`; URLs → `esc_url_raw`; labels/alts → `sanitize_text_field`.
 * A Markdown text block stores the author's `source` losslessly and converts
 * it ({@see MarkdownConverter}, Parsedown safe mode) into `html` that then
 * passes through the SAME `wp_kses_post` path as authored HTML — the security
 * posture is unchanged by Markdown. Unknown block types and empty blocks are
 * dropped; blocks beyond {@see self::BLOCKS_MAX} are truncated. `transcript`
 * stays lesson-level.
 *
 * `in_resources` ("Also show in Resources") is a per-block opt-in on the
 * {@see self::RESOURCE_BLOCK_TYPES} only, stored as `true` or not at all — an
 * untouched block keeps exactly the data it always had.
 */
final class LessonContentSanitizer {

	/**
	 * Hard cap on a materials block's item list — enough for any real lesson,
	 * small enough that a hostile payload can't balloon the stored JSON.
	 */
	public const MATERIALS_MAX = 20;

	/**
	 * Hard cap on blocks per lesson — generous for any real lesson (text →
	 * video → text → downloads → … many times over), small enough that a
	 * hostile payload can't balloon the stored JSON. Was 40 until 1.37.0, which
	 * a real studio's lessons reached. The builder reads this value via
	 * `gatherGroveCoursesBuilder.blocksMax`, so the two can't drift.
	 */
	public const BLOCKS_MAX = 150;

	/**
	 * Canonical UUID shape for a `form` block's `form_uuid` (GG Forms' public
	 * identifier in `wp_gg_forms_forms`). Validated strictly rather than merely
	 * sanitized because the renderer interpolates the value into a shortcode
	 * string — an alphabet of hex + dashes cannot carry a quote or bracket, so
	 * the shortcode cannot be broken out of. See
	 * {@see \GatherGrove\Courses\Frontend\LessonContentRenderer::render_form()}.
	 */
	private const FORM_UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

	/**
	 * The spacer block's sizes — token steps, never raw pixels, so a spacer
	 * scales with the studio's spacing scale like every other gap in the player.
	 * Mirrored by the `.gg-courses-lesson__spacer--*` rules in player.css.
	 */
	public const SPACER_SIZES = array( 'sm', 'md', 'lg', 'xl' );

	/**
	 * The divider block's styles. Mirrored by `.gg-courses-lesson__divider--*`.
	 */
	public const DIVIDER_STYLES = array( 'line', 'dots', 'short' );

	/**
	 * Block types that may carry `in_resources` — "Also show in Resources".
	 *
	 * The things a student comes BACK to: the practice video, the audio track,
	 * the handout. Deliberately not the rest: a text block is the lesson itself
	 * (the lesson is one click away); a form carries `completes_lesson`, and a
	 * second copy in the library would be a second place to submit it; a
	 * gallery is illustration in the lesson's flow with no label to list it
	 * by; a spacer or divider is layout. Mirrored by `RESOURCE_TYPES` in
	 * builder.js, which only offers the toggle on these.
	 */
	public const RESOURCE_BLOCK_TYPES = array( 'video', 'audio', 'file', 'materials' );

	/**
	 * The practice card's text fields on an audio block and their caps, in
	 * characters. A title and a byline are one line; the description is a
	 * short paragraph, not a second text block.
	 */
	public const AUDIO_CARD_TEXT = array(
		'title'       => 160,
		'teacher'     => 120,
		'description' => 1000,
	);

	public function __construct(
		private readonly Sanitizer $sanitizer,
		private readonly LessonContentMigration $migration,
		private readonly MarkdownConverter $markdown
	) {}

	/**
	 * @param string               $content_type The lesson's content_type — selects the primary piece when $raw is a v1 payload; unused for v2 input.
	 * @param array<string, mixed> $raw          The editor's content payload (v1 or v2).
	 * @return array<string, mixed>              The sanitized, versioned (v2) content_json array.
	 */
	public function sanitize( string $content_type, array $raw ): array {
		$v2 = $this->migration->to_v2( $content_type, $raw );

		$blocks = array();
		foreach ( $v2['blocks'] as $block ) {
			$clean = $this->sanitize_block( $block );
			if ( null !== $clean ) {
				$blocks[] = $clean;
			}
			if ( count( $blocks ) >= self::BLOCKS_MAX ) {
				break;
			}
		}

		$out = array(
			'version' => 2,
			'blocks'  => $blocks,
		);

		$transcript = (string) ( $v2['transcript'] ?? '' );
		if ( '' !== trim( $transcript ) ) {
			$out['transcript'] = wp_kses_post( $transcript );
		}

		// The lesson's own image — its thumbnail in the course nav and the
		// Curriculum widget when the course shows thumbnails. A URL,
		// lesson-level like the transcript; kept only when set, so a lesson
		// without one saves byte-identically.
		$image = is_scalar( $v2['image'] ?? null ) ? $this->sanitizer->url( (string) $v2['image'] ) : '';
		if ( '' !== $image ) {
			$out['image'] = $image;
		}

		return $out;
	}

	/**
	 * Derive the lesson's `content_type` column value from sanitized v2
	 * content: the first media block's type (video / audio / image_gallery /
	 * file), else 'text'. The column is v1-era back-compat — widgets and the
	 * player nav key icons/labels off it — so it tracks the lesson's leading
	 * media. A materials block is supplementary downloads, not primary media,
	 * and never drives the type.
	 *
	 * @param array<string, mixed> $content Sanitized v2 content (the return of {@see self::sanitize()}).
	 */
	public function derive_content_type( array $content ): string {
		$map = array(
			'video'   => 'video',
			'audio'   => 'audio',
			'gallery' => 'image_gallery',
			'file'    => 'file',
		);

		$blocks = is_array( $content['blocks'] ?? null ) ? $content['blocks'] : array();
		foreach ( $blocks as $block ) {
			$type = is_array( $block ) ? (string) ( $block['type'] ?? '' ) : '';
			if ( isset( $map[ $type ] ) ) {
				return $map[ $type ];
			}
		}

		return 'text';
	}

	/**
	 * Sanitize one block. Returns null to drop it: unknown type, malformed
	 * data, or nothing left after sanitization (an empty block renders
	 * nothing — same as an empty v1 field, which stored no key).
	 *
	 * @param array<string, mixed> $block
	 * @return array{id:string, type:string, data:array<string, mixed>}|null
	 */
	private function sanitize_block( array $block ): ?array {
		$type = (string) ( $block['type'] ?? '' );
		$data = is_array( $block['data'] ?? null ) ? $block['data'] : array();

		$clean = match ( $type ) {
			'text'        => $this->sanitize_text_data( $data ),
			'video'       => $this->sanitize_media_data( $data, 'video' ),
			'audio'       => $this->sanitize_media_data( $data, 'audio' ),
			'file'        => $this->sanitize_file_data( $data ),
			'gallery'     => $this->sanitize_gallery_data( $data ),
			'materials'   => $this->sanitize_materials_data( $data ),
			'form'        => $this->sanitize_form_data( $data ),
			'interactive' => $this->sanitize_interactive_data( $data ),
			'spacer'      => $this->sanitize_spacer_data( $data ),
			'divider'     => $this->sanitize_divider_data( $data ),
			default       => null,
		};

		if ( null === $clean ) {
			return null;
		}

		// "Also show in Resources" — kept only as a literal `true` on a block
		// type that can be listed there. Never written as `false`: absent is
		// "off", so every block authored before this toggle stores exactly
		// what it always did and nothing needs backfilling.
		if ( in_array( $type, self::RESOURCE_BLOCK_TYPES, true ) && self::is_on( $data['in_resources'] ?? null ) ) {
			$clean['in_resources'] = true;
		}

		return array(
			'id'   => $this->block_id( $block ),
			'type' => $type,
			'data' => $clean,
		);
	}

	/**
	 * A JSON boolean arrives as a boolean; the importer or a form post may send
	 * 1 / "1" / "true". Anything else — including "false" and "0" — is off.
	 */
	private static function is_on( mixed $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_int( $value ) ) {
			return 1 === $value;
		}

		return is_string( $value ) && in_array( strtolower( trim( $value ) ), array( '1', 'true', 'yes', 'on' ), true );
	}

	/**
	 * Block ids are client-generated short strings, stable across saves (the
	 * builder round-trips them; future block-level features can key off them).
	 * Server-side we only constrain the alphabet/length and backfill a fresh
	 * id when the client sent none or garbage.
	 *
	 * @param array<string, mixed> $block
	 */
	private function block_id( array $block ): string {
		$id = (string) preg_replace( '/[^A-Za-z0-9_-]/', '', (string) ( $block['id'] ?? '' ) );
		$id = substr( $id, 0, 40 );

		return '' !== $id ? $id : uniqid( 'b' );
	}

	/**
	 * Text block: `format` html (default) or md. HTML is sanitized through
	 * `wp_kses_post` exactly like a v1 body. Markdown keeps the author's
	 * `source` losslessly and stores render-ready `html` — Parsedown safe
	 * mode output passed through the SAME `wp_kses_post`.
	 *
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>|null
	 */
	private function sanitize_text_data( array $data ): ?array {
		$format = 'md' === ( $data['format'] ?? '' ) ? 'md' : 'html';

		if ( 'md' === $format ) {
			$source = (string) ( $data['source'] ?? '' );
			if ( '' === trim( $source ) ) {
				return null;
			}

			return array(
				'format' => 'md',
				'source' => $source,
				'html'   => wp_kses_post( $this->markdown->to_html( $source ) ),
			);
		}

		$html = (string) ( $data['html'] ?? '' );
		if ( '' === trim( $html ) ) {
			return null;
		}

		return array(
			'format' => 'html',
			'html'   => wp_kses_post( $html ),
		);
	}

	/**
	 * Video / audio block: `{ url, watch_percent? }` — the v1 `video_url` /
	 * `audio_url` treatment, plus the per-block completion gate.
	 *
	 * `watch_percent` is **per-block opt-in**, the same shape and for the same
	 * reason as `completes_lesson` on the form block below: a lesson can hold a
	 * main video that should gate completion *and* a ten-second pronunciation
	 * aside that should not, so the threshold belongs on the block, not on the
	 * lesson. Absent = ungated; an int 1–100 = gates at that coverage. One key, no
	 * redundant boolean-plus-int.
	 *
	 * Storing it here rather than as a column on `wp_gg_courses_lessons` is what
	 * keeps this feature free of schema change entirely: `content_json` is a
	 * versioned JSON column and an additive optional key on a block's `data` is
	 * backward-compatible. Old payloads simply lack it, which is why **existing
	 * media stays ungated forever and must never be backfilled**. No version bump
	 * either — v2 marked a structural change (single-block → ordered blocks); this
	 * is purely additive.
	 *
	 * It is also dropped on a URL that is not trackable ({@see WatchGate}) — a
	 * provider embed renders as the provider's iframe, which cannot report
	 * coverage, so a gate there could never be satisfied.
	 *
	 * Out-of-range values are dropped rather than clamped. A silently-clamped 0 or
	 * 900 would leave the author with a gate they did not ask for on content they
	 * thought was open; dropping it fails toward ungated, which is the behavior
	 * every lesson has today.
	 *
	 * The value is authoring intent, never authorization: completion is granted by
	 * re-reading this stored block server-side, never from what the client says it
	 * watched.
	 *
	 * `poster` (video only) is an optional image URL shown before playback on a
	 * direct-URL video — the frame the builder captured from the file, or an
	 * image the author chose. Dropped when empty or not a URL; never carried on
	 * audio, which has no picture to put it on. Provider embeds (YouTube, Vimeo)
	 * bring their own thumbnail, so the renderer only emits it on our own
	 * `<video>` element.
	 *
	 * The **practice card** (audio only): `cover` (an image URL), `title`,
	 * `teacher` (the byline under the title, "with Alana") and `description`
	 * (plain text, newlines kept). With any of them set the renderer draws the
	 * audio as a card — square cover art, title, teacher line, the player, the
	 * description — instead of the bare strip. All optional and stored only when
	 * non-empty, so an audio block authored before them saves byte-identically
	 * and renders exactly as it did.
	 *
	 * @param array<string, mixed> $data
	 * @param string               $type 'video' or 'audio'.
	 * @return array<string, mixed>|null
	 */
	private function sanitize_media_data( array $data, string $type ): ?array {
		$url = $this->sanitizer->url( (string) ( $data['url'] ?? '' ) );
		if ( '' === $url ) {
			return null;
		}

		$clean = array( 'url' => $url );

		if ( 'video' === $type && is_scalar( $data['poster'] ?? null ) ) {
			$poster = $this->sanitizer->url( (string) $data['poster'] );
			if ( '' !== $poster ) {
				$clean['poster'] = $poster;
			}
		}

		if ( 'audio' === $type ) {
			$clean += $this->sanitize_audio_card( $data );
		}

		if ( isset( $data['watch_percent'] ) && '' !== $data['watch_percent'] && null !== $data['watch_percent'] ) {
			$percent = (int) $data['watch_percent'];
			// Only on media that can report coverage ({@see WatchGate}): a threshold
			// on a YouTube/Vimeo/Spotify embed is a gate nobody can ever satisfy.
			if ( $percent >= 1 && $percent <= 100 && WatchGate::is_trackable_url( $url ) ) {
				$clean['watch_percent'] = $percent;
			}
		}

		return $clean;
	}

	/**
	 * The practice-card fields of an audio block, each only when non-empty.
	 *
	 * @param array<string, mixed> $data
	 * @return array<string, string>
	 */
	private function sanitize_audio_card( array $data ): array {
		$out = array();

		$cover = is_scalar( $data['cover'] ?? null ) ? $this->sanitizer->url( (string) $data['cover'] ) : '';
		if ( '' !== $cover ) {
			$out['cover'] = $cover;
		}

		foreach ( self::AUDIO_CARD_TEXT as $key => $max ) {
			if ( ! is_scalar( $data[ $key ] ?? null ) ) {
				continue;
			}
			$value = 'description' === $key
				? $this->sanitizer->textarea( (string) $data[ $key ] )
				: $this->sanitizer->text( (string) $data[ $key ] );
			$value = trim( mb_substr( $value, 0, $max ) );
			if ( '' !== $value ) {
				$out[ $key ] = $value;
			}
		}

		return $out;
	}

	/**
	 * File block: `{ url, label }` — the v1 `file` treatment.
	 *
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>|null
	 */
	private function sanitize_file_data( array $data ): ?array {
		$url = $this->sanitizer->url( (string) ( $data['url'] ?? '' ) );
		if ( '' === $url ) {
			return null;
		}

		return array(
			'url'   => $url,
			'label' => $this->sanitizer->text( (string) ( $data['label'] ?? '' ) ),
		);
	}

	/**
	 * Gallery block: `{ images: [ { url, alt } ] }` — the v1 `gallery` treatment.
	 *
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>|null
	 */
	private function sanitize_gallery_data( array $data ): ?array {
		$images = $this->sanitize_gallery( is_array( $data['images'] ?? null ) ? $data['images'] : array() );
		if ( array() === $images ) {
			return null;
		}

		return array( 'images' => $images );
	}

	/**
	 * Materials block: `{ items: [ { url, label } ] }` — the v1 `materials`
	 * treatment including the {@see self::MATERIALS_MAX} cap.
	 *
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>|null
	 */
	private function sanitize_materials_data( array $data ): ?array {
		$items = $this->sanitize_materials( is_array( $data['items'] ?? null ) ? $data['items'] : array() );
		if ( array() === $items ) {
			return null;
		}

		return array( 'items' => $items );
	}

	/**
	 * Sanitize a gallery list into `{ url, alt }` entries, dropping urlless rows.
	 *
	 * @param array<int, mixed> $images
	 * @return list<array{url:string, alt:string}>
	 */
	private function sanitize_gallery( array $images ): array {
		$out = array();
		foreach ( $images as $image ) {
			if ( ! is_array( $image ) ) {
				continue;
			}
			$url = $this->sanitizer->url( (string) ( $image['url'] ?? '' ) );
			if ( '' === $url ) {
				continue;
			}
			$out[] = array(
				'url' => $url,
				'alt' => $this->sanitizer->text( (string) ( $image['alt'] ?? '' ) ),
			);
		}

		return $out;
	}

	/**
	 * Sanitize the materials list into `{ url, label }` entries — the same URL
	 * treatment as a file block — dropping urlless rows and capping the list at
	 * {@see self::MATERIALS_MAX}.
	 *
	 * @param array<int, mixed> $materials
	 * @return list<array{url:string, label:string}>
	 */
	private function sanitize_materials( array $materials ): array {
		$out = array();
		foreach ( $materials as $material ) {
			if ( ! is_array( $material ) ) {
				continue;
			}
			$url = $this->sanitizer->url( (string) ( $material['url'] ?? '' ) );
			if ( '' === $url ) {
				continue;
			}
			$out[] = array(
				'url'   => $url,
				'label' => $this->sanitizer->text( (string) ( $material['label'] ?? '' ) ),
			);
			if ( count( $out ) >= self::MATERIALS_MAX ) {
				break;
			}
		}

		return $out;
	}

	/**
	 * Form block: `{ form_uuid, completes_lesson }` — an embedded GG Forms form.
	 *
	 * `form_uuid` is validated against {@see self::FORM_UUID_PATTERN} rather than
	 * merely sanitized: a block whose uuid is malformed is dropped outright. The
	 * existence of the form is deliberately NOT checked here — Forms may be
	 * inactive at authoring time, and the write path must not couple to a sibling
	 * plugin's tables. The renderer resolves (or gracefully skips) at read time.
	 *
	 * `completes_lesson` is per-block opt-in: a terminal survey should finish the
	 * lesson, a mid-lesson reflection prompt should not. Default false.
	 *
	 * @param array<string, mixed> $data
	 * @return array{form_uuid:string, completes_lesson:bool}|null
	 */
	private function sanitize_form_data( array $data ): ?array {
		$uuid = strtolower( trim( (string) ( $data['form_uuid'] ?? '' ) ) );
		if ( 1 !== preg_match( self::FORM_UUID_PATTERN, $uuid ) ) {
			return null;
		}

		return array(
			'form_uuid'        => $uuid,
			'completes_lesson' => (bool) ( $data['completes_lesson'] ?? false ),
		);
	}

	/**
	 * Interactive block: `{ widget, config, caption?, completes_lesson? }` — a
	 * live widget from core's Interactive registry
	 * (`courses-interactive-and-listening-spec-draft.md` §1.2).
	 *
	 * - `widget` must be a well-formed slug or the block is dropped.
	 * - `config` goes through core's `Interactive\Config::sanitize()`: checked
	 *   against the widget's own option schema when it is registered, shape
	 *   and size rules only when it is not (its plugin deactivated), so
	 *   reactivating restores the block intact. Over the 32 KB cap → dropped
	 *   whole, never truncated into something the author didn't write.
	 * - `completes_lesson` is a literal `true` or absent (the `in_resources`
	 *   convention), and dropped when the registered widget can't signal
	 *   completion. Kept as stored while the widget is unregistered;
	 *   {@see InteractiveGate} treats that as ungated anyway.
	 *
	 * Kept whatever this site's build offers, so a block survives a downgrade
	 * and comes back on an upgrade; the renderer decides what shows.
	 *
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>|null
	 */
	private function sanitize_interactive_data( array $data ): ?array {
		if ( ! class_exists( InteractiveConfig::class ) ) {
			return null;
		}

		$widget = is_scalar( $data['widget'] ?? null ) ? strtolower( trim( (string) $data['widget'] ) ) : '';
		if ( ! InteractiveConfig::valid_slug( $widget ) ) {
			return null;
		}

		$config = InteractiveConfig::sanitize( $widget, $data['config'] ?? array() );
		if ( null === $config ) {
			return null;
		}

		// An empty config is an empty JSON object, not an empty list.
		$clean = array(
			'widget' => $widget,
			'config' => array() === $config ? new \stdClass() : $config,
		);

		$caption = is_scalar( $data['caption'] ?? null ) ? mb_substr( $this->sanitizer->text( (string) $data['caption'] ), 0, 300 ) : '';
		if ( '' !== $caption ) {
			$clean['caption'] = $caption;
		}

		if ( self::is_on( $data['completes_lesson'] ?? null ) ) {
			$registered = WidgetRegistry::get( $widget );
			if ( null === $registered || ! empty( $registered['can_complete'] ) ) {
				$clean['completes_lesson'] = true;
			}
		}

		return $clean;
	}

	/**
	 * Spacer block: `{ size }` — an author-placed vertical gap.
	 *
	 * Exists because the player's rhythm is otherwise uniform by design (every
	 * block sits one `--gg-space-4` step below the last), and an author who
	 * wants breathing room before a section used to get it only by accident —
	 * the old per-type margins on Materials and Form blocks. Those are gone;
	 * this is the deliberate replacement. Sizes are token steps
	 * ({@see self::SPACER_SIZES}); an unknown size falls back to `md` rather
	 * than dropping the block, since an author who added a spacer wanted *a*
	 * gap. A spacer is never "empty", so it is never dropped.
	 *
	 * @param array<string, mixed> $data
	 * @return array{size:string}
	 */
	private function sanitize_spacer_data( array $data ): array {
		$size = is_scalar( $data['size'] ?? null ) ? strtolower( trim( (string) $data['size'] ) ) : '';

		return array( 'size' => in_array( $size, self::SPACER_SIZES, true ) ? $size : 'md' );
	}

	/**
	 * Divider block: `{ style }` — an author-placed horizontal rule.
	 *
	 * Same reasoning as the spacer: the Materials block used to draw its own
	 * border-top, which read as a divider that appeared "randomly" before some
	 * sections and not others. Now a line appears exactly where the author put
	 * one. Unknown styles fall back to `line`.
	 *
	 * @param array<string, mixed> $data
	 * @return array{style:string}
	 */
	private function sanitize_divider_data( array $data ): array {
		$style = is_scalar( $data['style'] ?? null ) ? strtolower( trim( (string) $data['style'] ) ) : '';

		return array( 'style' => in_array( $style, self::DIVIDER_STYLES, true ) ? $style : 'line' );
	}
}
