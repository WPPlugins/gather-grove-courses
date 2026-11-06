<?php
/**
 * REST: the current member's step check-offs (one per video in a lesson).
 *
 * @package GatherGrove\Courses\REST
 */

declare(strict_types=1);

namespace GatherGrove\Courses\REST;

use GatherGrove\Core\REST\Auth;
use GatherGrove\Core\REST\Errors;
use GatherGrove\Courses\Enrollment\AccessPolicy;
use GatherGrove\Courses\Frontend\PlayerView;
use GatherGrove\Courses\Gating\LessonGate;
use GatherGrove\Courses\Lessons\LessonRepository;
use GatherGrove\Courses\Progress\ProgressRepository;
use GatherGrove\Courses\Progress\StepCheckRepository;
use GatherGrove\Courses\Progress\StepChecks;
use GatherGrove\Courses\Progress\StepProgress;
use GatherGrove\Courses\Progress\WatchState;
use GatherGrove\Courses\Support\MemberContext;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * `POST /steps` under `gather-grove/courses/v1` — tick or untick one video
 * inside a lesson for the current member, and answer with the repainted
 * numbers: the lesson's done-of-total and the course percentage.
 *
 * Access is checked exactly as {@see WatchStateController} does it: the
 * member can complete in this course (a teacher or preview viewer writes
 * nothing) and the drip/prerequisite gate has unlocked the lesson. The block
 * must be a step in the lesson's own stored content under the course's
 * setting ({@see \GatherGrove\Courses\Progress\StepChecks}) — so the setting
 * being off refuses every write.
 *
 * **A tick never completes a lesson here.** When the last step is ticked
 * the response says `all_done`, and `player.js` presses the lesson's own
 * Mark complete button if the page offers an enabled one. That keeps every
 * completion on {@see ProgressController}'s path, with its watch, interactive
 * and live-lesson rules, instead of a second copy of them here.
 */
final class StepChecksController {

	private const NAMESPACE = 'gather-grove/courses/v1';

	private Auth $auth;
	private Errors $errors;

	public function __construct(
		private readonly StepCheckRepository $checks,
		private readonly StepProgress $steps,
		private readonly LessonRepository $lessons,
		private readonly ProgressRepository $progress,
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
			'/steps',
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
					'done'      => array(
						'required' => true,
						'type'     => 'boolean',
					),
				),
			)
		);
	}

	/**
	 * POST /steps — tick or untick one step for the current member.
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

		$course_id = (int) $lesson['course_id'];
		if ( ! $this->access->can_complete( $member_id, $course_id ) ) {
			return $this->errors->forbidden( __( 'You are not enrolled in this course.', 'gather-grove-courses' ) );
		}

		if ( ! $this->gate->evaluate( $member_id, $lesson_id )->unlocked ) {
			return $this->errors->forbidden( __( 'This lesson is not yet available.', 'gather-grove-courses' ) );
		}

		$steps    = $this->steps->lesson_steps( $lesson );
		$block_id = WatchState::block_id( $request['block_id'] ?? '' );
		if ( '' === $block_id || ! in_array( $block_id, $steps, true ) ) {
			return $this->errors->bad_request( 'invalid_step', __( 'That video is not a step in this lesson.', 'gather-grove-courses' ) );
		}

		$done = true === rest_sanitize_boolean( $request['done'] ?? false );
		if ( ! $this->checks->set( $member_id, $lesson_id, $course_id, $block_id, $done ) ) {
			return $this->errors->server_error();
		}

		$ticked    = array_values( array_intersect( $steps, $this->checks->for_lesson( $member_id, $lesson_id ) ) );
		$completed = $this->progress->completed_lesson_map( $member_id, $course_id );
		$total     = $this->lessons->published_lesson_count( $course_id );

		return new WP_REST_Response(
			array(
				'lesson_id'   => $lesson_id,
				'block_id'    => $block_id,
				'done'        => $done,
				'steps_done'  => count( $ticked ),
				'steps_total' => count( $steps ),
				'all_done'    => count( $ticked ) === count( $steps ),
				'summary'     => PlayerView::steps_summary_text( count( $ticked ), count( $steps ), StepChecks::mode( $course_id ) ),
				'course_id'   => $course_id,
				'total'       => $total,
				'completed'   => count( $completed ),
				'percent'     => $this->steps->percent( $member_id, $course_id, $completed, $total ),
				'label'       => PlayerView::progress_label( count( $completed ), $total ),
			),
			200
		);
	}
}
