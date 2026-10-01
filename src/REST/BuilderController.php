<?php
/**
 * REST: course builder (module + lesson authoring).
 *
 * @package GatherGrove\Courses\REST
 */

declare(strict_types=1);

namespace GatherGrove\Courses\REST;

use GatherGrove\Core\REST\Auth;
use GatherGrove\Core\REST\Errors;
use GatherGrove\Courses\Lessons\LessonContentMigration;
use GatherGrove\Courses\Lessons\LessonContentSanitizer;
use GatherGrove\Courses\Lessons\LessonDeleter;
use GatherGrove\Courses\Lessons\LessonRepository;
use GatherGrove\Courses\Modules\ModuleRepository;
use GatherGrove\Courses\PostTypes\CoursePostType;
use GatherGrove\Courses\Support\Sanitizer;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * The authoring slice of the Courses REST surface (courses-spec §4.1 "Admin
 * builder UX"), under `gather-grove/courses/v1`. Powers the two-pane builder:
 * the outline read plus module/lesson create / update / delete / reorder.
 *
 *   GET    /courses/{course_id}/builder    — editable outline (drafts included)
 *   POST   /courses/{course_id}/modules    — create module
 *   POST   /modules/{module_id}            — update module (EDITABLE)
 *   DELETE /modules/{module_id}            — delete module + its lessons
 *   POST   /modules/{module_id}/lessons    — create lesson
 *   POST   /lessons/{lesson_id}            — update lesson (EDITABLE; content too)
 *   DELETE /lessons/{lesson_id}            — delete lesson
 *   POST   /courses/{course_id}/reorder    — persist module/lesson order
 *   POST   /preferences/authoring-format   — the caller's "Authoring format" default (html|md)
 *
 * Every route requires `gg_manage_courses`; writes additionally require the REST
 * nonce (core `Auth`). Mutations fire `gather_grove/courses/course_updated`
 * (§5.1) so the course-outline cache (§8.3) invalidates. Lesson content is
 * sanitized through {@see LessonContentSanitizer} before storage — the
 * sanitizer is the enforcement point (it accepts v1 or v2 payloads and always
 * stores v2 blocks); this controller only validates structurally. The read
 * path returns v2 unconditionally: stored v1 rows are migrated in memory via
 * the shared {@see LessonContentMigration}, so the builder UI only ever sees
 * blocks.
 */
final class BuilderController {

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
		private readonly ModuleRepository $modules,
		private readonly LessonRepository $lessons,
		private readonly LessonDeleter $deleter,
		private readonly LessonContentSanitizer $content,
		private readonly Sanitizer $sanitizer,
		private readonly LessonContentMigration $migration,
		private readonly \GatherGrove\Courses\Resources\CourseResources $resources
	) {
		$this->auth   = Auth::for( 'gg_courses' );
		$this->errors = Errors::for( 'gg_courses' );
	}

	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/courses/(?P<course_id>\d+)/builder',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_outline' ),
				'permission_callback' => fn () => $this->auth->require_capability( 'gg_manage_courses' ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/courses/(?P<course_id>\d+)/modules',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create_module' ),
				'permission_callback' => fn () => $this->auth->require_capability_and_nonce( 'gg_manage_courses' ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/modules/(?P<module_id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_module' ),
					'permission_callback' => fn () => $this->auth->require_capability_and_nonce( 'gg_manage_courses' ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_module' ),
					'permission_callback' => fn () => $this->auth->require_capability_and_nonce( 'gg_manage_courses' ),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/modules/(?P<module_id>\d+)/lessons',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create_lesson' ),
				'permission_callback' => fn () => $this->auth->require_capability_and_nonce( 'gg_manage_courses' ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/lessons/(?P<lesson_id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_lesson' ),
					'permission_callback' => fn () => $this->auth->require_capability_and_nonce( 'gg_manage_courses' ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_lesson' ),
					'permission_callback' => fn () => $this->auth->require_capability_and_nonce( 'gg_manage_courses' ),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/courses/(?P<course_id>\d+)/reorder',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'reorder' ),
				'permission_callback' => fn () => $this->auth->require_capability_and_nonce( 'gg_manage_courses' ),
			)
		);
		// The course-wide Resource Library definition (1.23.0). Read rides on
		// the builder outline; this is the write.
		register_rest_route(
			self::NAMESPACE,
			'/courses/(?P<course_id>\d+)/resources',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'save_resources' ),
				'permission_callback' => fn () => $this->auth->require_capability_and_nonce( 'gg_manage_courses' ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/preferences/authoring-format',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'update_authoring_format' ),
				'permission_callback' => fn () => $this->auth->require_capability_and_nonce( 'gg_manage_courses' ),
			)
		);
	}

	/**
	 * GET the editable outline: modules (any status) each with their lessons
	 * (drafts included), lesson content decoded for the editor.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_outline( WP_REST_Request $request ) {
		$course_id = (int) $request['course_id'];
		if ( ! $this->is_course( $course_id ) ) {
			return $this->errors->not_found( 'course' );
		}

		$lessons_by_module = array();
		foreach ( $this->lessons->for_builder( $course_id ) as $lesson ) {
			$lessons_by_module[ $lesson['module_id'] ][] = array(
				'id'                     => $lesson['id'],
				// The player addresses lessons by uuid, not by row id — the
				// builder needs it to deep-link a preview at a single lesson.
				'uuid'                   => $lesson['uuid'],
				'title'                  => $lesson['title'],
				'position'               => $lesson['position'],
				'content_type'           => $lesson['content_type'],
				'is_preview'             => $lesson['is_preview'],
				'live_session_required'  => $lesson['live_session_required'],
				'recording_policy'       => $lesson['recording_policy'],
				'estimated_duration_min' => $lesson['estimated_duration_min'],
				'cohort_position'        => $lesson['cohort_position'],
				'content'                => $this->editor_content( (string) $lesson['content_type'], $lesson['content_json'] ),
			);
		}

		$modules = array();
		foreach ( $this->modules->list_for_course( $course_id ) as $module ) {
			$modules[] = array(
				'id'                     => $module['id'],
				'title'                  => $module['title'],
				'position'               => $module['position'],
				'status'                 => $module['status'],
				'prerequisite_module_id' => $module['prerequisite_module_id'],
				'lessons'                => $lessons_by_module[ $module['id'] ] ?? array(),
			);
		}

		return new WP_REST_Response(
			array(
				'course_id' => $course_id,
				'title'     => get_the_title( $course_id ),
				'modules'   => $modules,
				'resources' => $this->resources->for_course( $course_id ),
			),
			200
		);
	}

	/**
	 * POST the course-wide Resource Library definition (sections + the two
	 * lesson-sourcing flags). Whole-document replace, like a lesson's content:
	 * the builder always sends the full structure.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function save_resources( WP_REST_Request $request ) {
		$course_id = (int) $request['course_id'];
		if ( ! $this->is_course( $course_id ) ) {
			return $this->errors->not_found( 'course' );
		}

		// A whole-document replace, so a body that isn't a JSON object must be
		// refused: read as empty, it would silently wipe the course's library.
		$body = $request->get_json_params();
		if ( ! is_array( $body ) || ! array_key_exists( 'sections', $body ) ) {
			return $this->errors->bad_request(
				'invalid_resources',
				__( 'Send the Resource Library as a JSON object with a "sections" list.', 'gather-grove-courses' )
			);
		}

		$saved = $this->resources->save( $course_id, $body );
		$this->touch_course( $course_id, 'resources' );

		return new WP_REST_Response( $saved, 200 );
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_module( WP_REST_Request $request ) {
		$course_id = (int) $request['course_id'];
		if ( ! $this->is_course( $course_id ) ) {
			return $this->errors->not_found( 'course' );
		}

		$title = $this->sanitizer->text( (string) ( $request['title'] ?? '' ) );
		if ( '' === $title ) {
			$title = __( 'Untitled module', 'gather-grove-courses' );
		}

		$module_id = $this->modules->create( $course_id, $title );
		if ( $module_id <= 0 ) {
			return $this->errors->server_error();
		}

		$this->touch_course( $course_id, 'module_created' );

		return new WP_REST_Response(
			array(
				'id'      => $module_id,
				'title'   => $title,
				'lessons' => array(),
				'status'  => 'published',
			),
			201
		);
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_module( WP_REST_Request $request ) {
		$module_id = (int) $request['module_id'];
		$module    = $this->modules->find( $module_id );
		if ( null === $module ) {
			return $this->errors->not_found( 'module' );
		}

		$fields = array();
		if ( null !== $request['title'] ) {
			$fields['title'] = $this->sanitizer->text( (string) $request['title'] );
		}
		if ( null !== $request['status'] ) {
			$fields['status'] = $this->module_status( (string) $request['status'] );
		}
		// "Unlocks after" prerequisite (ADR 0009 §4). A 0/empty value clears it;
		// a value that isn't another module in the same course is rejected to null
		// (never trust the client to scope the edge). `array_key_exists` lets an
		// explicit clear through ModuleRepository::update's null-clears contract.
		if ( $request->has_param( 'prerequisite_module_id' ) ) {
			$fields['prerequisite_module_id'] = $this->resolve_module_prereq( $request['prerequisite_module_id'], $module );
		}
		if ( array() === $fields ) {
			return $this->errors->bad_request( 'no_fields', __( 'Nothing to update.', 'gather-grove-courses' ) );
		}

		$this->modules->update( $module_id, $fields );
		$this->touch_course( $module['course_id'], 'module_updated' );

		return new WP_REST_Response( array( 'id' => $module_id ) + $fields, 200 );
	}

	/**
	 * Delete a module and cascade-delete its lessons.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_module( WP_REST_Request $request ) {
		$module_id = (int) $request['module_id'];
		$module    = $this->modules->find( $module_id );
		if ( null === $module ) {
			return $this->errors->not_found( 'module' );
		}

		$this->deleter->delete_module_lessons( $module_id );
		$this->modules->delete( $module_id );
		$this->touch_course( $module['course_id'], 'module_deleted' );

		return new WP_REST_Response( array( 'deleted' => $module_id ), 200 );
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_lesson( WP_REST_Request $request ) {
		$module_id = (int) $request['module_id'];
		$module    = $this->modules->find( $module_id );
		if ( null === $module ) {
			return $this->errors->not_found( 'module' );
		}

		$title = $this->sanitizer->text( (string) ( $request['title'] ?? '' ) );
		if ( '' === $title ) {
			$title = __( 'Untitled lesson', 'gather-grove-courses' );
		}

		$lesson_id = $this->lessons->create( $module['course_id'], $module_id, $title );
		if ( $lesson_id <= 0 ) {
			return $this->errors->server_error();
		}

		$this->touch_course( $module['course_id'], 'lesson_created' );

		return new WP_REST_Response(
			array(
				'id'           => $lesson_id,
				'title'        => $title,
				'content_type' => 'text',
				'is_preview'   => 0,
				'content'      => null,
			),
			201
		);
	}

	/**
	 * Update a lesson — title, content type + content, preview/handshake flags.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_lesson( WP_REST_Request $request ) {
		$lesson_id = (int) $request['lesson_id'];
		$lesson    = $this->lessons->find_any_status( $lesson_id );
		if ( null === $lesson ) {
			return $this->errors->not_found( 'lesson' );
		}

		$fields = array();

		if ( null !== $request['title'] ) {
			$fields['title'] = $this->sanitizer->text( (string) $request['title'] );
		}

		// Content saves store sanitized v2 blocks. `content_type` is no longer an
		// authored field — it's DERIVED from the saved blocks (first media block's
		// type: video / audio / image_gallery / file, else 'text') and persisted
		// to the column so widgets and the player nav keep their icons/labels.
		// A `content_type` request param survives only as the v1 hint: it selects
		// the primary piece when `content` is a v1-shaped payload (old clients);
		// v2 blocks payloads ignore it.
		$sanitized_content = null;
		if ( null !== $request['content'] || null !== $request['content_type'] ) {
			$v1_hint = null !== $request['content_type']
				? $this->content_type( (string) $request['content_type'] )
				: (string) $lesson['content_type'];

			$raw                    = is_array( $request['content'] ) ? $request['content'] : array();
			$sanitized_content      = $this->content->sanitize( $v1_hint, $raw );
			$fields['content_json'] = (string) wp_json_encode( $sanitized_content );
			$fields['content_type'] = $this->content->derive_content_type( $sanitized_content );
		}

		if ( null !== $request['is_preview'] ) {
			$fields['is_preview'] = (bool) $request['is_preview'] ? 1 : 0;
		}
		// Live-class handshake (courses-spec §3.2): whether this lesson is taught
		// live (completes via attendance) and who may watch its Session recording.
		if ( null !== $request['live_session_required'] ) {
			$fields['live_session_required'] = (bool) $request['live_session_required'] ? 1 : 0;
		}
		if ( null !== $request['recording_policy'] ) {
			$fields['recording_policy'] = $this->recording_policy( (string) $request['recording_policy'] );
		}
		// Estimated duration (minutes) — the "~N min" badge in the player nav.
		// Empty clears it (null = no estimate); otherwise a non-negative integer.
		// `has_param` lets an explicit clear through LessonRepository::update.
		if ( $request->has_param( 'estimated_duration_min' ) ) {
			$fields['estimated_duration_min'] = $this->resolve_duration_min( $request['estimated_duration_min'] );
		}
		if ( null !== $request['status'] ) {
			$fields['status'] = $this->lesson_status( (string) $request['status'] );
		}
		// Drip step / cohort position (ADR 0009 §3): the week N the gate releases
		// this lesson at. Empty clears it (no drip step); otherwise a non-negative
		// integer. `array_key_exists` lets an explicit clear through to null.
		if ( $request->has_param( 'cohort_position' ) ) {
			$fields['cohort_position'] = $this->resolve_cohort_position( $request['cohort_position'] );
		}

		if ( array() === $fields ) {
			return $this->errors->bad_request( 'no_fields', __( 'Nothing to update.', 'gather-grove-courses' ) );
		}

		$this->lessons->update( $lesson_id, $fields );
		$this->touch_course( $lesson['course_id'], 'lesson_updated' );

		$response = array(
			'id'    => $lesson_id,
			'saved' => true,
		);
		// When content saved, echo back what was stored: the sanitized v2 blocks
		// (the builder's local state and any Markdown block's server-rendered
		// html) and the derived content_type.
		if ( null !== $sanitized_content ) {
			$response['content']      = $sanitized_content;
			$response['content_type'] = $fields['content_type'];
		}

		return new WP_REST_Response( $response, 200 );
	}

	/**
	 * Persist the caller's "Authoring format" preference — the format NEW text
	 * blocks default to in the builder (per-author user meta, default html).
	 * Capability- and nonce-gated like every other builder write.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_authoring_format( WP_REST_Request $request ) {
		$format = 'md' === (string) $request['format'] ? 'md' : 'html';

		update_user_meta( get_current_user_id(), 'gg_courses_authoring_format', $format );

		return new WP_REST_Response( array( 'format' => $format ), 200 );
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_lesson( WP_REST_Request $request ) {
		$lesson_id = (int) $request['lesson_id'];
		$lesson    = $this->lessons->find_any_status( $lesson_id );
		if ( null === $lesson ) {
			return $this->errors->not_found( 'lesson' );
		}

		$this->deleter->delete_lesson( $lesson_id );
		$this->touch_course( $lesson['course_id'], 'lesson_deleted' );

		return new WP_REST_Response( array( 'deleted' => $lesson_id ), 200 );
	}

	/**
	 * Persist drag-reorder: `modules` is the ordered module-id list; `lessons` is a
	 * map of module_id => ordered lesson-id list (supports moving lessons between
	 * modules).
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function reorder( WP_REST_Request $request ) {
		$course_id = (int) $request['course_id'];
		if ( ! $this->is_course( $course_id ) ) {
			return $this->errors->not_found( 'course' );
		}

		$module_ids = is_array( $request['modules'] ) ? array_map( 'absint', $request['modules'] ) : array();
		if ( array() !== $module_ids ) {
			$this->modules->reorder( $course_id, $module_ids );
		}

		// ⚠ Both ends scoped to THIS course. `reorder()` rewrites each
		// lesson's `module_id` with no check that either the module or the
		// lesson belongs here, and `course_outline()` filters by `course_id`
		// and groups by `module_id` — so a payload naming a module or a lesson
		// from another course silently made those lessons vanish from both
		// courses' outlines, with a 200 and no error. Not a privilege boundary
		// (the route is already `gg_manage_courses` + nonce), but a malformed
		// drag payload should not be able to strand a studio's lessons.
		$lessons_map = is_array( $request['lessons'] ) ? $request['lessons'] : array();
		foreach ( $lessons_map as $module_id => $lesson_ids ) {
			if ( ! is_array( $lesson_ids ) ) {
				continue;
			}

			$module = $this->modules->find( (int) $module_id );
			if ( null === $module || (int) $module['course_id'] !== $course_id ) {
				continue;
			}

			$this->lessons->reorder( (int) $module_id, $this->lessons_in_course( $lesson_ids, $course_id ) );
		}

		$this->touch_course( $course_id, 'reordered' );

		return new WP_REST_Response( array( 'reordered' => true ), 200 );
	}

	/**
	 * The subset of a submitted lesson-id list that genuinely belongs to this
	 * course, in the order given.
	 *
	 * @param array<int|string, mixed> $lesson_ids Raw request values.
	 *
	 * @return list<int>
	 */
	private function lessons_in_course( array $lesson_ids, int $course_id ): array {
		$kept = array();

		foreach ( $lesson_ids as $raw ) {
			$lesson_id = absint( $raw );
			if ( $lesson_id <= 0 ) {
				continue;
			}

			$lesson = $this->lessons->find_any_status( $lesson_id );
			if ( null !== $lesson && (int) $lesson['course_id'] === $course_id ) {
				$kept[] = $lesson_id;
			}
		}

		return $kept;
	}

	/**
	 * Decode a lesson's stored content_json for the editor, ALWAYS as v2:
	 * stored v1 rows are migrated in memory through the shared helper (rows
	 * only rewrite on their next save). Null for no/malformed content.
	 *
	 * @return array<string, mixed>|null
	 */
	private function editor_content( string $content_type, ?string $content_json ): ?array {
		if ( null === $content_json ) {
			return null;
		}

		$decoded = $this->sanitizer->json( $content_json );
		if ( null === $decoded ) {
			return null;
		}

		return $this->migration->to_v2( $content_type, $decoded );
	}

	/**
	 * Is this id a real Course (gg_course post)?
	 */
	private function is_course( int $course_id ): bool {
		return $course_id > 0 && CoursePostType::POST_TYPE === get_post_type( $course_id );
	}

	/**
	 * Fire the course-updated domain hook so caches invalidate (§5.1, §8.3).
	 */
	private function touch_course( int $course_id, string $change ): void {
		/**
		 * A course's structure or content changed (courses-spec §5.1).
		 *
		 * @param int           $course_id      The course (gg_course post ID).
		 * @param array<string> $changed_fields What changed (builder change kind).
		 */
		do_action( 'gather_grove/courses/course_updated', $course_id, array( $change ) );
	}

	/**
	 * Resolve a module "unlocks after" prerequisite to a trusted id or null.
	 * Returns null (clear the prerequisite) for an empty value, a self-reference,
	 * or a module that isn't another module in the *same* course — the client can
	 * never set a cross-course or self edge.
	 *
	 * @param mixed                                                                   $value  Raw request value.
	 * @param array{id:int, course_id:int, title:string, position:int, status:string} $module The module being updated.
	 */
	private function resolve_module_prereq( $value, array $module ): ?int {
		$prereq_id = (int) $value;
		if ( $prereq_id <= 0 || $prereq_id === $module['id'] ) {
			return null;
		}

		$candidate = $this->modules->find( $prereq_id );
		if ( null === $candidate || $candidate['course_id'] !== $module['course_id'] ) {
			return null;
		}

		// 🚨 **A cycle deadlocks the course for everyone.** A self-reference
		// was already rejected above, but nothing stopped the two-step version:
		// set Module B to unlock after A, then, tidying up, set A to unlock
		// after B. `LessonGate::module_complete()` does not recurse, so there
		// is no hang — it simply reports both modules incomplete forever, and
		// every lesson in both is `prereq`-locked for every member with the
		// message "unlocks once you complete the earlier module". Neither can
		// be opened to complete. The only exits are `gg_manage_courses`, which
		// bypasses the gate, or an admin marking lessons done by hand. Nothing
		// in the builder warned.
		if ( $this->creates_prerequisite_cycle( (int) $module['id'], $prereq_id, (int) $module['course_id'] ) ) {
			return null;
		}

		return $prereq_id;
	}

	/**
	 * Would making `$prereq_id` the prerequisite of `$module_id` close a loop?
	 *
	 * Walks the existing chain up from the proposed prerequisite; if the module
	 * being edited is reachable, the new edge closes a cycle. The walk is
	 * bounded by a seen-set, so a cycle already stored (from before this guard
	 * existed) terminates rather than spinning.
	 */
	private function creates_prerequisite_cycle( int $module_id, int $prereq_id, int $course_id ): bool {
		$map  = $this->modules->prerequisite_map( $course_id );
		$seen = array();

		$current = $prereq_id;
		while ( $current > 0 && ! isset( $seen[ $current ] ) ) {
			if ( $current === $module_id ) {
				return true;
			}

			$seen[ $current ] = true;
			$current          = (int) ( $map[ $current ] ?? 0 );
		}

		return false;
	}

	/**
	 * Resolve a lesson drip step (cohort position). An empty value clears it
	 * (null = no drip step); otherwise a non-negative integer (week 0 is valid and
	 * distinct from "unset"). Negative input clears.
	 *
	 * @param mixed $value Raw request value.
	 */
	private function resolve_cohort_position( $value ): ?int {
		if ( null === $value || '' === $value ) {
			return null;
		}

		$position = (int) $value;

		return $position >= 0 ? $position : null;
	}

	/**
	 * Resolve an estimated lesson duration (minutes). An empty value clears it
	 * (null = no estimate, so the player shows no "~N min" badge); otherwise a
	 * non-negative integer. Negative input clears.
	 *
	 * @param mixed $value Raw request value.
	 */
	private function resolve_duration_min( $value ): ?int {
		if ( null === $value || '' === $value ) {
			return null;
		}

		$minutes = (int) $value;

		return $minutes >= 0 ? $minutes : null;
	}

	/**
	 * Validate a lesson content type against the supported set.
	 */
	private function content_type( string $value ): string {
		$allowed = array( 'text', 'video', 'audio', 'image_gallery', 'file' );
		return in_array( $value, $allowed, true ) ? $value : 'text';
	}

	/**
	 * Validate a recording policy against the handshake vocabulary (courses-spec
	 * §3.2 / {@see \GatherGrove\Courses\Bridge\RecordingResolver}): who may watch
	 * a live lesson's Session recording. Unknown values fall back to the schema
	 * default (`always_show`).
	 */
	private function recording_policy( string $value ): string {
		$allowed = array( 'always_show', 'requires_attendance', 'cohort_only' );
		return in_array( $value, $allowed, true ) ? $value : 'always_show';
	}

	/**
	 * Validate a lesson status (published / draft).
	 */
	private function lesson_status( string $value ): string {
		return 'draft' === $value ? 'draft' : 'published';
	}

	/**
	 * Validate a module status (published / draft).
	 */
	private function module_status( string $value ): string {
		return 'draft' === $value ? 'draft' : 'published';
	}
}
