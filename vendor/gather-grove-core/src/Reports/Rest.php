<?php
/**
 * The hub's REST routes under `gather-grove/core/v1`.
 *
 * @package GatherGrove\Core\Reports
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Reports;

use GatherGrove\Core\REST\Auth;
use GatherGrove\Core\REST\Errors;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Reports-hub spec §4.7.
 *
 * | Route                     | Returns                                                      |
 * |---------------------------|--------------------------------------------------------------|
 * | GET /reports/groups       | the groups this viewer can see, with their sections          |
 * | GET /reports/sections/ID  | { query, data, html, generated_at, cached } for one section  |
 *
 * Both need `gg_view_reports`; a section route also needs the section's own
 * capability. An unknown or hidden section is a 404. Every argument is checked
 * against what the section declares, and a bad one is a 400 rather than a
 * silently different answer. Responses are `Cache-Control: private, no-store`.
 *
 * `html` is the section body from {@see Renderer}, so the hub script inserts
 * server-built, escaped markup and never re-implements a number format.
 */
final class Rest {

	/** Core's namespace (the mail webhook already uses it). */
	public const NAMESPACE = 'gather-grove/core/v1';

	/** Section ids in a route: `<module>.<slug>`. */
	public const ID_REGEX = '[a-z][a-z0-9-]*\.[a-z0-9][a-z0-9-]*';

	/**
	 * Whether hooks were registered this request.
	 *
	 * @var bool
	 */
	private static bool $hooked = false;

	private function __construct() {
	}

	/**
	 * Register the routes on `rest_api_init`. Idempotent.
	 */
	public static function register_hooks(): void {
		if ( self::$hooked ) {
			return;
		}
		self::$hooked = true;

		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
	}

	/**
	 * Register both routes.
	 */
	public static function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/reports/groups',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'get_groups' ),
				'permission_callback' => array( self::class, 'can_view_hub' ),
				'args'                => array(
					'module' => array(
						'type'    => 'string',
						'pattern' => '^[a-z][a-z0-9-]*$',
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/reports/sections/(?P<id>' . self::ID_REGEX . ')',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'get_section' ),
				'permission_callback' => array( self::class, 'can_view_section' ),
				'args'                => array(
					'range'    => array(
						'type' => 'string',
						'enum' => DateRange::PRESETS,
					),
					'from'     => array(
						'type'    => 'string',
						'pattern' => '^\d{4}-\d{2}-\d{2}$',
					),
					'to'       => array(
						'type'    => 'string',
						'pattern' => '^\d{4}-\d{2}-\d{2}$',
					),
					'location' => array( 'type' => array( 'integer', 'string' ) ),
					'filters'  => array( 'type' => 'object' ),
					'page'     => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'per_page' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => Query::MAX_PER_PAGE,
					),
					'sort'     => array( 'type' => 'string' ),
					'order'    => array(
						'type' => 'string',
						'enum' => array( 'asc', 'desc' ),
					),
					'hub_page' => array(
						'type'    => 'string',
						'pattern' => '^[a-z0-9_-]{1,64}$',
					),
				),
			)
		);
	}

	/**
	 * `permission_callback` for the groups route: the hub's capability.
	 *
	 * @return true|WP_Error
	 */
	public static function can_view_hub() {
		return Auth::for( 'gg_core' )->require_capability( Capability::NAME );
	}

	/**
	 * `permission_callback` for a section: the hub's capability, then the
	 * section's own (stricter) one. A section that does not exist passes here
	 * and is a 404 in the callback, so an unknown id reads the same to
	 * everyone who may open the hub.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return true|WP_Error
	 */
	public static function can_view_section( $request ) {
		$hub = self::can_view_hub();
		if ( true !== $hub ) {
			return $hub;
		}

		$section = Sections::current()->get( (string) $request->get_param( 'id' ) );
		if ( null !== $section && ! current_user_can( (string) $section['capability'] ) ) {
			return Errors::for( 'gg_core' )->forbidden();
		}

		return true;
	}

	/**
	 * GET /reports/groups.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public static function get_groups( $request ): WP_REST_Response {
		$module  = (string) ( $request->get_param( 'module' ) ?? '' );
		$visible = Sections::current()->visible( $module );

		$groups = array();
		foreach ( Sections::by_group( $visible ) as $group => $sections ) {
			$list = array();
			foreach ( $sections as $section ) {
				$list[] = array(
					'id'    => $section['id'],
					'title' => Sections::text( $section['title'] ),
					'kind'  => $section['kind'],
				);
			}
			$groups[] = array(
				'id'       => $group,
				'label'    => Groups::label( $group ),
				'question' => Groups::question( $group ),
				'sections' => $list,
			);
		}

		return self::response( array( 'groups' => $groups ) );
	}

	/**
	 * GET /reports/sections/{id}.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_section( $request ) {
		$errors   = Errors::for( 'gg_core' );
		$sections = Sections::current();
		$section  = $sections->get( (string) $request->get_param( 'id' ) );

		if ( null === $section || ! Sections::can_view( $section ) ) {
			return $errors->not_found( __( 'report section', 'gather-grove-core' ) );
		}

		$location = self::location( $request->get_param( 'location' ) );
		if ( false === $location ) {
			return $errors->bad_request( 'invalid_param', __( 'Unknown location.', 'gather-grove-core' ), array( 'params' => array( 'location' ) ) );
		}

		$params = array(
			'range'    => $request->get_param( 'range' ),
			'from'     => $request->get_param( 'from' ),
			'to'       => $request->get_param( 'to' ),
			'filters'  => $request->get_param( 'filters' ),
			'page'     => $request->get_param( 'page' ),
			'per_page' => $request->get_param( 'per_page' ),
			'sort'     => $request->get_param( 'sort' ),
			'order'    => $request->get_param( 'order' ),
		);
		$params = array_filter( $params, static fn ( $value ): bool => null !== $value );

		[ $query, $problems ] = Query::build( $params, $section, $location );
		if ( array() !== $problems ) {
			return $errors->bad_request(
				'invalid_param',
				/* translators: %s: comma-separated parameter names. */
				sprintf( __( 'Invalid parameter(s): %s', 'gather-grove-core' ), implode( ', ', $problems ) ),
				array( 'params' => $problems )
			);
		}

		$run  = Runner::run( $section, $query );
		$page = (string) ( $request->get_param( 'hub_page' ) ?? '' );
		$page = '' !== $page ? sanitize_key( $page ) : Hub::page_slug();
		$args = $query->range_args();
		$ctx  = array(
			'page'     => $page,
			'url'      => static fn ( array $extra = array() ): string => Hub::page_url( $page, $args + $extra ),
			'focus'    => false,
			'location' => $location,
			'sections' => $sections,
		);

		return self::response(
			array(
				'query'        => $query->to_array(),
				'data'         => $run['data'],
				'state'        => $run['state'],
				'html'         => wp_kses( Renderer::body( $section, $query, $run, $ctx ), Renderer::allowed_html() ),
				'generated_at' => gmdate( 'c', $run['generated_at'] ),
				'cached'       => $run['cached'],
			)
		);
	}

	/**
	 * A REST response that no cache keeps.
	 *
	 * @param array<string, mixed> $data The body.
	 */
	private static function response( array $data ): WP_REST_Response {
		$response = new WP_REST_Response( $data, 200 );
		$response->header( 'Cache-Control', 'private, no-store' );

		return $response;
	}

	/**
	 * The request's location: null for all, an id, or false when unknown.
	 * Absent means the viewer's saved context.
	 *
	 * @param mixed $raw The `location` param.
	 * @return int|null|false
	 */
	private static function location( $raw ) {
		if ( null === $raw || '' === $raw ) {
			return LocationContext::current();
		}
		if ( 'all' === $raw || 0 === $raw || '0' === $raw ) {
			return null;
		}

		$locations = LocationContext::locations();
		if ( is_numeric( $raw ) && isset( $locations[ (int) $raw ] ) && LocationContext::switcher_visible( $locations ) ) {
			return (int) $raw;
		}

		return false;
	}
}
