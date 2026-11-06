<?php
/**
 * Assembles the Resource Library a member sees for a course.
 *
 * @package GatherGrove\Courses\Resources
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Resources;

use GatherGrove\Courses\Gating\Availability;
use GatherGrove\Courses\Lessons\LessonContentMigration;
use GatherGrove\Courses\Lessons\LessonContentSanitizer;
use GatherGrove\Courses\Lessons\LessonRepository;
use GatherGrove\Courses\Support\Sanitizer;

/**
 * Two sources, one list (1.23.0):
 *
 *   1. The course-wide sections the author curated
 *      ({@see CourseResources}) — always shown, in the author's order, open
 *      to every enrolled member from day one.
 *   2. Every `file` and `materials` block across the course's published
 *      lessons, grouped by module (one section per module, in outline order,
 *      each item naming the lesson it came from) — when `include_lessons` is
 *      on, and, when `follow_gating` is on, **only from lessons the member has
 *      unlocked** (the same {@see Availability} map the player nav uses, so
 *      the library can never show a handout the lesson itself is withholding —
 *      the renderer half of the §9 defense-in-depth pair for drip).
 *
 * **"Also show in Resources" (per block, `in_resources`).** An author can mark
 * a lesson's video, audio, file or materials block to be listed here too
 * ({@see LessonContentSanitizer::RESOURCE_BLOCK_TYPES}). How that meets the
 * course-level `include_lessons` switch:
 *
 *   - Downloads (`file` / `materials`) follow the course switch as before —
 *     `include_lessons` on lists them all. A marked download is listed even
 *     with the switch OFF: that is how an author picks individual handouts
 *     without folding in every one.
 *   - Media (`video` / `audio`) is listed only when marked, whatever the
 *     switch says — a course's videos appearing in its library uninvited
 *     would be a surprise; its handouts appearing there is the 1.23.0 default.
 *
 * Once ANY published lesson in the course carries a marked block, the
 * lesson-sourced half is grouped **by lesson** instead of by module — one
 * section per lesson, titled by the lesson, in course order, carrying the
 * module title as context — because "week 3's video, audio track and PDF
 * together" is the point of marking them. The switch is decided on the
 * course's content, not on what this member can see yet, so the layout stays
 * put as lessons unlock. A course with no marked block assembles exactly the
 * 1.23.0 module-grouped list, byte for byte.
 *
 * Marked media keep the same gating rule as downloads — a locked lesson's
 * items are withheld, never shown locked. They are returned as data
 * (`media` on the section); the player renders them through
 * {@see \GatherGrove\Courses\Frontend\LessonContentRenderer::render_media()},
 * which emits no lesson/block ids, so replaying a video from the library can
 * neither satisfy nor trip the lesson's watch gate, and completes nothing.
 *
 * {@see self::assemble()} is pure (arrays in, arrays out) so the gating rule is
 * unit-testable without a database; {@see self::for_course()} loads the inputs.
 */
final class ResourceLibrary {

	/**
	 * Assembled libraries by course id, for this request only. Section shape:
	 * see {@see self::assemble()}.
	 *
	 * @var array<int, list<array<string, mixed>>>
	 */
	private array $assembled = array();

	public function __construct(
		private readonly CourseResources $resources,
		private readonly LessonRepository $lessons,
		private readonly LessonContentMigration $migration,
		private readonly Sanitizer $sanitizer
	) {}

	/**
	 * The library for a course as one member sees it.
	 *
	 * @param list<array<string, mixed>> $outline      The published module → lesson outline (PlayerView already holds it).
	 * @param array<int, Availability>   $availability Gate state by lesson id (empty ⇒ everything unlocked).
	 * @return list<array<string, mixed>> Sections — see {@see self::assemble()}.
	 */
	public function for_course( int $course_id, array $outline, array $availability ): array {
		if ( isset( $this->assembled[ $course_id ] ) ) {
			return $this->assembled[ $course_id ];
		}

		$definition = $this->resources->for_course( $course_id );
		// Lesson content is needed when the course folds every download in, or
		// when some block opted itself in (the probe is one bounded query).
		$contents = $definition['include_lessons'] || $this->lessons->has_published_in_resources( $course_id )
			? $this->lessons->published_contents( $course_id )
			: array();

		// ⚠ Memoized per request, not cached. The player asks once for the tab
		// and again to render the view; the service is a container singleton,
		// so a second identical assembly in one request is pure waste. A
		// persistent cache would need invalidating on every lesson save and on
		// `CourseResources::save()`, which is a different decision.
		$this->assembled[ $course_id ] = $this->assemble( $definition, $outline, $contents, $availability );

		return $this->assembled[ $course_id ];
	}

	/**
	 * Does this member have anything in this course's library?
	 *
	 * 🚨 **The player asked this question by building the whole answer.**
	 * `render_player()` called `for_course()` unconditionally — on every lesson
	 * view — and used the result only as `count( $resources )`, to decide
	 * whether to draw a Resources tab. `for_course()` reads every published
	 * lesson's `content_json` (a LONGTEXT column) for the course and runs a
	 * `json_decode` + sanitize + v2-migration pass over each. On a 15-lesson
	 * course with 8 KB bodies that is ~120 KB off the wire and 15 decodes per
	 * page view; a 60-lesson flagship course reaches a megabyte. And
	 * `include_lessons` defaults to TRUE, so it was on for every course nobody
	 * had configured. It was the only part of the player render that scaled
	 * with course size, on the plugin's hottest page.
	 *
	 * Answered cheapest-first: course-level sections are post meta and free; a
	 * `LIKE` probe rules out the courses with no lesson attachments at all in
	 * one bounded query; only a course that might genuinely have some pays for
	 * the exact assembly — and then it is memoized, so rendering the view
	 * afterwards costs nothing more.
	 *
	 * @param list<array<string, mixed>> $outline
	 * @param array<int, Availability>   $availability
	 */
	public function has_any( int $course_id, array $outline, array $availability ): bool {
		if ( isset( $this->assembled[ $course_id ] ) ) {
			return array() !== $this->assembled[ $course_id ];
		}

		$definition = $this->resources->for_course( $course_id );

		foreach ( $definition['sections'] as $section ) {
			if ( array() !== $section['items'] ) {
				return true;
			}
		}

		$maybe = ( $definition['include_lessons'] && $this->lessons->has_published_lesson_files( $course_id ) )
			|| $this->lessons->has_published_in_resources( $course_id );
		if ( ! $maybe ) {
			return false;
		}

		// The probe said "maybe". Only the real assembly knows whether the
		// member may actually see any of it — a withheld lesson's handout must
		// never put a tab on the page (`follow_gating`).
		return array() !== $this->for_course( $course_id, $outline, $availability );
	}

	/**
	 * Pure assembly. See the class doc for the rules.
	 *
	 * Every section carries `title` and `items` (downloads: `url`, `label`,
	 * `source` — the lesson a module-grouped item came from, '' otherwise).
	 * A lesson-grouped section (a course with marked blocks) adds
	 * `kind` = 'lesson', `module` (its module's title), `lesson_uuid` (for a
	 * link back into the lesson) and `media` (`type` video|audio, `url`,
	 * `poster`), in authored order. Course sections and module-grouped
	 * sections carry no extra keys — they are exactly the 1.23.0 shape.
	 *
	 * @param array{follow_gating:bool, include_lessons:bool, sections:list<array{title:string, items:list<array{url:string, label:string}>}>} $definition
	 * @param list<array<string, mixed>>                                                                                                       $outline  Modules with `title` and `lessons` (each `id`, `uuid`, `title`, `content_type`).
	 * @param array<int, string|null>                                                                                                          $contents Lesson id => raw content_json.
	 * @param array<int, Availability>                                                                                                         $availability
	 * @return list<array<string, mixed>>
	 */
	public function assemble( array $definition, array $outline, array $contents, array $availability ): array {
		$library = array();

		foreach ( $definition['sections'] as $section ) {
			$items = array();
			foreach ( $section['items'] as $item ) {
				$items[] = array(
					'url'    => (string) $item['url'],
					'label'  => '' !== (string) $item['label'] ? (string) $item['label'] : __( 'Download', 'gather-grove-courses' ),
					'source' => '',
				);
			}
			if ( array() === $items && '' === (string) $section['title'] ) {
				continue;
			}
			$library[] = array(
				'title' => (string) $section['title'],
				'items' => $items,
			);
		}

		// Every lesson's library-worthy blocks, read once. Decided over the
		// whole course (not just what this member has unlocked), so the
		// grouping does not change under them as the weeks drip open.
		$per_lesson = array();
		$by_lesson  = false;
		foreach ( $outline as $module ) {
			foreach ( is_array( $module['lessons'] ?? null ) ? $module['lessons'] : array() as $lesson ) {
				$lesson_id                = (int) ( $lesson['id'] ?? 0 );
				$found                    = $this->lesson_resources( (string) ( $lesson['content_type'] ?? 'text' ), $contents[ $lesson_id ] ?? null, $definition['include_lessons'] );
				$per_lesson[ $lesson_id ] = $found;
				$by_lesson                = $by_lesson || $found['marked'];
			}
		}

		if ( ! $by_lesson && ! $definition['include_lessons'] ) {
			return $library;
		}

		foreach ( $outline as $module ) {
			$items = array();
			foreach ( is_array( $module['lessons'] ?? null ) ? $module['lessons'] : array() as $lesson ) {
				$lesson_id = (int) ( $lesson['id'] ?? 0 );
				if ( $definition['follow_gating'] ) {
					$avail = $availability[ $lesson_id ] ?? null;
					if ( null !== $avail && ! $avail->unlocked ) {
						continue;
					}
				}
				$found = $per_lesson[ $lesson_id ] ?? array(
					'downloads' => array(),
					'media'     => array(),
					'marked'    => false,
				);

				if ( $by_lesson ) {
					if ( array() === $found['downloads'] && array() === $found['media'] ) {
						continue;
					}
					$downloads = array();
					foreach ( $found['downloads'] as $download ) {
						$download['source'] = '';
						$downloads[]        = $download;
					}
					$library[] = array(
						'title'       => (string) ( $lesson['title'] ?? '' ),
						'items'       => $downloads,
						'kind'        => 'lesson',
						'module'      => (string) ( $module['title'] ?? '' ),
						'lesson_uuid' => (string) ( $lesson['uuid'] ?? '' ),
						'media'       => $found['media'],
					);
					continue;
				}

				foreach ( $found['downloads'] as $download ) {
					$download['source'] = (string) ( $lesson['title'] ?? '' );
					$items[]            = $download;
				}
			}
			if ( $by_lesson || array() === $items ) {
				continue;
			}
			$library[] = array(
				'title' => (string) ( $module['title'] ?? '' ),
				'items' => $items,
			);
		}

		return $library;
	}

	/**
	 * What one lesson contributes to the library, in authored order: its
	 * downloads (`file` blocks and every item of its `materials` blocks — all
	 * of them when the course includes lesson downloads, otherwise only the
	 * blocks marked `in_resources`) and its marked `video` / `audio` blocks.
	 * `marked` says whether ANY block in the lesson is marked, which is what
	 * switches the course to lesson grouping. v1 rows migrate in memory
	 * through the shared migration, never rewritten.
	 *
	 * @return array{downloads:list<array{url:string, label:string}>, media:list<array{type:string, url:string, poster:string}>, marked:bool}
	 */
	private function lesson_resources( string $content_type, ?string $content_json, bool $all_downloads ): array {
		$out = array(
			'downloads' => array(),
			'media'     => array(),
			'marked'    => false,
		);
		if ( null === $content_json || '' === $content_json ) {
			return $out;
		}
		$decoded = $this->sanitizer->json( $content_json );
		if ( ! is_array( $decoded ) ) {
			return $out;
		}
		$v2 = $this->migration->to_v2( $content_type, $decoded );

		foreach ( $v2['blocks'] as $block ) {
			$type = (string) ( $block['type'] ?? '' );
			$data = is_array( $block['data'] ?? null ) ? $block['data'] : array();
			if ( ! in_array( $type, LessonContentSanitizer::RESOURCE_BLOCK_TYPES, true ) ) {
				continue;
			}
			// Re-checked strictly on read (the sanitizer only ever stores `true`).
			$marked        = true === ( $data['in_resources'] ?? null );
			$out['marked'] = $out['marked'] || $marked;

			if ( 'video' === $type || 'audio' === $type ) {
				if ( $marked ) {
					$this->push_media( $out['media'], $type, $data );
				}
				continue;
			}

			if ( ! $all_downloads && ! $marked ) {
				continue;
			}
			if ( 'file' === $type ) {
				$this->push( $out['downloads'], $data );
			} else {
				foreach ( is_array( $data['items'] ?? null ) ? $data['items'] : array() as $item ) {
					if ( is_array( $item ) ) {
						$this->push( $out['downloads'], $item );
					}
				}
			}
		}

		return $out;
	}

	/**
	 * @param list<array{type:string, url:string, poster:string, card?:array<string, string>}> $out
	 * @param array<string, mixed>                                                             $data
	 */
	private function push_media( array &$out, string $type, array $data ): void {
		$url = $this->sanitizer->url( is_scalar( $data['url'] ?? null ) ? (string) $data['url'] : '' );
		if ( '' === $url ) {
			return;
		}
		$poster = 'video' === $type && is_scalar( $data['poster'] ?? null ) ? $this->sanitizer->url( (string) $data['poster'] ) : '';
		$item   = array(
			'type'   => $type,
			'url'    => $url,
			'poster' => $poster,
		);

		// An audio block's practice card travels with it, so the track looks
		// the same in Resources as in the lesson. Only keys that are set, so
		// the shape is unchanged for every block without one.
		if ( 'audio' === $type ) {
			$card = array();
			foreach ( array_merge( array( 'cover' ), array_keys( LessonContentSanitizer::AUDIO_CARD_TEXT ) ) as $key ) {
				if ( is_scalar( $data[ $key ] ?? null ) && '' !== trim( (string) $data[ $key ] ) ) {
					$card[ $key ] = (string) $data[ $key ];
				}
			}
			if ( array() !== $card ) {
				$item['card'] = $card;
			}
		}

		$out[] = $item;
	}

	/**
	 * @param list<array{url:string, label:string}> $out
	 * @param array<string, mixed>                  $item
	 */
	private function push( array &$out, array $item ): void {
		$url = $this->sanitizer->url( is_scalar( $item['url'] ?? null ) ? (string) $item['url'] : '' );
		if ( '' === $url ) {
			return;
		}
		$label = $this->sanitizer->text( is_scalar( $item['label'] ?? null ) ? (string) $item['label'] : '' );
		$out[] = array(
			'url'   => $url,
			'label' => '' !== $label ? $label : __( 'Download', 'gather-grove-courses' ),
		);
	}
}
