<?php
/**
 * REST: a course's members — list, add, remove, restore, and a people search.
 *
 * @package GatherGrove\Courses\REST
 */

declare(strict_types=1);

namespace GatherGrove\Courses\REST;

use GatherGrove\Core\REST\Auth;
use GatherGrove\Core\REST\Errors;
use GatherGrove\Courses\Enrollment\EnrollmentRepository;
use GatherGrove\Courses\Enrollment\EnrollmentService;
use GatherGrove\Courses\PostTypes\CoursePostType;
use GatherGrove\Courses\Support\MemberContext;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * The course builder's Members panel, under `gather-grove/courses/v1`:
 *
 *   GET    /courses/{course_id}/members                         — who is enrolled
 *                                                                 (`status=removed`: who was removed)
 *   POST   /courses/{course_id}/members                         — add a person (`user_id`)
 *   DELETE /courses/{course_id}/members/{enrollment_id}         — remove them
 *   POST   /courses/{course_id}/members/{enrollment_id}/restore — bring a removed person back
 *   GET    /members/search?search=…                             — find a person to add
 *
 * Member data, so every route needs `gg_manage_enrollments`, and the writes
 * the REST nonce too (core `Auth`). An add and a restore both go through
 * {@see EnrollmentService} with source `manual`, so they fire the same
 * `enrollment_created` hook and `course.enrolled` activity as a purchase. A
 * remove cancels the enrollment and keeps the member's progress; a restore
 * revives that same row, so the progress is there again.
 *
 * Nothing here needs `gg_manage_courses`: this panel is also the whole of the
 * Members-only screen an enrollments-only role reaches (`Admin\Menu`).
 */
final class MembersController {

	private const NAMESPACE = 'gather-grove/courses/v1';

	/**
	 * Most people a search returns.
	 */
	private const SEARCH_LIMIT = 10;

	public const STATUS_ACTIVE  = 'active';
	public const STATUS_REMOVED = 'removed';

	private Auth $auth;

	private Errors $errors;

	/**
	 * @param EnrollmentRepository  $enrollments Enrollment rows.
	 * @param EnrollmentService     $service     The enrollment choke point.
	 * @param MemberContext         $members     Member ↔ WP user identity seam.
	 */
	public function __construct(
		private readonly EnrollmentRepository $enrollments,
		private readonly EnrollmentService $service,
		private readonly MemberContext $members,
	) {
		$this->auth   = Auth::for( 'gg_courses' );
		$this->errors = Errors::for( 'gg_courses' );
	}

	public function register_routes(): void {
		$add_args = array(
			'user_id' => array(
				'type'     => 'integer',
				'required' => true,
				'minimum'  => 1,
			),
		);
		

		register_rest_route(
			self::NAMESPACE,
			'/courses/(?P<course_id>\d+)/members',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_members' ),
					'permission_callback' => fn () => $this->auth->require_capability( 'gg_manage_enrollments' ),
					'args'                => array(
						'status' => array(
							'type'    => 'string',
							'enum'    => array( self::STATUS_ACTIVE, self::STATUS_REMOVED ),
							'default' => self::STATUS_ACTIVE,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'add_member' ),
					'permission_callback' => fn () => $this->auth->require_capability_and_nonce( 'gg_manage_enrollments' ),
					'args'                => $add_args,
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/courses/(?P<course_id>\d+)/members/(?P<enrollment_id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'remove_member' ),
					'permission_callback' => fn () => $this->auth->require_capability_and_nonce( 'gg_manage_enrollments' ),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/courses/(?P<course_id>\d+)/members/(?P<enrollment_id>\d+)/restore',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'restore_member' ),
					'permission_callback' => fn () => $this->auth->require_capability_and_nonce( 'gg_manage_enrollments' ),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/members/search',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'search' ),
					'permission_callback' => fn () => $this->auth->require_capability( 'gg_manage_enrollments' ),
					'args'                => array(
						'search' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);
	}

	/**
	 * Every active enrollment in the course, with the person's name and email —
	 * or, with `status=removed`, every enrollment that was cancelled (removed
	 * by hand or by a refund) and can be restored.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function list_members( WP_REST_Request $request ) {
		$course_id = (int) $request['course_id'];
		if ( ! $this->is_course( $course_id ) ) {
			return $this->errors->not_found( 'course' );
		}

		$rows = array();
		if ( self::STATUS_REMOVED === $request['status'] ) {
			foreach ( $this->enrollments->list_removed_for_course( $course_id ) as $row ) {
				$rows[] = $this->member_row( $row['id'], $row['member_id'], $row['enrollment_source'], $row['created_at'], $row['cohort_id'] )
					+ array( 'removed_at' => $row['removed_at'] );
			}
		} else {
			foreach ( $this->enrollments->list_for_course( $course_id ) as $row ) {
				$rows[] = $this->member_row( $row['id'], $row['member_id'], $row['enrollment_source'], $row['created_at'], $row['cohort_id'] );
			}
		}

		$data = array( 'members' => $rows );
		

		return new WP_REST_Response( $data, 200 );
	}

	/**
	 * Enroll a person (by WordPress user id). Adding someone already enrolled
	 * succeeds without creating a second enrollment.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function add_member( WP_REST_Request $request ) {
		$course_id = (int) $request['course_id'];
		if ( ! $this->is_course( $course_id ) ) {
			return $this->errors->not_found( 'course' );
		}

		$user_id = (int) $request['user_id'];
		if ( false === get_userdata( $user_id ) ) {
			return $this->errors->not_found( 'user' );
		}

		$member_id = $this->members->member_id_for_user( $user_id );
		if ( $member_id <= 0 ) {
			return $this->errors->bad_request( 'no_member', __( 'That person has no member record on this site yet.', 'gather-grove-courses' ) );
		}

		$cohort_id = null;
		

		$result = $this->service->enroll( $member_id, $course_id, EnrollmentService::SOURCE_MANUAL, $cohort_id );
		if ( EnrollmentService::FAILED === $result['status'] ) {
			return $this->errors->server_error();
		}

		

		$current = $this->enrollments->find( $result['enrollment_id'] );

		return new WP_REST_Response(
			array(
				'status' => $result['status'],
				'member' => $this->member_row( $result['enrollment_id'], $member_id, EnrollmentService::SOURCE_MANUAL, gmdate( 'Y-m-d H:i:s' ), null === $current ? null : $current['cohort_id'] ),
			),
			EnrollmentService::CREATED === $result['status'] ? 201 : 200
		);
	}

	/**
	 * Remove a person from the course (cancel the enrollment, keep progress).
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function remove_member( WP_REST_Request $request ) {
		$course_id  = (int) $request['course_id'];
		$enrollment = $this->enrollments->find( (int) $request['enrollment_id'] );
		if ( null === $enrollment || $enrollment['course_id'] !== $course_id ) {
			return $this->errors->not_found( 'enrollment' );
		}

		$removed = $this->service->unenroll( $enrollment['id'], 'manual_removal' );

		return new WP_REST_Response( array( 'removed' => $removed ), 200 );
	}

	/**
	 * Bring a removed person back: the same row is re-activated, so their
	 * progress is there again, and the re-add's hook and activity fire.
	 * Restoring someone already active succeeds and changes nothing.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function restore_member( WP_REST_Request $request ) {
		$course_id  = (int) $request['course_id'];
		$enrollment = $this->enrollments->find( (int) $request['enrollment_id'] );
		if ( null === $enrollment || $enrollment['course_id'] !== $course_id ) {
			return $this->errors->not_found( 'enrollment' );
		}

		$cohort_id = null;
		

		$result = $this->service->restore( $enrollment['id'], $cohort_id );
		if ( EnrollmentService::FAILED === $result['status'] || EnrollmentService::NOT_FOUND === $result['status'] ) {
			return $this->errors->server_error();
		}

		$current = $this->enrollments->find( $enrollment['id'] );

		return new WP_REST_Response(
			array(
				'status' => $result['status'],
				'member' => $this->member_row( $enrollment['id'], $enrollment['member_id'], EnrollmentService::SOURCE_MANUAL, gmdate( 'Y-m-d H:i:s' ), null === $current ? null : $current['cohort_id'] ),
			),
			200
		);
	}

	/**
	 * Find people to add: WordPress users by name, username or email.
	 *
	 * @return WP_REST_Response
	 */
	public function search( WP_REST_Request $request ) {
		$term = trim( (string) $request['search'] );
		if ( strlen( $term ) < 2 ) {
			return new WP_REST_Response( array( 'people' => array() ), 200 );
		}

		$users = get_users(
			array(
				'search'         => '*' . $term . '*',
				'search_columns' => array( 'user_login', 'user_email', 'display_name' ),
				'number'         => self::SEARCH_LIMIT,
				'orderby'        => 'display_name',
				'fields'         => array( 'ID', 'display_name', 'user_email' ),
			)
		);

		$people = array();
		foreach ( $users as $user ) {
			$people[] = array(
				'user_id' => (int) $user->ID,
				'name'    => (string) $user->display_name,
				'email'   => (string) $user->user_email,
			);
		}

		return new WP_REST_Response( array( 'people' => $people ), 200 );
	}

	/**
	 * One row of the members list.
	 *
	 * @return array{id:int, member_id:int, user_id:int, name:string, email:string, enrollment_source:string, created_at:string, cohort_id:?int}
	 */
	private function member_row( int $enrollment_id, int $member_id, string $source, string $created_at, ?int $cohort_id = null ): array {
		$user_id = $this->members->wp_user_id_for_member( $member_id );
		$user    = $user_id > 0 ? get_userdata( $user_id ) : false;
		$name    = false !== $user ? (string) $user->display_name : '';

		return array(
			'id'                => $enrollment_id,
			'member_id'         => $member_id,
			'user_id'           => $user_id,
			/* translators: %d: member id, shown when the member has no display name. */
			'name'              => '' !== $name ? $name : sprintf( __( 'Member #%d', 'gather-grove-courses' ), $member_id ),
			'email'             => false !== $user ? (string) $user->user_email : '',
			'enrollment_source' => $source,
			'created_at'        => $created_at,
			'cohort_id'         => $cohort_id,
		);
	}

	private function is_course( int $course_id ): bool {
		return $course_id > 0 && CoursePostType::POST_TYPE === get_post_type( $course_id );
	}
}
