<?php
/**
 * The markup a builder previews while an author edits a widget's settings.
 *
 * @package GatherGrove\Core\Interactive
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Interactive;

use GatherGrove\Core\REST\Errors;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `POST /gather-grove/core/v1/interactive/preview` (spec §7.2, decision 3).
 *
 * Takes `{ widget, config, caption }` exactly as a host would store them,
 * validates the config through {@see Config::sanitize()}, and answers with
 * the renderer's markup: media resolved, no saved-progress context, no
 * completion flag. The caller (the Courses builder, the block editor) has
 * already loaded every widget's script with {@see Assets::enqueue_all()} and
 * mounts the markup with `ggInteractive.mount( el )`.
 *
 * `edit_posts`: anyone who can author content can preview a widget, and the
 * route stores nothing.
 */
final class PreviewRest {

	private const NAMESPACE = 'gather-grove/core/v1';

	private function __construct() {
	}

	public static function register_hooks(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	public static function url(): string {
		return rest_url( self::NAMESPACE . '/interactive/preview' );
	}

	public static function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/interactive/preview',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'preview' ),
				'permission_callback' => static fn (): bool => current_user_can( 'edit_posts' ),
				'args'                => array(
					'widget'  => array(
						'type'     => 'string',
						'required' => true,
					),
					'caption' => array(
						'type'     => 'string',
						'required' => false,
					),
				),
			)
		);
	}

	/**
	 * @return WP_REST_Response|\WP_Error
	 */
	public static function preview( WP_REST_Request $request ) {
		$slug = (string) $request->get_param( 'widget' );
		if ( ! Config::valid_slug( $slug ) ) {
			return Errors::for( 'gg_core_interactive' )->bad_request( 'invalid_widget', __( 'That is not a widget name.', 'gather-grove-core' ) );
		}

		$config = Config::sanitize( $slug, $request->get_param( 'config' ) );
		if ( null === $config ) {
			return Errors::for( 'gg_core_interactive' )->bad_request( 'too_large', __( 'These settings are too large to save.', 'gather-grove-core' ) );
		}

		$html = Renderer::render(
			$slug,
			$config,
			array(
				'caption' => (string) $request->get_param( 'caption' ),
				'notice'  => true,
				'surface' => 'preview',
			)
		);

		$response = new WP_REST_Response( array( 'html' => $html ), 200 );
		$response->header( 'Cache-Control', 'private, no-store' );

		return $response;
	}
}
