<?php
/**
 * The v1 → v2 lesson content_json migration, shared by every reader and writer.
 *
 * @package GatherGrove\Courses\Lessons
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Lessons;

/**
 * Version 2 of `content_json` turns the fixed v1 field bag into an ordered
 * block list:
 *
 *   From: { version:1, body?, video_url?, audio_url?, gallery?, file?, materials?, transcript? }
 *   To:   { version:2, blocks: [ { id, type, data } ], transcript? }
 *
 * This class is the ONE implementation of the deterministic v1 → v2 mapping.
 * {@see LessonContentSanitizer} uses it to normalize any inbound payload
 * before sanitizing (so v1 stays valid input forever — the LearnDash importer
 * keeps writing v1-shaped raw payloads untouched);
 * {@see \GatherGrove\Courses\Frontend\LessonContentRenderer} and the builder
 * REST read path use it to migrate stored v1 rows in memory. Old rows are
 * never rewritten in place; they upgrade lazily on the next save.
 *
 * The mapping mirrors exactly what the v1 renderer displayed, in its fixed
 * order:
 *
 *   1. The primary piece for the lesson's `content_type`
 *      (video_url → video block, audio_url → audio, file → file,
 *      gallery → gallery block with `images`);
 *   2. `body` → a text block (`format: 'html'` — v1 bodies are authored HTML);
 *   3. `materials` → a materials block with `items`.
 *
 * `transcript` stays lesson-level (a trailer, not a block). Empty v1 fields
 * produce no block — the v1 renderer rendered nothing for them. Migrated
 * blocks carry stable, recognizable ids (`v1-primary` / `v1-body` /
 * `v1-materials`) so repeated in-memory migrations of the same row agree.
 */
final class LessonContentMigration {

	/**
	 * Normalize a decoded content_json payload (v1, v2, or partial/unknown)
	 * into the v2 shape. v2 input passes through with its keys normalized;
	 * anything else is treated as v1 and mapped. No sanitization happens
	 * here — callers sanitize (write path) or escape (render path) after.
	 *
	 * @param string               $content_type The lesson's stored content_type — selects the v1 primary piece.
	 * @param array<string, mixed> $content      Decoded content_json payload.
	 * A v2 payload's lesson-level `image` (the lesson's thumbnail)
	 * passes through as given; v1 never had one.
	 *
	 * @return array{version:int, blocks:list<array<string, mixed>>, transcript?:string, image?:string}
	 */
	public function to_v2( string $content_type, array $content ): array {
		if ( $this->is_v2( $content ) ) {
			$blocks = array_values( array_filter( is_array( $content['blocks'] ?? null ) ? $content['blocks'] : array(), 'is_array' ) );
			$out    = $this->shape( $blocks, (string) ( $content['transcript'] ?? '' ) );
			if ( is_string( $content['image'] ?? null ) && '' !== trim( $content['image'] ) ) {
				$out['image'] = $content['image'];
			}

			return $out;
		}

		$blocks = array();

		$primary = $this->primary_block( $content_type, $content );
		if ( null !== $primary ) {
			$blocks[] = $primary;
		}

		$body = (string) ( $content['body'] ?? '' );
		if ( '' !== trim( $body ) ) {
			$blocks[] = array(
				'id'   => 'v1-body',
				'type' => 'text',
				'data' => array(
					'format' => 'html',
					'html'   => $body,
				),
			);
		}

		$materials = is_array( $content['materials'] ?? null ) ? $content['materials'] : array();
		if ( array() !== $materials ) {
			$blocks[] = array(
				'id'   => 'v1-materials',
				'type' => 'materials',
				'data' => array( 'items' => $materials ),
			);
		}

		return $this->shape( $blocks, (string) ( $content['transcript'] ?? '' ) );
	}

	/**
	 * Is this payload already the v2 blocks shape? A blocks array is the
	 * defining feature; the version key corroborates (v1 rows carry neither).
	 *
	 * @param array<string, mixed> $content
	 */
	private function is_v2( array $content ): bool {
		return is_array( $content['blocks'] ?? null ) || 2 === (int) ( $content['version'] ?? 0 );
	}

	/**
	 * The v1 primary piece for a content_type, as a block — or null when the
	 * field is empty (the v1 renderer rendered nothing for it).
	 *
	 * @param array<string, mixed> $content
	 * @return array<string, mixed>|null
	 */
	private function primary_block( string $content_type, array $content ): ?array {
		$data = null;
		$type = '';

		switch ( $content_type ) {
			case 'video':
				$url = (string) ( $content['video_url'] ?? '' );
				if ( '' !== $url ) {
					$type = 'video';
					$data = array( 'url' => $url );
				}
				break;
			case 'audio':
				$url = (string) ( $content['audio_url'] ?? '' );
				if ( '' !== $url ) {
					$type = 'audio';
					$data = array( 'url' => $url );
				}
				break;
			case 'file':
				$file = is_array( $content['file'] ?? null ) ? $content['file'] : array();
				if ( '' !== (string) ( $file['url'] ?? '' ) ) {
					$type = 'file';
					$data = array(
						'url'   => (string) $file['url'],
						'label' => (string) ( $file['label'] ?? '' ),
					);
				}
				break;
			case 'image_gallery':
				$gallery = is_array( $content['gallery'] ?? null ) ? $content['gallery'] : array();
				if ( array() !== $gallery ) {
					$type = 'gallery';
					$data = array( 'images' => $gallery );
				}
				break;
			default:
				// 'text' has no media primary — its body maps in the body step.
				break;
		}

		if ( null === $data ) {
			return null;
		}

		return array(
			'id'   => 'v1-primary',
			'type' => $type,
			'data' => $data,
		);
	}

	/**
	 * Assemble the canonical v2 envelope (transcript key only when present).
	 *
	 * @param list<array<string, mixed>> $blocks
	 * @return array{version:int, blocks:list<array<string, mixed>>, transcript?:string}
	 */
	private function shape( array $blocks, string $transcript ): array {
		$out = array(
			'version' => 2,
			'blocks'  => $blocks,
		);

		if ( '' !== trim( $transcript ) ) {
			$out['transcript'] = $transcript;
		}

		return $out;
	}
}
