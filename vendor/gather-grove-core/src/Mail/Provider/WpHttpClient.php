<?php
/**
 * The real HTTP client.
 *
 * @package GatherGrove\Core\Mail\Provider
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Mail\Provider;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress's HTTP API, with the settings a provider call needs.
 *
 * ⚠ `wp_remote_request`, **not** `wp_safe_remote_request`. The safe variant
 * refuses private and loopback addresses, which is exactly right for the
 * operator-supplied webhook URL in `WebhookAction` — and exactly wrong here,
 * where the host is a constant this plugin ships. The distinction is who chose
 * the URL: there, a person; here, us.
 *
 * @since 0.64.0 (Pulse 0.10.0)
 */
final class WpHttpClient implements ProviderClient {

	/**
	 * Long enough for a provider's domain-registration call, short enough that
	 * an unreachable provider does not hold an admin request open.
	 */
	public const TIMEOUT_SECONDS = 15;

	/**
	 * @param array<string, mixed>  $body
	 * @param array<string, string> $headers
	 * @return array{status:int, body:array<string, mixed>, error:string}
	 */
	public function request( string $method, string $url, array $body = array(), array $headers = array() ): array {
		$args = array(
			'method'  => strtoupper( $method ),
			'timeout' => self::TIMEOUT_SECONDS,
			'headers' => array_merge(
				array(
					'Accept'       => 'application/json',
					'Content-Type' => 'application/json',
				),
				$headers
			),
		);

		if ( 'GET' !== strtoupper( $method ) && $body ) {
			$args['body'] = (string) wp_json_encode( $body );
		}

		$response = wp_remote_request( $url, $args );

		if ( is_wp_error( $response ) ) {
			return array(
				'status' => 0,
				'body'   => array(),
				'error'  => $response->get_error_message(),
			);
		}

		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		return array(
			'status' => (int) wp_remote_retrieve_response_code( $response ),
			'body'   => is_array( $decoded ) ? $decoded : array(),
			'error'  => '',
		);
	}
}
