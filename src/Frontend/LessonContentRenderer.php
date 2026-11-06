<?php
/**
 * Renders a lesson's block content body to safe HTML.
 *
 * @package GatherGrove\Courses\Frontend
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Frontend;

use GatherGrove\Core\Interactive\Renderer as InteractiveRenderer;
use GatherGrove\Core\Player\Renderer as PlayerRenderer;
use GatherGrove\Core\Interactive\StateContext;
use GatherGrove\Courses\Lessons\InteractiveGate;
use GatherGrove\Courses\Lessons\LessonContentMigration;
use GatherGrove\Courses\Lessons\LessonContentSanitizer;
use GatherGrove\Courses\Lessons\WatchGate;
use GatherGrove\Courses\Support\Kses;
use GatherGrove\Courses\Support\Sanitizer;
use GatherGrove\Courses\Support\Wording;

/**
 * Turns a lesson's `content_json` payload into escaped HTML for the player.
 * Audio and video are **embed-only** (Vimeo, YouTube, native HTML5 from URL);
 * Courses never hosts media.
 *
 * `content_json` shape (internal, versioned per the migration convention that
 * JSON columns always carry a `version` key — Migration_001), v2 as of the
 * multi-block lessons work:
 *
 *   { "version": 2,
 *     "blocks": [ { "id": "…", "type": "…", "data": { … } } ],
 *     "transcript"?: "<rich html>" }                        // optional trailer
 *
 * Block types and their `data` (written by
 * {@see \GatherGrove\Courses\Lessons\LessonContentSanitizer} — the write-side
 * mirror of this class; the shape is defined in exactly these two paired files):
 *
 *   text      — { format: 'html'|'md', source?, html }  html is render-ready
 *   video     — { url, watch_percent?, poster?, in_resources? } oembed / direct URL
 *   audio     — { url, watch_percent?, cover?, title?, teacher?, description?, in_resources? }
 *               oembed / direct URL; with any card field, the practice card
 *   file      — { url, label, in_resources? }            download button
 *   gallery   — { images: [ { url, alt } ] }
 *   materials — { items: [ { url, label } ], in_resources? } titled download list
 *   form      — { form_uuid, completes_lesson }          GG Forms embed
 *   spacer    — { size }                                 author-placed gap
 *   divider   — { style }                                author-placed rule
 *
 * `in_resources` changes nothing here — the lesson renders the block exactly
 * as before; it only decides whether {@see \GatherGrove\Courses\Resources\ResourceLibrary}
 * lists the block in the Resources tab too.
 *
 * Blocks render in stored order; the transcript renders last. v1 payloads
 * (old rows) are accepted and migrated in memory through the shared
 * {@see LessonContentMigration} — never rewritten here.
 *
 * Every value is escaped at output: rich text through `wp_kses_post`, URLs
 * through `esc_url`, attributes through `esc_attr`. Embeds go through
 * `wp_oembed_get()` (provider allow-list); a direct media URL gets our own
 * `<video>`/`<audio>` element (see {@see self::render_embed()} for why it is ours
 * and not WordPress's `[video]` shortcode) with a plain link as the last resort.
 *
 * Two block types are deliberately **not** passed through `wp_kses_post`: embeds
 * (provider markup from `wp_oembed_get()`) and forms (sibling-plugin markup from
 * the `[gather_grove_form]` shortcode). `wp_kses_post` strips `<form>`/`<input>`,
 * so running it over a form would silently destroy it. Both sources escape their
 * own output; neither carries lesson-author input.
 */
final class LessonContentRenderer {

	public function __construct(
		private readonly Sanitizer $sanitizer,
		private readonly LessonContentMigration $migration
	) {}

	/**
	 * Render the content body for a lesson: every block, in order. Always
	 * returns a string (possibly an empty-state note) so the caller can echo
	 * it unconditionally. The transcript is NOT part of the body — callers
	 * append {@see self::render_transcript()} after it.
	 *
	 * @param string                                                                               $content_type The lesson's stored content_type (selects the primary piece of a v1 payload).
	 * @param array<string, mixed>|null                                                            $content      Decoded content_json (v1 or v2), or null.
	 * @param array{lesson_id?:int, course_id?:int, steps?:list<string>, steps_done?:list<string>} $context Placement identifiers for context-aware blocks (currently `form`), plus the player's step check-offs: `steps` names the blocks that get a Done toggle after them, `steps_done` the ones the member has ticked. Optional — blocks that don't need it are unaffected.
	 */
	public function render_body( string $content_type, ?array $content, array $context = array() ): string {
		$v2 = $this->migration->to_v2( $content_type, $content ?? array() );

		$html = '';
		foreach ( self::merge_adjacent_materials( $v2['blocks'] ) as $block ) {
			$html .= $this->render_block( $block, $context );
		}

		if ( '' === trim( $html ) ) {
			return '<p class="gg-courses-lesson__empty">' . esc_html( sprintf( /* translators: %s: the studio's word for a lesson, lowercase. */ __( 'This %s has no content yet.', 'gather-grove-courses' ), Wording::lower( 'lesson' ) ) ) . '</p>';
		}

		return $html;
	}

	/**
	 * Fold back-to-back Materials blocks into one, so the member sees one
	 * "Materials" card with a row of buttons instead of the heading repeated
	 * over every download (chakrabreathing: "Materials · Week 1 at a glance ·
	 * Materials · Week 1 workbook"). Render-only — the stored content and the
	 * builder keep the author's blocks exactly as they made them.
	 *
	 * @param list<array<string, mixed>> $blocks
	 * @return list<array<string, mixed>>
	 */
	private static function merge_adjacent_materials( array $blocks ): array {
		$out = array();
		foreach ( $blocks as $block ) {
			$last = count( $out ) - 1;
			if ( 'materials' === ( $block['type'] ?? '' ) && $last >= 0 && 'materials' === ( $out[ $last ]['type'] ?? '' ) ) {
				$items = is_array( $block['data']['items'] ?? null ) ? $block['data']['items'] : array();
				$prior = is_array( $out[ $last ]['data']['items'] ?? null ) ? $out[ $last ]['data']['items'] : array();

				$out[ $last ]['data']['items'] = array_merge( $prior, $items );
				continue;
			}
			$out[] = $block;
		}

		return $out;
	}

	/**
	 * Render a single block. Unknown types render nothing (the sanitizer
	 * already drops them on save; this is the read-side belt to that brace).
	 *
	 * @param array<string, mixed>                  $block
	 * @param array{lesson_id?:int, course_id?:int} $context Placement identifiers, threaded from {@see self::render_body()}.
	 */
	private function render_block( array $block, array $context = array() ): string {
		$data = is_array( $block['data'] ?? null ) ? $block['data'] : array();

		$html = match ( (string) ( $block['type'] ?? '' ) ) {
			'text'        => $this->render_text_block( $data ),
			'video'       => $this->render_video( $data, (string) ( $block['id'] ?? '' ), (int) ( $context['lesson_id'] ?? 0 ) ),
			'audio'       => $this->render_audio( $data, (string) ( $block['id'] ?? '' ), (int) ( $context['lesson_id'] ?? 0 ) ),
			'file'        => $this->render_file( $data ),
			'gallery'     => $this->render_gallery( is_array( $data['images'] ?? null ) ? $data['images'] : array() ),
			'materials'   => $this->render_materials_list( is_array( $data['items'] ?? null ) ? $data['items'] : array() ),
			'form'        => $this->render_form( $data, $context ),
			'interactive' => $this->render_interactive( $data, (string) ( $block['id'] ?? '' ), $context ),
			'spacer'      => $this->render_spacer( $data ),
			'divider'     => $this->render_divider( $data ),
			default       => '',
		};

		$block_id = (string) ( $block['id'] ?? '' );
		if ( '' !== $html && '' !== $block_id && in_array( $block_id, $context['steps'] ?? array(), true ) ) {
			// One card: the player and its Done toggle read as one thing, not a
			// video followed by a stray button (player.css draws the card).
			$html = '<div class="gg-courses-media-card">'
				. $html
				. self::render_step_toggle( $block_id, in_array( $block_id, $context['steps_done'] ?? array(), true ) )
				. '</div>';
		}

		return $html;
	}

	/**
	 * The Done toggle under a step (a video inside a multi-video lesson, when
	 * the course has step check-offs on — `Progress\StepChecks`).
	 *
	 * A real `<button>` with `aria-pressed`, so it reads as a toggle to a
	 * screen reader; `player.js` posts it to `/steps`. With no script it is
	 * inert, like Mark complete.
	 */
	public static function render_step_toggle( string $block_id, bool $done ): string {
		return '<div class="gg-courses-step">'
			. '<button type="button" class="gg-courses-step__toggle' . ( $done ? ' is-done' : '' ) . '"'
			. ' data-gg-step="' . esc_attr( $block_id ) . '"'
			. ' aria-pressed="' . ( $done ? 'true' : 'false' ) . '">'
			. '<span class="gg-courses-step__box" aria-hidden="true">' . ( $done ? '✓' : '' ) . '</span>'
			. '<span class="gg-courses-step__label">' . esc_html( $done ? __( 'Done', 'gather-grove-courses' ) : __( 'Mark done', 'gather-grove-courses' ) ) . '</span>'
			. '</button></div>';
	}

	/**
	 * Spacer block — an empty, presentational element whose height comes from
	 * its size modifier (player.css maps `--sm`…`--xl` onto spacing tokens).
	 * `aria-hidden` because it carries nothing a screen reader should announce.
	 * The size is whitelisted again here (read-side belt to the sanitizer's
	 * brace) so a stored value can never become an arbitrary class name.
	 *
	 * @param array<string, mixed> $data
	 */
	private function render_spacer( array $data ): string {
		$size = (string) ( $data['size'] ?? 'md' );
		if ( ! in_array( $size, LessonContentSanitizer::SPACER_SIZES, true ) ) {
			$size = 'md';
		}

		return '<div class="gg-courses-lesson__spacer gg-courses-lesson__spacer--' . esc_attr( $size ) . '" aria-hidden="true"></div>';
	}

	/**
	 * Divider block — a real `<hr>`, so it keeps its separator semantics for
	 * assistive tech, with a style modifier the stylesheet draws.
	 *
	 * @param array<string, mixed> $data
	 */
	private function render_divider( array $data ): string {
		$style = (string) ( $data['style'] ?? 'line' );
		if ( ! in_array( $style, LessonContentSanitizer::DIVIDER_STYLES, true ) ) {
			$style = 'line';
		}

		return '<hr class="gg-courses-lesson__divider gg-courses-lesson__divider--' . esc_attr( $style ) . '" />';
	}

	/**
	 * Text block. A Markdown block's `html` is already paragraph-structured
	 * (Parsedown output) so it skips `wpautop`; authored HTML keeps the v1
	 * treatment (`wpautop` paragraph-wraps plain newlines so unformatted text
	 * still reads). Both pass `wp_kses_post` at output — same as v1.
	 *
	 * @param array<string, mixed> $data
	 */
	private function render_text_block( array $data ): string {
		$html = trim( (string) ( $data['html'] ?? '' ) );
		if ( '' === $html ) {
			return '';
		}

		if ( 'md' === ( $data['format'] ?? '' ) ) {
			return '<div class="gg-courses-lesson__text">' . wp_kses_post( $html ) . '</div>';
		}

		return $this->render_text( $html );
	}

	/**
	 * Render the transcript block (collapsible) if a transcript is present.
	 * Returns an empty string when there is none — courses-spec §4.1 "transcript
	 * area (if provided)". The transcript is lesson-level (a trailer after the
	 * blocks), not a block.
	 *
	 * @param array<string, mixed>|null $content Decoded content_json, or null.
	 */
	public function render_transcript( ?array $content ): string {
		$transcript = is_array( $content ) ? trim( (string) ( $content['transcript'] ?? '' ) ) : '';
		if ( '' === $transcript ) {
			return '';
		}

		return '<details class="gg-courses-lesson__transcript">'
			. '<summary class="gg-courses-lesson__transcript-toggle">' . esc_html__( 'Transcript', 'gather-grove-courses' ) . '</summary>'
			. '<div class="gg-courses-lesson__transcript-body">' . wp_kses_post( wpautop( $transcript ) ) . '</div>'
			. '</details>';
	}

	/**
	 * Rich-text body. `wp_kses_post` strips anything not allowed in post content;
	 * `wpautop` paragraph-wraps plain newlines so unformatted text still reads.
	 */
	private function render_text( string $body ): string {
		$body = trim( $body );
		if ( '' === $body ) {
			return '';
		}

		return '<div class="gg-courses-lesson__text">' . wp_kses_post( wpautop( $body ) ) . '</div>';
	}

	/**
	 * Render a Session recording for the recording-watch flow (courses-spec §3.2).
	 * A recording is a video by nature, so it shares the video embed path; the
	 * distinct wrapper class lets the player frame it as a recording panel.
	 *
	 * **Never watch-gated (D11), and not an oversight.** A `recording_url` comes
	 * from Booking's session row and is very often a Vimeo or Zoom link, which
	 * takes the oembed branch — so for most real recordings we do not own the
	 * player and no coverage signal exists to gate on. A gate that silently does
	 * nothing on the common case is worse than no gate. The recording panel keeps
	 * its manual "Mark as watched" button and its own `recording_watched` source,
	 * which must stay distinguishable from `media_watched` in the ledger.
	 */
	public function render_recording( string $url ): string {
		return $this->render_embed( $url, 'gg-courses-lesson__recording-player', 'video' );
	}

	/**
	 * Render one piece of media outside a lesson — the seam the Elementor media
	 * widgets call.
	 *
	 * Exists so those widgets **reuse this renderer instead of hand-rolling a
	 * `<video>` tag**. A second copy of that markup would be a second place for
	 * `playsinline`, the fallback link, the oEmbed branch or an escaping rule to
	 * drift out of step, and the drift would show up as "the player behaves
	 * differently on landing pages" long after the change that caused it.
	 *
	 * Deliberately narrow. It takes a URL and a type and nothing else: no lesson,
	 * no block id, no watch threshold. That is not an oversight — a widget has no
	 * lesson to complete and no block to key a resume position on, and passing
	 * none is what makes {@see \GatherGrove\Courses\Frontend\PlayerView} the
	 * only thing that can produce a gated element. `media.js` already treats the
	 * absence of those attributes as "persist nothing, gate nothing", so the
	 * correct behaviour falls out rather than being enforced twice.
	 *
	 * The player's Resources tab is the second caller, for exactly that reason:
	 * a lesson video replayed from the library must never count toward — or
	 * trip — the lesson's watch gate, and must not overwrite the resume point
	 * the member has inside the lesson.
	 *
	 * `$poster` and `$card` are the extras, and both are inert for gating:
	 * the frame a video block already carries, shown before playback on OUR
	 * element only, and an audio block's practice-card fields
	 * ({@see self::audio_card()}), so a track replayed from Resources looks
	 * the way it does in the lesson.
	 *
	 * @param string               $url    Direct media URL or a provider URL (oEmbed).
	 * @param string               $type   'video' or 'audio'; anything else is treated as video.
	 * @param string               $poster Optional poster image URL (video only).
	 * @param array<string, mixed> $card   Optional practice-card fields (audio only): cover, title, teacher, description.
	 */
	public function render_media( string $url, string $type, string $poster = '', array $card = array() ): string {
		$type = 'audio' === $type ? 'audio' : 'video';

		$html = $this->render_embed( $url, 'gg-courses-lesson__' . $type, $type, null, '', 0, 'video' === $type ? $poster : '' );

		return 'audio' === $type ? $this->audio_card( $html, $card ) : $html;
	}

	/**
	 * Video embed (YouTube / Vimeo via oembed; our own `<video>` from a direct URL).
	 *
	 * @param array<string, mixed> $data      The block's `{ url, watch_percent? }`.
	 * @param string               $block_id  The block's stored id.
	 * @param int                  $lesson_id The lesson this block belongs to.
	 */
	private function render_video( array $data, string $block_id = '', int $lesson_id = 0 ): string {
		return $this->render_embed(
			(string) ( $data['url'] ?? '' ),
			'gg-courses-lesson__video',
			'video',
			$this->watch_percent( $data ),
			$block_id,
			$lesson_id,
			is_scalar( $data['poster'] ?? null ) ? (string) $data['poster'] : ''
		);
	}

	/**
	 * Audio embed (provider oembed, or our own `<audio>` from a direct URL).
	 * Audio persisting across navigation (Appendix A.4) is **not** implemented and
	 * is not this method's business: today's lesson nav is server-rendered `<a
	 * href>` full page loads, so the element is destroyed on every move regardless
	 * of what it renders. A.4 needs client-side nav or an element hoisted outside
	 * the swapped region — its own slice, its own ADR.
	 *
	 * @param array<string, mixed> $data      The block's `{ url, watch_percent? }`.
	 * @param string               $block_id  The block's stored id.
	 * @param int                  $lesson_id The lesson this block belongs to.
	 */
	private function render_audio( array $data, string $block_id = '', int $lesson_id = 0 ): string {
		$player = $this->render_embed(
			(string) ( $data['url'] ?? '' ),
			'gg-courses-lesson__audio',
			'audio',
			$this->watch_percent( $data ),
			$block_id,
			$lesson_id
		);

		return $this->audio_card( $player, $data );
	}

	/**
	 * The practice card around an audio player: square cover art, the title,
	 * the teacher line, the player, then a short description (Mindvalley's
	 * daily-practice card is the model). The player inside is untouched, so
	 * resume, the watch gate and the step toggle work exactly as on a bare
	 * strip, and the ±15 s buttons come with core's strip.
	 *
	 * With no card field set, the player is returned as it came: an audio
	 * block authored before the card renders byte-for-byte as it did.
	 *
	 * The cover is decorative (`alt=""`): the title beside it already names
	 * the track, and reading it twice helps nobody.
	 *
	 * @param string               $player The rendered player ('' when the URL was unusable).
	 * @param array<string, mixed> $data   The block's data (cover, title, teacher, description).
	 */
	private function audio_card( string $player, array $data ): string {
		if ( '' === $player ) {
			return '';
		}

		$cover = is_scalar( $data['cover'] ?? null ) ? $this->sanitizer->url( (string) $data['cover'] ) : '';
		$text  = array();
		foreach ( array_keys( LessonContentSanitizer::AUDIO_CARD_TEXT ) as $key ) {
			$text[ $key ] = is_scalar( $data[ $key ] ?? null ) ? trim( (string) $data[ $key ] ) : '';
		}

		if ( '' === $cover && '' === implode( '', $text ) ) {
			return $player;
		}

		$html = '<div class="gg-courses-audio-card' . ( '' !== $cover ? ' gg-courses-audio-card--cover' : '' ) . '">';
		if ( '' !== $cover ) {
			$html .= '<img class="gg-courses-audio-card__cover" src="' . esc_url( $cover ) . '" alt="" loading="lazy" decoding="async" />';
		}

		$html .= '<div class="gg-courses-audio-card__body">';
		if ( '' !== $text['title'] || '' !== $text['teacher'] ) {
			$html .= '<div class="gg-courses-audio-card__head">';
			if ( '' !== $text['title'] ) {
				$html .= '<p class="gg-courses-audio-card__title">' . esc_html( $text['title'] ) . '</p>';
			}
			if ( '' !== $text['teacher'] ) {
				$html .= '<p class="gg-courses-audio-card__teacher">' . esc_html( $text['teacher'] ) . '</p>';
			}
			$html .= '</div>';
		}
		$html .= $player;
		if ( '' !== $text['description'] ) {
			$html .= '<p class="gg-courses-audio-card__description">' . nl2br( esc_html( $text['description'] ), false ) . '</p>';
		}
		$html .= '</div></div>';

		return $html;
	}

	/**
	 * The block's completion-gating threshold, or null when it is ungated (D6).
	 *
	 * Delegates to {@see WatchGate::threshold()} — the same rule the progress
	 * route enforces and the player uses to disable the button, so the element
	 * advertises a gate exactly when the server will require one. Out of range,
	 * absent, or on a URL we cannot track (a provider embed) ⇒ ungated. This only
	 * decides what the element advertises; whether a completion is honored is
	 * decided server-side by re-reading `content_json`, never from this attribute.
	 *
	 * @param array<string, mixed> $data
	 */
	private function watch_percent( array $data ): ?int {
		return WatchGate::threshold( $data );
	}

	/**
	 * Shared media embed. Two branches, and which one runs is decided entirely by
	 * whether the URL is something an oembed provider claims:
	 *
	 *   - **Provider URL** (YouTube, Vimeo) → `wp_oembed_get()`, byte-identical to
	 *     what it has always emitted. Provider markup, provider player, provider
	 *     controls. We do not drive their iframe APIs (native-media-player kickoff
	 *     D1): it would cost `enablejsapi=1`, a third-party script per lesson and
	 *     Vimeo's paid-tier gating on `setPlaybackRate()`, all to reproduce a
	 *     control the viewer already has two clicks away in the provider's own gear
	 *     menu. A studio on Vimeo therefore gets no speed button from us, and that
	 *     is the intended outcome, not a gap.
	 *   - **Direct URL** (media library, own CDN, a raw `.mp4`/`.mp3`) → our own
	 *     element, below.
	 *
	 * **Why we emit the element instead of `[video]`/`[audio]` (D2).** That
	 * shortcode hands playback to WordPress's bundled MediaElement.js, whose build
	 * ships **no speed feature at all** (upstream has one; core's build does not),
	 * takes no `--gg-color-*` token, and looks like nothing else in the player. The
	 * studio asked for playback speed on self-hosted media and there is no flag
	 * that turns it on — so the control has to be ours, and once one control is
	 * ours the whole strip should be. Emitting our own element also stops
	 * MediaElement loading on course pages entirely: one fewer core script and
	 * stylesheet, and no skin to fight.
	 *
	 * Deliberately NOT done by filtering `wp_video_shortcode_override` — those
	 * filters are global and would change the studio's other pages and other
	 * plugins' media. This class already owns this markup.
	 *
	 * **`controls` is the floor, not the finished product (D3).** The native
	 * attribute ships in the server-rendered markup, so a member gets a working
	 * player with no JavaScript at all. `media.js` sets `controls = false` and
	 * mounts the custom strip only *after* it has taken over; if the script 404s,
	 * errors or is blocked, playback degrades to the browser's own controls rather
	 * than breaking — the same bargain `player.js` already makes for mark-complete.
	 * `[data-gg-media]` is that mount hook.
	 *
	 * @param string   $wrapper_class The lesson-scoped wrapper class for the media.
	 * @param string   $media_type    'video' or 'audio' — the element to emit.
	 * @param int|null $watch_percent Coverage threshold that gates completion on this
	 *                                block, or null when it is ungated (D6). Carried
	 *                                as data for `media.js`; enforcement is server-side.
	 * @param string   $block_id      The block's stored id, so a coverage signal can
	 *                                name which block it is about.
	 * @param int      $lesson_id     The owning lesson. Emitted so the client can key
	 *                                a resume position per (lesson, block) — block ids
	 *                                are only unique WITHIN a lesson, so the pair is
	 *                                the identity, and the lesson id alone would
	 *                                collapse a multi-video lesson onto one position.
	 * @param string   $poster        Optional poster image URL (video only). Emitted as the
	 *                                native `poster` attribute on OUR element; the oembed
	 *                                branch ignores it — the provider owns that thumbnail.
	 */
	private function render_embed( string $url, string $wrapper_class, string $media_type, ?int $watch_percent = null, string $block_id = '', int $lesson_id = 0, string $poster = '' ): string {
		$url = $this->sanitizer->url( $url );
		if ( '' === $url ) {
			return '';
		}

		// The element itself is core's (`Player\Renderer`, 0.74.0): the same
		// markup this method used to build, now shared with every plugin and
		// page. A lesson adds what only a lesson has: the block and lesson ids
		// that key the resume position, and the watch threshold.
		$attributes = array();
		if ( '' !== $block_id ) {
			$attributes['data-gg-block'] = $block_id;
		}
		if ( $lesson_id > 0 ) {
			$attributes['data-gg-lesson'] = (string) $lesson_id;
		}
		if ( null !== $watch_percent ) {
			$attributes['data-gg-watch-percent'] = (string) $watch_percent;
		}

		return PlayerRenderer::render(
			$url,
			$media_type,
			array(
				'wrapper_class' => $wrapper_class,
				'poster'        => 'video' === $media_type && '' !== $poster ? $this->sanitizer->url( $poster ) : '',
				'attributes'    => $attributes,
			)
		);
	}

	/**
	 * Form block — an embedded GG Forms form.
	 *
	 * Rendered by **dispatching Forms' public `[gather_grove_form]` shortcode**,
	 * never by touching a Forms class (CLAUDE.md — "Never instantiate a Forms
	 * class"; Forms traffic is hook- and shortcode-shaped only). That single call
	 * gets us Forms' own renderer selection (classic vs conversational, off the
	 * form's own `render_mode`), its asset enqueueing, and its placement-context
	 * handling, all without a compile-time dependency. (This used to note that
	 * {@see self::render_embed()} dispatched `[video]`/`[audio]` the same way; it
	 * no longer does — media is our own element now, so this is the last
	 * shortcode dispatch in the renderer.)
	 *
	 * The shortcode string is built from a `form_uuid` the sanitizer has validated
	 * against a strict hex-and-dashes UUID pattern, plus two absint'd ints, so no
	 * value interpolated here can carry a quote or bracket and break out of the
	 * shortcode.
	 *
	 * Placement context: `course_lesson_id` is one of Forms' documented reserved
	 * PlacementContext keys, and `course_id` is what
	 * {@see \GatherGrove\Courses\Bridge\FormsContextBridge} already promotes. Any
	 * non-control shortcode att is passed through as scalar context by Forms, so
	 * these arrive on the entry and on the `entry_created` hook — which is what
	 * lets {@see \GatherGrove\Courses\Enrollment\FormCompletionListener} attribute
	 * a submission back to this exact lesson.
	 *
	 * Degrades quietly: Forms deactivated (shortcode unregistered — `do_shortcode`
	 * would otherwise echo the raw tag as text) or a form that is missing/inactive
	 * (Forms returns '') renders nothing for members, and a diagnostic note for
	 * users who can manage courses, so a broken embed is visible to the studio
	 * rather than silently absent.
	 *
	 * @param array<string, mixed>                  $data    Sanitized `{ form_uuid, completes_lesson }`.
	 * @param array{lesson_id?:int, course_id?:int} $context Placement identifiers.
	 */
	private function render_form( array $data, array $context = array() ): string {
		$uuid = (string) ( $data['form_uuid'] ?? '' );
		if ( '' === $uuid ) {
			return '';
		}

		if ( ! shortcode_exists( 'gather_grove_form' ) ) {
			return $this->form_notice( __( 'This lesson embeds a form, but Gather Grove Forms is not active.', 'gather-grove-courses' ) );
		}

		$atts = '[gather_grove_form id="' . $uuid . '"';

		$lesson_id = absint( $context['lesson_id'] ?? 0 );
		if ( $lesson_id > 0 ) {
			$atts .= ' course_lesson_id="' . $lesson_id . '"';
		}

		$course_id = absint( $context['course_id'] ?? 0 );
		if ( $course_id > 0 ) {
			$atts .= ' course_id="' . $course_id . '"';
		}

		$html = do_shortcode( $atts . ']' );
		if ( '' === trim( $html ) ) {
			return $this->form_notice( __( 'This lesson embeds a form that is missing or inactive.', 'gather-grove-courses' ) );
		}

		return '<div class="gg-courses-lesson__form">' . $html . '</div>';
	}

	/**
	 * Interactive block — a live widget from core's Interactive registry
	 * (`courses-interactive-and-listening-spec-draft.md` §1.4), rendered by
	 * core's `Interactive\Renderer`, which escapes everything it emits (the
	 * config travels in an attribute, never a script tag). Like a form, the
	 * result is not passed through `wp_kses_post`, which would strip the
	 * `data-gg-*` mount the runtime needs; no author string reaches it
	 * unescaped.
	 *
	 * Progress inside the widget is saved per member under the context
	 * `lesson:{lesson id}:{block id}` (spec §6.1). `completes_lesson` is
	 * honoured only when {@see InteractiveGate} says the block gates, the same
	 * rule the player and the progress route read.
	 *
	 * Where the block isn't available on this site it renders nothing for
	 * members.
	 *
	 * @param array<string, mixed>                  $data     The block's `data`.
	 * @param string                                $block_id The block id.
	 * @param array{lesson_id?:int, course_id?:int} $context  Placement identifiers.
	 */
	private function render_interactive( array $data, string $block_id, array $context = array() ): string {
		$widget = is_string( $data['widget'] ?? null ) ? $data['widget'] : '';
		if ( '' === $widget || ! class_exists( InteractiveRenderer::class ) ) {
			return '';
		}

		if ( ! InteractiveGate::available() ) {
			$notice = '';
			
			return $notice;
		}

		$lesson_id = absint( $context['lesson_id'] ?? 0 );
		$state     = $lesson_id > 0 && '' !== $block_id ? StateContext::build( 'lesson', $lesson_id, $block_id ) : '';

		return InteractiveRenderer::render(
			$widget,
			is_array( $data['config'] ?? null ) ? $data['config'] : array(),
			array(
				'context'  => $state,
				'block'    => $block_id,
				'complete' => InteractiveGate::is_gated( $data ),
				'caption'  => is_string( $data['caption'] ?? null ) ? $data['caption'] : '',
				'notice'   => current_user_can( 'gg_manage_courses' ),
				'surface'  => 'lesson',
			)
		);
	}

	/**
	 * A form-block diagnostic, shown only to users who can manage courses. Members
	 * see nothing at all — a misconfigured embed must never surface plumbing to a
	 * learner.
	 */
	private function form_notice( string $message ): string {
		if ( ! current_user_can( 'gg_manage_courses' ) ) {
			return '';
		}

		return '<p class="gg-courses-lesson__form-notice">' . esc_html( $message ) . '</p>';
	}

	/**
	 * Image gallery.
	 *
	 * @param array<int, mixed> $images List of { url, alt } maps.
	 */
	private function render_gallery( array $images ): string {
		$items = '';
		foreach ( $images as $image ) {
			if ( ! is_array( $image ) ) {
				continue;
			}
			$url = $this->sanitizer->url( (string) ( $image['url'] ?? '' ) );
			if ( '' === $url ) {
				continue;
			}
			$alt    = $this->sanitizer->text( (string) ( $image['alt'] ?? '' ) );
			$items .= '<figure class="gg-courses-gallery__item"><img src="' . esc_url( $url ) . '" alt="' . esc_attr( $alt ) . '" loading="lazy" /></figure>';
		}

		if ( '' === $items ) {
			return '';
		}

		return '<div class="gg-courses-gallery">' . $items . '</div>';
	}

	/**
	 * Downloadable file.
	 *
	 * @param array<string, mixed> $file { url, label } map.
	 */
	private function render_file( array $file ): string {
		$url = $this->sanitizer->url( (string) ( $file['url'] ?? '' ) );
		if ( '' === $url ) {
			return '';
		}

		$label = $this->sanitizer->text( (string) ( $file['label'] ?? '' ) );
		if ( '' === $label ) {
			$label = __( 'Download', 'gather-grove-courses' );
		}

		return '<p class="gg-courses-lesson__file">'
			. '<a class="gg-courses-button gg-courses-button--download" href="' . esc_url( $url ) . '" download rel="noopener">'
			. esc_html( $label )
			. '</a></p>';
	}

	/**
	 * The "Materials" block — a titled list of download links. The markup and
	 * classes are unchanged from the v1 materials section so the player CSS
	 * keeps working. Renders wherever the block sits in the lesson's order.
	 *
	 * @param array<int, mixed> $items List of { url, label } maps.
	 */
	private function render_materials_list( array $items ): string {
		$html = '';
		foreach ( $items as $material ) {
			if ( ! is_array( $material ) ) {
				continue;
			}
			$url = $this->sanitizer->url( (string) ( $material['url'] ?? '' ) );
			if ( '' === $url ) {
				continue;
			}
			$label = $this->sanitizer->text( (string) ( $material['label'] ?? '' ) );
			if ( '' === $label ) {
				$label = __( 'Download', 'gather-grove-courses' );
			}
			$html .= '<li class="gg-courses-lesson__materials-item">'
				. '<a class="gg-courses-button gg-courses-button--download" href="' . esc_url( $url ) . '" download rel="noopener">'
				. esc_html( $label )
				. '</a></li>';
		}

		if ( '' === $html ) {
			return '';
		}

		return '<section class="gg-courses-lesson__materials">'
			. '<h2 class="gg-courses-lesson__materials-title">' . esc_html__( 'Materials', 'gather-grove-courses' ) . '</h2>'
			. '<ul class="gg-courses-lesson__materials-list">' . $html . '</ul>'
			. '</section>';
	}
}
