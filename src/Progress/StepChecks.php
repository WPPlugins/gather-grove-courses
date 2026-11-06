<?php
/**
 * Pure rules for per-video check-offs inside a lesson.
 *
 * @package GatherGrove\Courses\Progress
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Progress;

/**
 * The course setting behind step check-offs, which blocks count as steps,
 * and what a half-finished lesson is worth. Stateless and WordPress-light
 * (one `get_post_meta()`), so the unit suite can hold it to the rules.
 *
 * Asked for on chakrabreathing.org (2026-10): a weekly practices lesson holds
 * eight videos, and the course percentage did not move until the member had
 * finished all of them. A member feeling behind wanted to tick each video off.
 *
 * - `gg_course_step_checks` — '' (off, the default), 'video' (each video
 *   block is a step) or 'media' (each video AND audio block). Off by default
 *   for the same reason reflections are: a Done button appearing under every
 *   video of every studio's courses on update would be a surprise. 'video' is
 *   its own choice because a lesson often pairs a practice video with the
 *   same practice as audio, and ticking both would count one practice twice.
 *
 * A tick is the member's word, not a measurement — the same standing as
 * "Mark complete". It never satisfies a watch gate, an interactive block or
 * a quiz; it only moves the percentage and marks where they are.
 */
final class StepChecks {

	public const META = 'gg_course_step_checks';

	public const MODE_OFF   = '';
	public const MODE_VIDEO = 'video';
	public const MODE_MEDIA = 'media';

	private function __construct() {
	}

	/**
	 * @param mixed $value Raw meta.
	 */
	public static function sanitize_mode( $value ): string {
		return in_array( $value, array( self::MODE_VIDEO, self::MODE_MEDIA ), true ) ? (string) $value : self::MODE_OFF;
	}

	public static function mode( int $course_id ): string {
		return $course_id > 0 ? self::sanitize_mode( get_post_meta( $course_id, self::META, true ) ) : self::MODE_OFF;
	}

	/**
	 * The ids of the blocks that are steps, in authored order.
	 *
	 * Any video (and, in 'media' mode, audio) block with a URL — provider
	 * embeds included, because a tick needs no coverage signal. A lesson
	 * with a single step gets none: one Done button above a Mark complete
	 * button says the same thing twice.
	 *
	 * @param array<string, mixed> $content A v2 payload (`LessonContentMigration::to_v2()`).
	 * @return list<string>
	 */
	public static function step_blocks( array $content, string $mode ): array {
		$mode = self::sanitize_mode( $mode );
		if ( self::MODE_OFF === $mode ) {
			return array();
		}

		$types  = self::MODE_MEDIA === $mode ? array( 'video', 'audio' ) : array( 'video' );
		$blocks = is_array( $content['blocks'] ?? null ) ? $content['blocks'] : array();
		$found  = array();

		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) || ! in_array( (string) ( $block['type'] ?? '' ), $types, true ) ) {
				continue;
			}

			$id   = is_scalar( $block['id'] ?? null ) ? (string) $block['id'] : '';
			$data = is_array( $block['data'] ?? null ) ? $block['data'] : array();
			$url  = is_scalar( $data['url'] ?? null ) ? trim( (string) $data['url'] ) : '';

			if ( '' !== $id && '' !== $url ) {
				$found[] = $id;
			}
		}

		return count( $found ) > 1 ? array_values( array_unique( $found ) ) : array();
	}

	/**
	 * What an unfinished lesson is worth toward the course: done / (steps + 1).
	 *
	 * The `+ 1` is the lesson's own completion, counted as its last step, so
	 * ticking every video is worth a lot but never the whole lesson —
	 * otherwise a member could reach 100% without completing anything, and
	 * the course would read finished with no certificate behind it.
	 */
	public static function fraction( int $done, int $steps ): float {
		if ( $steps <= 0 || $done <= 0 ) {
			return 0.0;
		}

		return min( $done, $steps ) / ( $steps + 1 );
	}
}
