<?php
/**
 * Courses → Communities bridge for the §2.14 reflection seam.
 *
 * @package GatherGrove\Courses\Discussion
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Discussion;

use GatherGrove\Courses\Enrollment\EnrollmentRepository;

/**
 * Resolves WHERE a member's shared reflection goes and performs the share,
 * the only place Courses touches Communities for this feature. Every call
 * is `class_exists`-guarded (the P3 house pattern): with Communities
 * absent the share target is `none`, the Share button is hidden, and the
 * private journal still works — bundle-handshakes §2.14 failure mode 1.
 *
 * Target resolution, in order:
 *   1. The member's active enrollment names a cohort → that cohort's Space
 *      (`Reflections::share`). Cohort-scoped, hard-private, the locked path.
 *   2. Otherwise the course's "Discussion space" setting → that Space
 *      (`Reflections::share_to_space`, Communities ≥ 1.57.0). The 1.24.0
 *      extension for self-paced / evergreen members.
 *   3. Otherwise `none`.
 *
 * The lesson-scoped Discussion render is likewise delegated
 * (`Discussions::render`), so the same row a space-mate sees in the Space
 * feed is what appears under the lesson — no new storage.
 */
final class CommunityBridge {

	private const REFLECTIONS = '\GatherGrove\Communities\PublicApi\Reflections';
	private const DISCUSSIONS = '\GatherGrove\Communities\PublicApi\Discussions';

	public function __construct( private readonly EnrollmentRepository $enrollments ) {}

	/**
	 * @return array{type:'cohort'|'space'|'none', id:int}
	 */
	public function share_target( int $member_id, int $course_id ): array {
		if ( $member_id <= 0 || $course_id <= 0 || ! class_exists( self::REFLECTIONS ) ) {
			return array(
				'type' => 'none',
				'id'   => 0,
			);
		}

		$context = $this->enrollments->find_context( $member_id, $course_id );
		if ( null !== $context && null !== $context['cohort_id'] && $context['cohort_id'] > 0 ) {
			return array(
				'type' => 'cohort',
				'id'   => (int) $context['cohort_id'],
			);
		}

		$space_id = DiscussionSettings::space_id( $course_id );
		if ( $space_id > 0 ) {
			return array(
				'type' => 'space',
				'id'   => $space_id,
			);
		}

		return array(
			'type' => 'none',
			'id'   => 0,
		);
	}

	/**
	 * Whether "Share" should be offered right now: a target exists and
	 * Communities confirms the member may post there. Older Communities
	 * (pre-1.57.0) lack the read-side twins; a cohort target is then assumed
	 * shareable (the write path still enforces), a space target is not.
	 */
	public function can_share( int $member_id, int $course_id ): bool {
		$target = $this->share_target( $member_id, $course_id );
		$api    = self::REFLECTIONS;

		switch ( $target['type'] ) {
			case 'cohort':
				return method_exists( $api, 'can_share' ) ? (bool) $api::can_share( $member_id, $target['id'] ) : true;
			case 'space':
				return method_exists( $api, 'can_share_to_space' ) && (bool) $api::can_share_to_space( $member_id, $target['id'] );
			default:
				return false;
		}
	}

	/**
	 * Publish the reflection to the resolved target. Returns the Communities
	 * post id, 0 when nothing was shared (no target, not a member, muted…).
	 */
	public function share( int $member_id, int $course_id, int $lesson_id, string $content ): int {
		$target = $this->share_target( $member_id, $course_id );
		$api    = self::REFLECTIONS;

		try {
			switch ( $target['type'] ) {
				case 'cohort':
					return (int) $api::share( $member_id, $target['id'], $lesson_id, $content );
				case 'space':
					return method_exists( $api, 'share_to_space' )
						? (int) $api::share_to_space( $member_id, $target['id'], $lesson_id, $content, $course_id )
						: 0;
				default:
					return 0;
			}
		} catch ( \Throwable $e ) {
			// A Communities hiccup must never lose the member's note — the
			// caller still stores the private copy.
			return 0;
		}
	}

	/**
	 * The lesson's shared thread as Communities renders it ('' when nothing
	 * is visible to this viewer, or Communities is absent).
	 */
	public function render_discussion( int $lesson_id, int $viewer_id ): string {
		if ( ! class_exists( self::DISCUSSIONS ) ) {
			return '';
		}

		try {
			$api = self::DISCUSSIONS;
			return (string) $api::render( $lesson_id, $viewer_id );
		} catch ( \Throwable $e ) {
			return '';
		}
	}
}
