<?php
/**
 * REST: member progress reads + lesson completion.
 *
 * @package GatherGrove\Courses\REST
 */

declare(strict_types=1);

namespace GatherGrove\Courses\REST;

use GatherGrove\Core\REST\Auth;
use GatherGrove\Core\REST\Errors;
use GatherGrove\Courses\Bridge\RecordingResolver;
use GatherGrove\Courses\Enrollment\AccessPolicy;
use GatherGrove\Courses\Frontend\PlayerView;
use GatherGrove\Courses\Gating\LessonGate;
use GatherGrove\Courses\Lessons\LessonRepository;
use GatherGrove\Courses\Lessons\InteractiveGate;
use GatherGrove\Courses\Lessons\WatchGate;
use GatherGrove\Courses\Progress\CompletionService;
use GatherGrove\Courses\Progress\ProgressRepository;
use GatherGrove\Courses\Progress\StepProgress;
use GatherGrove\Courses\Progress\WatchStateRepository;
use GatherGrove\Courses\Support\MemberContext;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * The progress slice of the Courses REST surface (courses-spec §5.4), under
 * `gather-grove/courses/v1`:
 *
 *   GET  /progress/{course_id}  — the current Member's progress in a course.
 *   POST /progress/complete     — mark a lesson complete.
 *
 * The completion route serves two callers with one handler:
 *   - **Self** (the player's "Mark as watched/complete" — §3.2): the current
 *     Member, gated on `gg_view_own_progress` + active access (AccessPolicy).
 *     A live lesson is the recording-watch path — `recording_watched` with the
 *     provenance `source_session_id`, accepted only when an eligible recording
 *     actually exists (else 403; it completes via attendance). On-demand is `manual`.
 *   - **Admin manual mark** (§5.4): a `member_id` other than the caller's,
 *     gated on `gg_manage_enrollments`. Source is `manual`.
 *
 * **The client never names its own `completion_source`.** It may assert only
 * "I reached the end of these media blocks"; this controller re-reads the
 * lesson's own `content_json`, confirms those blocks genuinely exist and are
 * genuinely watch-gated, and picks the source itself (`media_watched`). A lesson
 * whose content carries a gate cannot be self-marked `manual` at all — that
 * would be a bypass with no devtools required. The admin path is unaffected:
 * `gg_manage_enrollments` is the deliberate override, exactly as it is for the
 * ADR 0009 drip gate below.
 *
 * Completion runs through {@see CompletionService} so the events and
 * course-completion detection match the attendance bridge exactly. Access is
 * re-checked here even though the renderer checks it too — defense in depth
 * (courses-spec §9).
 */
final class ProgressController {

	private const NAMESPACE = 'gather-grove/courses/v1';

	/**
	 * Permission helpers bound to the `gg_courses` code prefix.
	 *
	 * @var Auth
	 */
	private Auth $auth;

	/**
	 * WP_Error factory bound to the `gg_courses` code prefix.
	 *
	 * @var Errors
	 */
	private Errors $errors;

	public function __construct(
		private readonly ProgressRepository $progress,
		private readonly LessonRepository $lessons,
		private readonly CompletionService $completion,
		private readonly AccessPolicy $access,
		private readonly MemberContext $member_context,
		private readonly RecordingResolver $recordings,
		private readonly LessonGate $gate,
		private readonly WatchStateRepository $watch_state,
		private readonly StepProgress $steps
	) {
		$this->auth   = Auth::for( 'gg_courses' );
		$this->errors = Errors::for( 'gg_courses' );
	}

	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/progress/(?P<course_id>\d+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_progress' ),
				'permission_callback' => fn () => $this->auth->require_capability( 'gg_view_own_progress' ),
				'args'                => array(
					'course_id' => array(
						'required'          => true,
						'sanitize_callback' => 'absint',
						'validate_callback' => static fn ( $v ): bool => is_numeric( $v ) && (int) $v > 0,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/progress/complete',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'complete' ),
				// Base gate: logged in, owns-progress cap, valid nonce. The handler
				// escalates to gg_manage_enrollments when acting on another Member.
				'permission_callback' => fn () => $this->auth->require_capability_and_nonce( 'gg_view_own_progress' ),
				'args'                => array(
					'lesson_id'                  => array(
						'required'          => true,
						'sanitize_callback' => 'absint',
						'validate_callback' => static fn ( $v ): bool => is_numeric( $v ) && (int) $v > 0,
					),
					'member_id'                  => array(
						'required'          => false,
						'sanitize_callback' => 'absint',
					),
					// The media blocks the client claims to have watched through.
					// A CLAIM, not an authorization: the handler re-reads the
					// lesson and decides for itself what it means.
					'media_blocks'               => array(
						'required' => false,
						'type'     => 'array',
						'items'    => array( 'type' => 'string' ),
					),
					// Interactive blocks the client says the member finished
					// (spec §1.6). Same posture: a claim, re-checked against
					// the lesson's own content.
					'claimed_interactive_blocks' => array(
						'required' => false,
						'type'     => 'array',
						'items'    => array( 'type' => 'string' ),
					),
				),
			)
		);
	}

	/**
	 * GET /progress/{course_id} — the current Member's progress in a course.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_progress( WP_REST_Request $request ) {
		$member_id = $this->member_context->current_member_id();
		if ( $member_id <= 0 ) {
			return $this->errors->unauthorized();
		}

		$course_id = (int) $request['course_id'];

		return new WP_REST_Response( $this->progress_summary( $member_id, $course_id ), 200 );
	}

	/**
	 * POST /progress/complete — mark a lesson complete for the current Member, or
	 * (with `member_id` + `gg_manage_enrollments`) for another Member.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function complete( WP_REST_Request $request ) {
		$current_member = $this->member_context->current_member_id();
		if ( $current_member <= 0 ) {
			return $this->errors->unauthorized();
		}

		$lesson_id = (int) $request['lesson_id'];
		$lesson    = $this->lessons->find( $lesson_id );
		if ( null === $lesson ) {
			return $this->errors->not_found( 'lesson' );
		}

		$course_id       = $lesson['course_id'];
		$target_member   = (int) ( $request['member_id'] ?? 0 );
		$acting_on_other = $target_member > 0 && $target_member !== $current_member;
		$member_id       = $acting_on_other ? $target_member : $current_member;
		$source_session  = null;

		if ( $acting_on_other ) {
			// Marking someone else complete is an admin operation (§5.4).
			if ( ! current_user_can( 'gg_manage_enrollments' ) ) {
				return $this->errors->forbidden();
			}
			$source = 'manual';
		} elseif ( 1 === (int) $lesson['live_session_required'] ) {
			// Self-completing a live lesson is the recording-watch path (§3.2): only
			// valid when the Member can view the course AND a recording they're
			// eligible for actually exists. No recording ⇒ this lesson completes via
			// attendance (§3.1), not a self-mark — mirror the player's gate (§9).
			if ( ! $this->access->can_complete( $member_id, $course_id ) ) {
				return $this->errors->forbidden( __( 'You are not enrolled in this course.', 'gather-grove-courses' ) );
			}
			$recording = $this->recordings->recording_state( $lesson_id, $member_id, (string) $lesson['recording_policy'] );
			if ( 'available' !== $recording['state'] ) {
				return $this->errors->forbidden( __( 'This lesson is completed by attending the live session; no recording is available to watch.', 'gather-grove-courses' ) );
			}
			$source         = 'recording_watched';
			$source_session = $recording['session_id'];
		} else {
			// On-demand lesson: a self-mark is a manual completion, unless the
			// lesson's own content gates it behind watching (D6/D12).
			if ( ! $this->access->can_complete( $member_id, $course_id ) ) {
				return $this->errors->forbidden( __( 'You are not enrolled in this course.', 'gather-grove-courses' ) );
			}

			// Every interactive block that gates (InteractiveGate) must be
			// claimed, whatever the media gate says. A nudge like the watch
			// claim, not anti-cheat: courses that need proof use a quiz.
			$interactive = InteractiveGate::gated_block_ids( $lesson['content_json'] ?? null );
			if ( array() !== array_diff( $interactive, $this->claimed_block_ids( $request, 'claimed_interactive_blocks' ) ) ) {
				return $this->errors->forbidden( __( 'Finish the activity to mark this complete.', 'gather-grove-courses' ) );
			}

			$gated = $this->gated_media_blocks( $lesson );
			if ( array() === $gated ) {
				$source = 'manual';
			} else {
				// What this request claims, plus what the member already
				// satisfied on ANY device (D13) — watching on a phone and then
				// completing on a laptop is the point of storing it. The stored
				// set passed the same trust boundary on its way in
				// (`WatchStateController` only keeps a flag for a block that is
				// genuinely gated), and only today's gated ids matter to the
				// check below — a stale row for a block since removed satisfies
				// nothing.
				$claimed = array_values(
					array_unique(
						array_merge(
							$this->claimed_media_blocks( $request ),
							$this->watch_state->satisfied_blocks( $member_id, $lesson_id )
						)
					)
				);

				// **Every** flagged block must be satisfied, not just one (D11): a
				// main video gated at 90 alongside an ungated aside is expressible,
				// and so is a lesson with two gated videos.
				if ( array() !== array_diff( $gated, $claimed ) ) {
					return $this->errors->forbidden( __( 'Watch to the end to mark this complete.', 'gather-grove-courses' ) );
				}

				$source = 'media_watched';
			}
		}

		// Defense in depth (ADR 0009 §1, mirroring the §9 access pattern): a Member
		// cannot self-complete a lesson the gate has locked (drip not released, or an
		// earlier module incomplete). The admin manual mark intentionally bypasses
		// this — `gg_manage_enrollments` is the override path. The live recording-
		// watch case is unaffected: the gate always reports the live lesson itself
		// unlocked (it is viewable; its siblings are what drip-gate).
		if ( ! $acting_on_other && ! $this->gate->evaluate( $member_id, $lesson_id )->unlocked ) {
			return $this->errors->forbidden( __( 'This lesson is not yet available.', 'gather-grove-courses' ) );
		}

		$transitioned = $this->completion->complete( $member_id, $lesson_id, $course_id, $source, $source_session );

		$payload              = $this->progress_summary( $member_id, $course_id );
		$payload['lesson_id'] = $lesson_id;
		$payload['state']     = 'completed';
		$payload['changed']   = $transitioned; // false = was already complete (idempotent).

		return new WP_REST_Response( $payload, 200 );
	}

	/**
	 * The ids of every media block in this lesson that carries a watch gate.
	 *
	 * **This is the whole trust boundary of the feature.** The client tells us
	 * which blocks it believes it watched; it does not get to say which blocks are
	 * gated, what the threshold was, or what `completion_source` its completion
	 * deserves. All of that is re-read from the lesson's own stored
	 * `content_json` here — the same stance {@see
	 * \GatherGrove\Courses\Enrollment\FormCompletionListener} takes toward
	 * client-supplied placement context, and the reason
	 * `Lessons\LessonContentSanitizer` is the only writer of this shape.
	 *
	 * A lesson with no media has nowhere to put a `watch_percent`, so text, quiz
	 * and form lessons come back empty and are ungated by construction rather than
	 * by a check somebody could forget (D11). The rule itself lives in {@see
	 * WatchGate}, shared with the renderer and the player, so a block counts as
	 * gated here only if it renders as markup that can report coverage — a gated
	 * YouTube/Vimeo block can never send a claim, and must not be required.
	 *
	 * @param array<string, mixed> $lesson
	 * @return list<string>
	 */
	private function gated_media_blocks( array $lesson ): array {
		return WatchGate::gated_block_ids( $lesson['content_json'] ?? null );
	}

	/**
	 * The block ids the request claims were watched through, sanitized.
	 *
	 * Deliberately naive about *why* the client thinks so — coverage tracking
	 * lives entirely in the page and only this list of ids ever crosses the wire
	 * (D7). A member with devtools can send whatever they like, exactly as they can
	 * click "Mark complete" without reading; the gate is a friendlier default, not
	 * proof of attention, and no watch *trace* is ever transmitted or stored — the
	 * most D13 keeps is the per-block outcome (satisfied, last position).
	 *
	 * @return list<string>
	 */
	private function claimed_media_blocks( WP_REST_Request $request ): array {
		return $this->claimed_block_ids( $request, 'media_blocks' );
	}

	/**
	 * A list of block ids from one request parameter, sanitized to the
	 * alphabet the sanitizer constrains block ids to.
	 *
	 * @return list<string>
	 */
	private function claimed_block_ids( WP_REST_Request $request, string $param ): array {
		$claimed = $request[ $param ] ?? array();
		if ( ! is_array( $claimed ) ) {
			return array();
		}

		$clean = array();
		foreach ( $claimed as $id ) {
			if ( ! is_scalar( $id ) ) {
				continue;
			}
			// Same alphabet the sanitizer constrains block ids to.
			$id = (string) preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $id );
			if ( '' !== $id ) {
				$clean[] = substr( $id, 0, 40 );
			}
		}

		return $clean;
	}

	/**
	 * Shared progress summary for a Member in a course.
	 *
	 * @return array{course_id:int, total:int, completed:int, percent:int, label:string}
	 */
	private function progress_summary( int $member_id, int $course_id ): array {
		$total     = $this->lessons->published_lesson_count( $course_id );
		$map       = $this->progress->completed_lesson_map( $member_id, $course_id );
		$completed = count( $map );

		return array(
			'course_id' => $course_id,
			'total'     => $total,
			'completed' => $completed,
			// Partial credit from step check-offs when the course has them on.
			'percent'   => $this->steps->percent( $member_id, $course_id, $map, $total ),
			'label'     => PlayerView::progress_label( $completed, $total ),
		);
	}
}
