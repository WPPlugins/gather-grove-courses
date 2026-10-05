<?php
/**
 * The route a widget reads and saves its progress through.
 *
 * @package GatherGrove\Core\Interactive
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Interactive;

use GatherGrove\Core\REST\Errors;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `GET|PUT /gather-grove/core/v1/widget-state` (spec §6.1).
 *
 * 🚨 **The viewer's own progress and nobody else's.** There is no `user_id`
 * parameter anywhere in this class; the member is always
 * `get_current_user_id()`. And the context must carry the signature the
 * renderer minted for this widget ({@see StateContext}), so a script can't
 * invent keys.
 *
 * Writes are capped per member per minute. The runtime already sends at most
 * one write in flight with the latest state queued behind it, so a member
 * dragging through a deck never comes close; the cap is for scripts.
 */
final class StateRest {

	private const NAMESPACE     = 'gather-grove/core/v1';
	private const ROUTE         = '/widget-state';
	public const WRITES_PER_MIN = 60;

	private function __construct() {
	}

	public static function register_hooks(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	public static function url(): string {
		return rest_url( self::NAMESPACE . self::ROUTE );
	}

	public static function register_routes(): void {
		$common = array(
			'context' => array(
				'type'     => 'string',
				'required' => true,
			),
			'widget'  => array(
				'type'     => 'string',
				'required' => true,
			),
		);

		register_rest_route(
			self::NAMESPACE,
			self::ROUTE,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'read' ),
					'permission_callback' => static fn (): bool => is_user_logged_in(),
					'args'                => $common,
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( __CLASS__, 'write' ),
					'permission_callback' => static fn (): bool => is_user_logged_in(),
					'args'                => $common + array(
						'state' => array(
							'type'     => 'object',
							'required' => true,
						),
					),
				),
			)
		);
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public static function read( WP_REST_Request $request ) {
		$context = self::context( $request );
		if ( null === $context ) {
			return Errors::for( 'gg_core_widget_state' )->forbidden();
		}

		return self::no_store(
			new WP_REST_Response( array( 'state' => StateStore::get( get_current_user_id(), $context ) ), 200 )
		);
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public static function write( WP_REST_Request $request ) {
		$errors  = Errors::for( 'gg_core_widget_state' );
		$context = self::context( $request );
		if ( null === $context ) {
			return $errors->forbidden();
		}

		$user_id = get_current_user_id();
		if ( ! self::within_rate( $user_id ) ) {
			return $errors->too_many_requests();
		}

		$state = $request->get_param( 'state' );
		if ( ! is_array( $state ) ) {
			return $errors->bad_request( 'invalid_state', __( 'Progress must be an object.', 'gather-grove-core' ) );
		}

		if ( ! StateStore::put( $user_id, $context, (string) $request->get_param( 'widget' ), $state ) ) {
			return $errors->bad_request( 'too_large', __( 'That progress is too large to save.', 'gather-grove-core' ) );
		}

		return self::no_store( new WP_REST_Response( array( 'saved' => true ), 200 ) );
	}

	private static function context( WP_REST_Request $request ): ?string {
		return StateContext::verify( (string) $request->get_param( 'context' ), (string) $request->get_param( 'widget' ) );
	}

	private static function within_rate( int $user_id ): bool {
		$key   = 'gg_core_ws_rate_' . $user_id;
		$count = (int) get_transient( $key );
		if ( $count >= self::WRITES_PER_MIN ) {
			return false;
		}
		set_transient( $key, $count + 1, MINUTE_IN_SECONDS );
		return true;
	}

	private static function no_store( WP_REST_Response $response ): WP_REST_Response {
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
	}
}
