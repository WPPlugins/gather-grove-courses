<?php
/**
 * REST: lesson reflections (the §2.14 in-lesson note + share).
 *
 * @package GatherGrove\Courses\REST
 */

declare(strict_types=1);

namespace GatherGrove\Courses\REST;

use GatherGrove\Core\REST\Auth;
use GatherGrove\Core\REST\Errors;
use GatherGrove\Courses\Discussion\CommunityBridge;
use GatherGrove\Courses\Discussion\DiscussionPresenter;
use GatherGrove\Courses\Discussion\DiscussionSettings;
use GatherGrove\Courses\Discussion\ReflectionRepository;
use GatherGrove\Courses\Enrollment\AccessPolicy;
use GatherGrove\Courses\Gating\LessonGate;
use GatherGrove\Courses\Lessons\LessonRepository;
use GatherGrove\Courses\Support\MemberContext;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * `POST /reflections` saves the current Member's note on a lesson — always
 * a private row — and, when `share` is true, ALSO publishes it to the
 * member's share target through {@see CommunityBridge}. Sharing is the
 * explicit per-note opt-in (D3): the flag is never defaulted on, and a
 * share that Communities refuses (no target, muted, rate-limited) still
 * keeps the private note and says so, rather than losing the words.
 *
 * `DELETE /reflections/{id}` removes the member's own private note. It
 * never touches a Communities post the note became — that lives under the
 * community's own edit/delete rules.
 *
 * Every write re-checks the enrolled-member gate server-side
 * (`AccessPolicy::can_complete`) and that the course has discussion on —
 * the presenter's decisions are UI, not authorization (§9 defense in depth).
 */
final class ReflectionsController {

	private const NAMESPACE = 'gather-grove/courses/v1';

	private Auth $auth;
	private Errors $errors;

	public function __construct(
		private readonly ReflectionRepository $reflections,
		private readonly LessonRepository $lessons,
		private readonly CommunityBridge $bridge,
		private readonly AccessPolicy $access,
		private readonly MemberContext $member_context,
		private readonly ?LessonGate $gate = null
	) {
		$this->auth   = Auth::for( 'gg_courses' );
		$this->errors = Errors::for( 'gg_courses' );
	}

	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/reflections',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create' ),
				'permission_callback' => fn () => $this->auth->require_capability_and_nonce( 'gg_view_own_progress' ),
				'args'                => array(
					'lesson_id' => array(
						'required'          => true,
						'sanitize_callback' => 'absint',
						'validate_callback' => static fn ( $v ): bool => is_numeric( $v ) && (int) $v > 0,
					),
					'content'   => array(
						'required' => true,
						'type'     => 'string',
					),
					'share'     => array(
						'required' => false,
						'type'     => 'boolean',
						'default'  => false,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/reflections/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'delete' ),
				'permission_callback' => fn () => $this->auth->require_capability_and_nonce( 'gg_view_own_progress' ),
				'args'                => array(
					'id' => array(
						'required'          => true,
						'sanitize_callback' => 'absint',
						'validate_callback' => static fn ( $v ): bool => is_numeric( $v ) && (int) $v > 0,
					),
				),
			)
		);
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public function create( WP_REST_Request $request ) {
		$member_id = $this->member_context->current_member_id();
		if ( $member_id <= 0 ) {
			return $this->errors->unauthorized();
		}

		$lesson = $this->lessons->find( (int) $request['lesson_id'] );
		if ( null === $lesson ) {
			return $this->errors->not_found( 'lesson' );
		}
		$lesson_id = (int) $lesson['id'];
		$course_id = (int) $lesson['course_id'];

		if ( ! DiscussionSettings::enabled( $course_id ) ) {
			return $this->errors->forbidden( __( 'Reflections are not enabled for this course.', 'gather-grove-courses' ) );
		}
		if ( ! $this->access->can_complete( $member_id, $course_id ) ) {
			return $this->errors->forbidden( __( 'You are not enrolled in this course.', 'gather-grove-courses' ) );
		}

		// The lesson must be open to this member, as for completion: a drip
		// step not yet released, a prerequisite not met or a drafted module
		// keeps it closed (security audit 2026-11-19, L-S3). Without this a
		// member could post — and share to their cohort — a reflection on a
		// lesson nobody has been given yet.
		if ( null !== $this->gate && ! $this->gate->evaluate( $member_id, $lesson_id )->unlocked ) {
			return $this->errors->forbidden( __( 'This lesson isn\'t open yet.', 'gather-grove-courses' ) );
		}

		$content = trim( wp_kses_post( (string) $request->get_param( 'content' ) ) );
		if ( '' === $content ) {
			return $this->errors->bad_request( 'empty_reflection', __( 'Write something first.', 'gather-grove-courses' ) );
		}
		if ( mb_strlen( $content ) > ReflectionRepository::MAX_LENGTH ) {
			return $this->errors->bad_request( 'reflection_too_long', __( 'That note is too long — please shorten it.', 'gather-grove-courses' ) );
		}

		$wants_share = (bool) $request->get_param( 'share' );
		$post_id     = $wants_share ? $this->bridge->share( $member_id, $course_id, $lesson_id, $content ) : 0;

		$id = $this->reflections->create( $member_id, $lesson_id, $course_id, $content, $post_id > 0 ? $post_id : null );
		if ( 0 === $id ) {
			return $this->errors->server_error( __( 'Could not save — please try again.', 'gather-grove-courses' ) );
		}

		$note = $this->reflections->find( $id );

		return new WP_REST_Response(
			array(
				'id'           => $id,
				'shared'       => $post_id > 0,
				'share_failed' => $wants_share && 0 === $post_id,
				'html'         => null !== $note ? DiscussionPresenter::note_html( $note, true ) : '',
				'thread_html'  => $post_id > 0 ? $this->bridge->render_discussion( $lesson_id, $member_id ) : null,
			),
			201
		);
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete( WP_REST_Request $request ) {
		$member_id = $this->member_context->current_member_id();
		if ( $member_id <= 0 ) {
			return $this->errors->unauthorized();
		}

		$note = $this->reflections->find( (int) $request['id'] );
		if ( null === $note || $note['member_id'] !== $member_id ) {
			return $this->errors->not_found( 'reflection' );
		}

		if ( ! $this->reflections->delete_own( $note['id'], $member_id ) ) {
			return $this->errors->server_error( __( 'Could not delete — please try again.', 'gather-grove-courses' ) );
		}

		return new WP_REST_Response( array( 'deleted' => true ), 200 );
	}
}
