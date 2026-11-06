<?php
/**
 * Lesson thumbnails in the course nav and the Curriculum widget.
 *
 * @package GatherGrove\Courses\Lessons
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Lessons;

use GatherGrove\Courses\Support\Sanitizer;

/**
 * A 16:9 picture per lesson row — title, duration and the check beside it —
 * the way Mindvalley lists a programme's lessons.
 *
 * **Optional per course** (course meta `gg_course_nav_thumbnails` = `on`; off
 * by default). A long course stays the compact list it has always been: forty
 * rows of pictures is a scroll, not a map. Off, nothing here runs, and the
 * nav's markup is unchanged.
 *
 * **Where the picture comes from**, first that exists:
 *   1. the lesson's own image — `image` on its `content_json`, lesson-level
 *      like the transcript, chosen in the builder;
 *   2. the poster of the lesson's first video block (the builder captures
 *      one automatically, and "Add missing posters" fills the rest);
 *   3. nothing — the row draws a quiet tile with the lesson's number, so a
 *      column of thumbnails stays even.
 *
 * No schema change: both sources already live in the lesson's content, and
 * only a course that has thumbnails on pays for reading it (one query for the
 * whole course, {@see LessonRepository::published_contents()}).
 */
final class LessonThumbnails {

	public const META = 'gg_course_nav_thumbnails';

	public const ON = 'on';

	public function __construct(
		private readonly LessonRepository $lessons,
		private readonly LessonContentMigration $migration,
		private readonly Sanitizer $sanitizer
	) {}

	/**
	 * @param mixed $value Raw meta.
	 */
	public static function sanitize_mode( $value ): string {
		return self::ON === $value ? self::ON : '';
	}

	public static function enabled( int $course_id ): bool {
		return $course_id > 0 && self::ON === self::sanitize_mode( get_post_meta( $course_id, self::META, true ) );
	}

	/**
	 * Every published lesson's thumbnail URL in a course, `lesson_id => url`
	 * ('' when it has none). One read of the course's lesson content.
	 *
	 * @param list<array{lessons:list<array{id:int, content_type?:string}>}> $outline The course outline (for each lesson's content_type).
	 * @return array<int, string>
	 */
	public function for_course( int $course_id, array $outline ): array {
		$contents = $this->lessons->published_contents( $course_id );

		$out = array();
		foreach ( $outline as $module ) {
			foreach ( $module['lessons'] as $lesson ) {
				$id      = (int) $lesson['id'];
				$raw     = $contents[ $id ] ?? null;
				$decoded = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : null;
				$url     = is_array( $decoded )
					? self::from_content( $this->migration->to_v2( (string) ( $lesson['content_type'] ?? '' ), $decoded ) )
					: '';

				$out[ $id ] = '' === $url ? '' : $this->sanitizer->url( $url );
			}
		}

		return $out;
	}

	/**
	 * The picture rule on one lesson's v2 content: its own image, else the
	 * first video block's poster, else ''. Pure.
	 *
	 * @param array<string, mixed> $content A v2 payload.
	 */
	public static function from_content( array $content ): string {
		if ( is_string( $content['image'] ?? null ) && '' !== trim( $content['image'] ) ) {
			return trim( $content['image'] );
		}

		foreach ( is_array( $content['blocks'] ?? null ) ? $content['blocks'] : array() as $block ) {
			if ( ! is_array( $block ) || 'video' !== ( $block['type'] ?? '' ) ) {
				continue;
			}
			$poster = $block['data']['poster'] ?? null;

			// The FIRST video decides: a lesson whose opening video has no
			// poster yet should not borrow a frame from its third.
			return is_string( $poster ) ? trim( $poster ) : '';
		}

		return '';
	}
}
