<?php
/**
 * REST: what the sending provider tells the site after a send.
 *
 * @package GatherGrove\Core\Mail\Webhooks
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Mail\Webhooks;

use GatherGrove\Core\Support\Logger;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * ```
 *   POST /wp-json/gather-grove/core/v1/mail/webhook/{provider}?token=…
 * ```
 *
 * ## 🚨 A guest route, and treated like one
 *
 * Carried over from Pulse's `REST\WebhooksController`:
 *
 * - **The token is the permission**, checked in `permission_callback` so an
 *   unauthenticated request never reaches any parsing code.
 * - **A wrong token gets 403 and a log line**, never a hint about which part
 *   was wrong. 403, not 401: the caller is a provider with a stale URL, and no
 *   login would fix it.
 * - **The body cannot name a member.** Core announces the provider's message
 *   id and the recipient address; a listener that wants a member looks the
 *   message id up in its own send log.
 *
 * ## 🚨 Always 200 once authenticated (ADR 0017 Decision 4, rule 2)
 *
 * Providers retry anything that is not 2xx, and one delivery now reaches
 * every listener. So a listener that throws is caught and logged, and the
 * others still run. One broken listener must never make Postmark redeliver to
 * the healthy ones, or get the endpoint retried into a rate limit and dropped
 * from the provider's queue.
 *
 * ⚠ **Pulse's own route stays live** (`gather-grove/pulse/v1/webhook/postmark`)
 * until Pulse adopts this one in step 6, and then permanently, as a forwarder
 * (Decision 4, rule 1). Until then a Postmark server can post to both, and each
 * receiver keeps its own records.
 *
 * @since 0.64.0
 */
final class Receiver {

	public const NAMESPACE = 'gather-grove/core/v1';

	/** Providers with a normaliser. SES (SNS) and Brevo join in P2. */
	private const PROVIDERS = array( 'postmark' );

	private function __construct() {}

	public static function register_hooks(): void {
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
	}

	public static function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/mail/webhook/(?P<provider>[a-z]+)',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'receive' ),
				// Signature-authenticated: the provider calls with the site's secret webhook token (WebhookToken::matches()); anything else is 403.
				'permission_callback' => static function ( WP_REST_Request $request ) {
					return self::may_receive( $request );
				},
				'args'                => array(
					'provider' => array(
						'required'          => true,
						'validate_callback' => static fn( $v ): bool => is_string( $v ) && '' !== $v,
						'sanitize_callback' => 'sanitize_key',
					),
					'token'    => array(
						'required'          => true,
						'validate_callback' => static fn( $v ): bool => is_string( $v ) && '' !== $v,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}

	/**
	 * The URL a provider is told to post to, token included.
	 */
	public static function url( string $provider ): string {
		return add_query_arg(
			array( 'token' => WebhookToken::get() ),
			rest_url( self::NAMESPACE . '/mail/webhook/' . $provider )
		);
	}

	/**
	 * @return true|WP_Error
	 */
	public static function may_receive( WP_REST_Request $request ) {
		if ( WebhookToken::matches( (string) $request->get_param( 'token' ) ) ) {
			return true;
		}

		Logger::warning( 'A mail webhook was rejected.', array( 'provider' => (string) $request->get_param( 'provider' ) ) );

		return new WP_Error(
			'gg_mail_webhook_forbidden',
			__( 'Not permitted.', 'gather-grove-core' ),
			array( 'status' => 403 )
		);
	}

	public static function receive( WP_REST_Request $request ): WP_REST_Response {
		$result = self::handle(
			(string) $request->get_param( 'provider' ),
			(array) $request->get_json_params()
		);

		// 🚨 Always 200 — see the class docblock.
		return new WP_REST_Response( $result );
	}

	/**
	 * Normalises one payload and hands each event to every listener.
	 *
	 * 🚨 **Each listener is called on its own, inside its own try/catch.** A
	 * plain `do_action()` stops at the first listener that throws, so the ones
	 * after it would silently miss the event. That is the fan-out failure
	 * ADR 0014 §1a warned about, one layer down.
	 *
	 * @param array<string, mixed>      $body      The decoded payload.
	 * @param array<int, callable>|null $listeners Test seam; defaults to what is hooked on `MailEvent::ACTION`.
	 * @return array{events:int, failed:int}
	 */
	public static function handle( string $provider, array $body, ?array $listeners = null ): array {
		if ( ! in_array( $provider, self::PROVIDERS, true ) ) {
			// ⚠ Not claiming support we do not have: an SES or Brevo payload
			// is a different shape, and a normaliser that silently drops it
			// would read as "no events" rather than "not wired".
			return array(
				'events' => 0,
				'failed' => 0,
			);
		}

		$listeners = $listeners ?? self::listeners();
		$events    = ( new PostmarkEvents() )->normalise( $body );
		$failed    = 0;

		self::note_reports( $events );

		foreach ( $events as $event ) {
			$message_id = (string) $event['provider_message_id'];
			$context    = array(
				'provider' => $provider,
				'stream'   => (string) ( $event['stream'] ?? '' ),
			);

			foreach ( $listeners as $listener ) {
				try {
					$listener( $event, $message_id, $context );
				} catch ( Throwable $e ) {
					++$failed;

					Logger::error(
						'A mail event listener failed.',
						array(
							'provider' => $provider,
							'event'    => (string) $event['event'],
							'error'    => $e->getMessage(),
						)
					);
				}
			}
		}

		return array(
			'events' => count( $events ),
			'failed' => $failed,
		);
	}

	/**
	 * Keeps "last report received" per stream for the card and the health
	 * check. ⚠ Never allowed to fail the request: this is bookkeeping, and
	 * the provider must still get its 200.
	 *
	 * @param array<int, array<string, mixed>> $events
	 */
	private static function note_reports( array $events ): void {
		if ( array() === $events ) {
			return;
		}

		try {
			$connection = new \GatherGrove\Core\Mail\Connection();

			foreach ( $events as $event ) {
				$connection->note_report( (string) ( $event['stream'] ?? '' ), (string) $event['event'], (string) ( $event['occurred_at'] ?? '' ) );
			}
		} catch ( Throwable $e ) {
			Logger::warning( 'Could not note a mail report.', array( 'error' => $e->getMessage() ) );
		}
	}

	/**
	 * The callbacks hooked on `MailEvent::ACTION`, in priority order.
	 *
	 * ⚠ Read from WordPress's own hook table so `add_action()` stays the way
	 * to subscribe. Each is wrapped to take the action's three arguments.
	 *
	 * @return array<int, callable>
	 */
	private static function listeners(): array {
		global $wp_filter;

		$hook = $wp_filter[ MailEvent::ACTION ] ?? null;

		if ( ! is_object( $hook ) || ! isset( $hook->callbacks ) || ! is_array( $hook->callbacks ) ) {
			return array();
		}

		$callbacks = $hook->callbacks;
		ksort( $callbacks );

		$out = array();

		foreach ( $callbacks as $at_priority ) {
			foreach ( (array) $at_priority as $entry ) {
				if ( ! isset( $entry['function'] ) || ! is_callable( $entry['function'] ) ) {
					continue;
				}

				$function      = $entry['function'];
				$accepted_args = max( 0, min( 3, (int) ( $entry['accepted_args'] ?? 1 ) ) );

				$out[] = static function ( ...$args ) use ( $function, $accepted_args ): void {
					$function( ...array_slice( $args, 0, $accepted_args ) );
				};
			}
		}

		return $out;
	}
}
