<?php
/**
 * The course-wide Resource Library definition: storage + sanitization.
 *
 * @package GatherGrove\Courses\Resources
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Resources;

use GatherGrove\Courses\Support\Sanitizer;

/**
 * A course's author-curated resource sections — the course-wide half of the
 * player's Resource Library tab (1.23.0). Stored as one versioned JSON blob in
 * post meta (`gg_course_resources`), edited from the course builder over REST.
 *
 *   { "version": 1,
 *     "follow_gating":   bool,   // lesson-sourced resources honour drip/prereq locks (default true)
 *     "include_lessons": bool,   // fold each lesson's file/materials blocks in (default true);
 *                                // blocks marked `in_resources` are listed regardless (ResourceLibrary)
 *     "sections": [ { "id": "<short id>", "title": "<text>", "items": [ { "url", "label" } ] } ] }
 *
 * The two flags describe the *lesson-sourced* half; the sections here are
 * course-wide and open to every enrolled member from day one — that is the
 * point of them (a syllabus, a welcome pack, the playlist). Post meta rather
 * than a table: it is course-level configuration read once per player render,
 * like every other course setting, and it is not on the progress hot path.
 *
 * Sanitized on the way in AND re-sanitized on the way out (belt and brace,
 * the sanitizer/renderer pairing every other content shape here uses).
 */
final class CourseResources {

	public const META_KEY = 'gg_course_resources';

	public const SECTIONS_MAX = 20;
	public const ITEMS_MAX    = 50;

	public function __construct( private readonly Sanitizer $sanitizer ) {}

	/**
	 * The sanitized library definition for a course. Never null — an empty,
	 * default-flagged structure when nothing is stored.
	 *
	 * @return array{version:int, follow_gating:bool, include_lessons:bool, sections:list<array{id:string, title:string, items:list<array{url:string, label:string}>}>}
	 */
	public function for_course( int $course_id ): array {
		$raw = get_post_meta( $course_id, self::META_KEY, true );
		if ( is_string( $raw ) && '' !== $raw ) {
			$raw = json_decode( $raw, true );
		}

		return $this->sanitize( is_array( $raw ) ? $raw : array() );
	}

	/**
	 * Persist a (sanitized) definition. Stored as JSON so the meta stays one
	 * opaque value — never exposed through `register_post_meta` (nested shape).
	 *
	 * @param array<string, mixed> $raw The builder's payload.
	 * @return array{version:int, follow_gating:bool, include_lessons:bool, sections:list<array{id:string, title:string, items:list<array{url:string, label:string}>}>} What was stored.
	 */
	public function save( int $course_id, array $raw ): array {
		$clean = $this->sanitize( $raw );
		update_post_meta( $course_id, self::META_KEY, wp_json_encode( $clean ) );

		return $clean;
	}

	/**
	 * Normalise any input into the stored shape. Sections without a title AND
	 * without items are dropped (nothing to show); items without a URL are
	 * dropped; lists are capped so a hostile payload cannot balloon the meta.
	 *
	 * @param array<string, mixed> $raw
	 * @return array{version:int, follow_gating:bool, include_lessons:bool, sections:list<array{id:string, title:string, items:list<array{url:string, label:string}>}>}
	 */
	public function sanitize( array $raw ): array {
		$sections = array();
		foreach ( is_array( $raw['sections'] ?? null ) ? $raw['sections'] : array() as $section ) {
			if ( ! is_array( $section ) ) {
				continue;
			}

			$title = $this->sanitizer->text( is_scalar( $section['title'] ?? null ) ? (string) $section['title'] : '' );
			$items = array();
			foreach ( is_array( $section['items'] ?? null ) ? $section['items'] : array() as $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				$url = $this->sanitizer->url( is_scalar( $item['url'] ?? null ) ? (string) $item['url'] : '' );
				if ( '' === $url ) {
					continue;
				}
				$items[] = array(
					'url'   => $url,
					'label' => $this->sanitizer->text( is_scalar( $item['label'] ?? null ) ? (string) $item['label'] : '' ),
				);
				if ( count( $items ) >= self::ITEMS_MAX ) {
					break;
				}
			}

			if ( '' === $title && array() === $items ) {
				continue;
			}

			$sections[] = array(
				'id'    => $this->section_id( $section ),
				'title' => $title,
				'items' => $items,
			);
			if ( count( $sections ) >= self::SECTIONS_MAX ) {
				break;
			}
		}

		return array(
			'version'         => 1,
			// Both default ON: a library that silently leaks a week-8 handout on
			// day one is the surprising outcome; an author opts out deliberately.
			'follow_gating'   => ! array_key_exists( 'follow_gating', $raw ) || $this->truthy( $raw['follow_gating'] ),
			'include_lessons' => ! array_key_exists( 'include_lessons', $raw ) || $this->truthy( $raw['include_lessons'] ),
			'sections'        => $sections,
		);
	}

	/**
	 * Section ids are client-generated short strings (the builder round-trips
	 * them, like block ids). Constrain the alphabet; backfill when missing.
	 *
	 * @param array<string, mixed> $section
	 */
	private function section_id( array $section ): string {
		$id = is_scalar( $section['id'] ?? null ) ? (string) $section['id'] : '';
		$id = substr( (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $id ), 0, 40 );

		return '' !== $id ? $id : uniqid( 's' );
	}

	/**
	 * JSON booleans arrive as booleans; a form post may send "1"/"0"/"false".
	 */
	private function truthy( mixed $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_string( $value ) ) {
			return in_array( strtolower( trim( $value ) ), array( '1', 'true', 'yes', 'on' ), true );
		}

		return (bool) $value;
	}
}
