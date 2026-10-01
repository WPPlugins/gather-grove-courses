<?php
/**
 * The two routes a browser needs to turn notifications on and off.
 *
 * @package GatherGrove\Core\Pwa\Push
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Pwa\Push;

use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `POST /gather-grove/core/v1/push/subscription` and its `DELETE` twin.
 *
 * 🚨 **A subscription belongs to the viewer and to nobody else.** There is no
 * `user_id` parameter anywhere in this class — the member is always
 * `get_current_user_id()`. Accepting one would turn this into a way to point
 * somebody else's notifications at an endpoint you control, which is the
 * worst thing an endpoint in this tier could become.
 *
 * ⚠ Logged-in only, nonce-checked like every other write in the suite. There
 * is deliberately no public route here: an anonymous device has nobody to
 * notify.
 */
final class Rest {

	private const NAMESPACE = 'gather-grove/core/v1';

	/**
	 * Static payload — never instantiated.
	 */
	private function __construct() {
	}

	public static function register_hooks(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	public static function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/push/subscription',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'subscribe' ),
					'permission_callback' => static fn (): bool => is_user_logged_in(),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( __CLASS__, 'unsubscribe' ),
					'permission_callback' => static fn (): bool => is_user_logged_in(),
				),
			)
		);
	}

	/**
	 * @return WP_REST_Response
	 */
	public static function subscribe( WP_REST_Request $request ) {
		$saved = Subscriptions::save(
			get_current_user_id(),
			(string) $request->get_param( 'endpoint' ),
			(string) $request->get_param( 'p256dh' ),
			(string) $request->get_param( 'auth' )
		);

		// ⚠ 200 either way, with a flag. A refusal here is a malformed
		// subscription, not a permission problem, and a 4xx would have the
		// client retry something that can never work.
		return new WP_REST_Response( array( 'subscribed' => $saved ), 200 );
	}

	/**
	 * @return WP_REST_Response
	 */
	public static function unsubscribe( WP_REST_Request $request ) {
		Subscriptions::forget( get_current_user_id(), (string) $request->get_param( 'endpoint' ) );

		return new WP_REST_Response( array( 'subscribed' => false ), 200 );
	}
}
