<?php
/**
 * Shared resolution + service access for the `ggrove_course` dynamic tags.
 *
 * @package GatherGrove\Courses\Elementor\DynamicTags
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Elementor\DynamicTags;

use GatherGrove\Courses\Plugin;
use GatherGrove\Courses\PostTypes\CoursePostType;

defined( 'ABSPATH' ) || exit;

/**
 * Centralises the "which course am I rendering for?" question every Courses
 * dynamic tag asks.
 *
 * **Why the tags exist at all, and why they lead with `get_the_ID()`.** The
 * widget set resolves its course through
 * {@see \GatherGrove\Courses\Elementor\Widgets\AbstractCoursesWidget::resolve_course_id()},
 * which falls back to the queried object *only* on `is_singular( ggrove_course )`.
 * That is correct for a single-course template and wrong everywhere else: inside
 * an Elementor Loop Item rendered on an archive, `is_singular()` is false, so a
 * widget resolves course 0 — which renders an editor sample in the builder and
 * NOTHING on the front end. A loop item built from widgets therefore looks right
 * while you design it and ships empty.
 *
 * `get_the_ID()` reads the global post the loop just set up via `the_post()`, so
 * it is the resolution that actually survives a loop. The queried-object branch
 * is the fallback for a single template, where the global post can be reset by
 * an unrelated inner query before the tag renders.
 *
 * Every tag is read-only and viewer-relative where it needs to be; none of them
 * piece a free site builds a course landing page with, and a tag is the same
 * data by another route.
 */
final class CourseTagHelper {

	/**
	 * The dynamic-tag group slug. Its own group rather than the shared
	 * `gather-grove` widget category — Elementor groups tags by owner in the
	 * dynamic picker, and Booking already claims `gather-grove-booking`.
	 */
	public const GROUP = 'gather-grove-courses';

	/**
	 * The current `ggrove_course` post id, or 0 outside a course context.
	 *
	 * Order is load-bearing — see the class docblock.
	 */
	public static function resolve_post_id(): int {
		$post_id = (int) get_the_ID();

		if ( $post_id > 0 && CoursePostType::POST_TYPE === get_post_type( $post_id ) ) {
			return $post_id;
		}

		$queried = get_queried_object();
		if ( $queried instanceof \WP_Post && CoursePostType::POST_TYPE === $queried->post_type ) {
			return (int) $queried->ID;
		}

		return 0;
	}

	/**
	 * The resolved course as a published post, or null. Tags that read course
	 * DATA use this; tags that only need an id use {@see resolve_post_id()}.
	 *
	 * Draft/private courses resolve to null so a tag never leaks an unpublished
	 * course's details into a public template.
	 */
	public static function resolve_course(): ?\WP_Post {
		$post_id = self::resolve_post_id();
		if ( 0 === $post_id ) {
			return null;
		}

		$post = get_post( $post_id );

		return ( $post instanceof \WP_Post && 'publish' === $post->post_status ) ? $post : null;
	}

	/**
	 * Are we drawing inside the Elementor editor canvas? Tags branch on this to
	 * echo their placeholder, so a studio designing a template sees representative
	 * text instead of the empty string a real-but-unresolved value would give.
	 */
	public static function is_edit_mode(): bool {
		return class_exists( '\\Elementor\\Plugin' )
			&& isset( \Elementor\Plugin::$instance->editor )
			&& \Elementor\Plugin::$instance->editor->is_edit_mode();
	}

	/**
	 * A Courses container service. Thin sugar so a tag reads
	 * `CourseTagHelper::service( 'lessons.repository' )`.
	 */
	public static function service( string $id ): mixed {
		return Plugin::instance()->get( $id );
	}

	/**
	 * The viewer's Member id (0 anonymous), via the sanctioned MemberContext
	 * seam (ADR 0004) rather than `get_current_user_id()` at the call site.
	 */
	public static function current_member_id(): int {
		return (int) self::service( 'support.member_context' )->current_member_id();
	}

	/**
	 * Published lesson count for a course — the denominator every progress tag
	 * shares.
	 */
	public static function lesson_total( int $course_id ): int {
		return (int) self::service( 'lessons.repository' )->published_lesson_count( $course_id );
	}

	/**
	 * Lessons the viewer has completed in this course. 0 for anonymous viewers,
	 * which keeps the progress tags safe to drop on a public archive.
	 */
	public static function lessons_completed( int $course_id, int $member_id ): int {
		if ( $course_id <= 0 || $member_id <= 0 ) {
			return 0;
		}

		return (int) self::service( 'progress.repository' )->completed_count( $member_id, $course_id );
	}

	/**
	 * The viewer's course percentage, with partial credit from step
	 * check-offs when the course has them on — the number the player's ring
	 * shows. 0 for anonymous viewers.
	 */
	public static function percent( int $course_id, int $member_id, int $total ): int {
		if ( $course_id <= 0 || $member_id <= 0 ) {
			return 0;
		}

		$completed = self::service( 'progress.repository' )->completed_lesson_map( $member_id, $course_id );

		return (int) self::service( 'progress.steps' )->percent( $member_id, $course_id, $completed, $total );
	}
}
