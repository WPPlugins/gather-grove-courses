<?php
/**
 * Per-course discussion settings.
 *
 * @package GatherGrove\Courses\Discussion
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Discussion;

/**
 * The two course metas behind the lesson Discussion block, and the one
 * instructor-visibility rule.
 *
 * - `gg_course_discussion` — '' (off, the default) or 'on'. Off by design:
 *   a reflection box appearing under every lesson of every studio's courses
 *   on update would be a surprise; a studio turns it on per course.
 * - `gg_course_discussion_space_id` — a Communities Space id the course's
 *   members without a cohort share into (0 = none). A cohort member always
 *   shares into their cohort's Space regardless of this setting.
 *
 * Instructor review — who may read members' PRIVATE notes under a lesson —
 * is `gg_manage_courses` OR the course's instructor of record
 * (`gg_course_instructor_user_id`). Never a broader set: a private note is
 * the member's journal, shown to the studio for feedback, not to peers.
 */
final class DiscussionSettings {

	public const META_ENABLED  = 'gg_course_discussion';
	public const META_SPACE_ID = 'gg_course_discussion_space_id';

	private function __construct() {
	}

	/**
	 * @param mixed $value Raw meta.
	 */
	public static function sanitize_enabled( $value ): string {
		return 'on' === $value ? 'on' : '';
	}

	/**
	 * @param mixed $value Raw meta.
	 */
	public static function sanitize_space_id( $value ): int {
		return max( 0, (int) $value );
	}

	public static function enabled( int $course_id ): bool {
		return 'on' === self::sanitize_enabled( get_post_meta( $course_id, self::META_ENABLED, true ) );
	}

	public static function space_id( int $course_id ): int {
		return self::sanitize_space_id( get_post_meta( $course_id, self::META_SPACE_ID, true ) );
	}

	/**
	 * May this WP user read every member's private notes under this course?
	 */
	public static function can_review( int $user_id, int $course_id ): bool {
		if ( $user_id <= 0 || $course_id <= 0 ) {
			return false;
		}
		if ( user_can( $user_id, 'gg_manage_courses' ) ) {
			return true;
		}

		return (int) get_post_meta( $course_id, 'gg_course_instructor_user_id', true ) === $user_id;
	}
}
