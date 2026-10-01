<?php
/**
 * REST: LearnDash migration dry-run + commit.
 *
 * @package GatherGrove\Courses\REST
 */

declare(strict_types=1);

namespace GatherGrove\Courses\REST;

use GatherGrove\Core\REST\Auth;
use GatherGrove\Core\REST\Errors;
use GatherGrove\Courses\Import\LearnDash\ImportJobs;
use GatherGrove\Courses\Import\LearnDash\ImportRun;
use GatherGrove\Courses\Import\LearnDash\Scanner;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * The import slice of the Courses REST surface (courses-spec §5.4, §7), under
 * `gather-grove/courses/v1`:
 *
 *   GET  /import/learndash/dry-run        — scan LearnDash, return the preview (read-only).
 *   POST /import/learndash                — start a migration: enqueue per-course jobs.
 *   GET  /import/learndash/status/{run}   — poll a running migration's progress.
 *
 * The dry-run is the "dry-run first, no data hostage" promise (courses-spec §7.4).
 * The commit enqueues one Action Scheduler job per course (courses-spec §8.4) and
 * returns immediately with a run id the client polls. Every route requires
 * `gg_manage_courses` (courses-spec §9); writes also require a nonce.
 */
final class ImportController {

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
		private readonly Scanner $scanner,
		private readonly ImportRun $runs,
		private readonly ImportJobs $jobs
	) {
		$this->auth   = Auth::for( 'gg_courses' );
		$this->errors = Errors::for( 'gg_courses' );
	}

	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/import/learndash/dry-run',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'dry_run' ),
				'permission_callback' => fn () => $this->auth->require_capability( 'gg_manage_courses' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/import/learndash',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'commit' ),
				'permission_callback' => fn () => $this->auth->require_capability_and_nonce( 'gg_manage_courses' ),
				'args'                => array(
					'course_ids'       => array(
						'required'          => true,
						'type'              => 'array',
						'items'             => array( 'type' => 'integer' ),
						'sanitize_callback' => static function ( $value ): array {
							if ( ! is_array( $value ) ) {
								return array();
							}
							return array_values( array_unique( array_filter( array_map( 'absint', $value ) ) ) );
						},
					),
					'skip_imported'    => array(
						'required'          => false,
						'type'              => 'boolean',
						'default'           => true,
						'sanitize_callback' => 'rest_sanitize_boolean',
					),
					'with_people'      => array(
						'required'          => false,
						'type'              => 'boolean',
						'default'           => false,
						'sanitize_callback' => 'rest_sanitize_boolean',
					),
					'cohort_group_ids' => array(
						'required'          => false,
						'type'              => 'array',
						'items'             => array( 'type' => 'integer' ),
						'default'           => array(),
						'sanitize_callback' => static function ( $value ): array {
							if ( ! is_array( $value ) ) {
								return array();
							}
							return array_values( array_unique( array_filter( array_map( 'absint', $value ) ) ) );
						},
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/import/learndash/status/(?P<run_id>[A-Za-z0-9\-]+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'status' ),
				'permission_callback' => fn () => $this->auth->require_capability( 'gg_manage_courses' ),
				'args'                => array(
					'run_id' => array(
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}

	/**
	 * GET /import/learndash/dry-run — the read-only migration preview. Returns a
	 * clean `detected:false` payload (200) when LearnDash is absent.
	 *
	 * @param WP_REST_Request $request The REST request (unused; the scan takes no input).
	 */
	public function dry_run( WP_REST_Request $request ): WP_REST_Response {
		unset( $request );

		return new WP_REST_Response( $this->scanner->scan()->to_array(), 200 );
	}

	/**
	 * POST /import/learndash — start a migration. Enqueues one async job per
	 * course and returns 202 with a run id to poll.
	 *
	 * @param WP_REST_Request $request The REST request.
	 * @return WP_REST_Response|\WP_Error
	 */
	public function commit( WP_REST_Request $request ) {
		/** @var list<int> $course_ids */
		$course_ids = (array) $request['course_ids'];
		if ( array() === $course_ids ) {
			return $this->errors->bad_request(
				'no_courses',
				__( 'Select at least one course to migrate.', 'gather-grove-courses' )
			);
		}

		$skip_imported = (bool) ( $request['skip_imported'] ?? true );
		$options       = array(
			'with_people'      => (bool) ( $request['with_people'] ?? false ),
			'cohort_group_ids' => array_values( array_map( 'intval', (array) ( $request['cohort_group_ids'] ?? array() ) ) ),
		);
		$run_id        = wp_generate_uuid4();

		$this->runs->create( $run_id, $course_ids );
		$this->jobs->enqueue_run( $run_id, $course_ids, $skip_imported, $options );

		return new WP_REST_Response(
			array(
				'run_id'     => $run_id,
				'total'      => count( $course_ids ),
				'status_url' => rest_url( self::NAMESPACE . '/import/learndash/status/' . $run_id ),
			),
			202
		);
	}

	/**
	 * GET /import/learndash/status/{run_id} — a migration's progress.
	 *
	 * @param WP_REST_Request $request The REST request.
	 * @return WP_REST_Response|\WP_Error
	 */
	public function status( WP_REST_Request $request ) {
		$status = $this->runs->status( (string) $request['run_id'] );
		if ( null === $status ) {
			return $this->errors->not_found( 'import run' );
		}

		return new WP_REST_Response( $status, 200 );
	}
}
