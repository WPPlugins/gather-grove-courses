<?php
/**
 * REST: the current member's watch state (cross-device watch progress).
 *
 * @package GatherGrove\Courses\REST
 */

declare(strict_types=1);

namespace GatherGrove\Courses\REST;

use GatherGrove\Core\REST\Auth;
use GatherGrove\Core\REST\Errors;
use GatherGrove\Courses\Enrollment\AccessPolicy;
use GatherGrove\Courses\Gating\LessonGate;
use GatherGrove\Courses\Lessons\LessonContentMigration;
use GatherGrove\Courses\Lessons\LessonRepository;
use GatherGrove\Courses\Progress\WatchState;
use GatherGrove\Courses\Progress\WatchStateRepository;
use GatherGrove\Courses\Support\MemberContext;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * `POST /watch-state` under `gather-grove/courses/v1` — record, for the current
 * member only, that a media block's watch gate was satisfied and/or where they
 * got to in it (kickoff D13). The player seeds from what this stores, so a
 * member who watches on their phone can finish — and resume — on their laptop.
 *
 * **Two facts, nothing else.** A satisfied flag (sticky) and the last position
 * in whole seconds. No timeline, no heartbeat log, no per-second coverage: the
 * coverage buckets stay in the page exactly as D7 required, and only their
 * *outcome* for a block crosses the wire. Each call overwrites one row.
 *
 * **The same trust stance as {@see ProgressController}.** The body is a claim:
 * the block must exist in the lesson's own stored content and be media we
 * render ourselves ({@see WatchState::trackable_blocks()}), and a satisfied
 * flag is only kept for a block that is genuinely gated today. Access is
 * re-checked here exactly as completion does it — enrolled member
 * (`AccessPolicy::can_complete`, so a preview viewer writes nothing) on a
 * lesson the drip/prerequisite gate has unlocked (§9 defense in depth).
 *
 * Cheap by design: the client saves at most every ~15 s while playing, plus on
 * pause / ended / page hide (the last via `sendBeacon`, which is why the nonce
 * may arrive as `_wpnonce` in the query string — WordPress's cookie check reads
 * either).
 */
final class WatchStateController {

	private const NAMESPACE = 'gather-grove/courses/v1';

	private Auth $auth;
	private Errors $errors;

	public function __construct(
		private readonly WatchStateRepository $state,
		private readonly LessonRepository $lessons,
		private readonly LessonContentMigration $migration,
		private readonly AccessPolicy $access,
		private readonly MemberContext $member_context,
		private readonly LessonGate $gate
	) {
		$this->auth   = Auth::for( 'gg_courses' );
		$this->errors = Errors::for( 'gg_courses' );
	}

	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/watch-state',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'save' ),
				'permission_callback' => fn () => $this->auth->require_capability_and_nonce( 'gg_view_own_progress' ),
				'args'                => array(
					'lesson_id' => array(
						'required'          => true,
						'sanitize_callback' => 'absint',
						'validate_callback' => static fn ( $v ): bool => is_numeric( $v ) && (int) $v > 0,
					),
					'block_id'  => array(
						'required' => true,
						'type'     => 'string',
					),
					// Seconds into the media. Absent = leave the stored position alone.
					'position'  => array(
						'required' => false,
						'type'     => 'number',
					),
					// A CLAIM that the block's threshold was reached — honored only
					// when the lesson's own content gates that block.
					'satisfied' => array(
						'required' => false,
						'type'     => 'boolean',
					),
				),
			)
		);
	}

	/**
	 * POST /watch-state — save the current member's state for one block.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function save( WP_REST_Request $request ) {
		$member_id = $this->member_context->current_member_id();
		if ( $member_id <= 0 ) {
			return $this->errors->unauthorized();
		}

		$lesson_id = (int) $request['lesson_id'];
		$lesson    = $this->lessons->find( $lesson_id );
		if ( null === $lesson ) {
			return $this->errors->not_found( 'lesson' );
		}

		if ( ! $this->access->can_complete( $member_id, (int) $lesson['course_id'] ) ) {
			return $this->errors->forbidden( __( 'You are not enrolled in this course.', 'gather-grove-courses' ) );
		}

		if ( ! $this->gate->evaluate( $member_id, $lesson_id )->unlocked ) {
			return $this->errors->forbidden( __( 'This lesson is not yet available.', 'gather-grove-courses' ) );
		}

		$block_id = WatchState::block_id( $request['block_id'] ?? '' );
		$blocks   = $this->trackable_blocks( $lesson );
		if ( '' === $block_id || ! isset( $blocks[ $block_id ] ) ) {
			return $this->errors->bad_request( 'invalid_block', __( 'That media is not part of this lesson.', 'gather-grove-courses' ) );
		}

		$position  = WatchState::position( $request['position'] ?? null );
		$satisfied = true === rest_sanitize_boolean( $request['satisfied'] ?? false ) && $blocks[ $block_id ]['gated'];

		if ( null === $position && ! $satisfied ) {
			return $this->errors->bad_request( 'nothing_to_save', __( 'Nothing to save.', 'gather-grove-courses' ) );
		}

		$stored = $this->state->save( $member_id, $lesson_id, $block_id, $position, $satisfied );
		if ( null === $stored ) {
			return $this->errors->server_error();
		}

		return new WP_REST_Response(
			array(
				'lesson_id'  => $lesson_id,
				'block_id'   => $block_id,
				'satisfied'  => $stored['satisfied'],
				'position'   => $stored['position'],
				'updated_at' => $stored['updated_at'],
			),
			200
		);
	}

	/**
	 * The lesson's trackable media blocks, read from its own stored content.
	 * v1 payloads go through the same migration the renderer uses, so the
	 * `v1-primary` id the page carries resolves here too.
	 *
	 * @param array<string, mixed> $lesson
	 * @return array<string, array{type: string, gated: bool}>
	 */
	private function trackable_blocks( array $lesson ): array {
		$raw = $lesson['content_json'] ?? null;
		if ( ! is_string( $raw ) || '' === $raw ) {
			return array();
		}

		$decoded = json_decode( $raw, true );
		if ( ! is_array( $decoded ) ) {
			return array();
		}

		return WatchState::trackable_blocks( $this->migration->to_v2( (string) ( $lesson['content_type'] ?? '' ), $decoded ) );
	}
}
