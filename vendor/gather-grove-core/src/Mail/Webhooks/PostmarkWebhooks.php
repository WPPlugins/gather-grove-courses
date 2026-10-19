<?php
/**
 * Registers core's webhook on every Postmark stream the site sends on.
 *
 * @package GatherGrove\Core\Mail\Webhooks
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Mail\Webhooks;

use GatherGrove\Core\Mail\Provider\ProviderClient;

defined( 'ABSPATH' ) || exit;

/**
 * Checks and repairs the webhooks, so nobody adds one by hand.
 *
 * ## 🚨 The miss this exists to make impossible
 *
 * Postmark webhooks are set **per message stream**. On 2026-09-23 the studio
 * added one to the Broadcasts stream and not to the Transactional one, and
 * nothing reported events for tests, reminders or receipts until somebody
 * went looking. `ensure()` covers every stream it is given, and `status()`
 * lets the card show a missing one (ADR 0017 spec §5.4).
 *
 * ## The rules
 *
 * - **Server token.** Webhooks belong to a Postmark *server*, so the server
 *   half of the stored `server:account` key is the one used.
 * - **"Ours" means core's receiver path**, matched on scheme, host and path
 *   with the query (the token) ignored. That is how a stale token is found
 *   and re-pointed instead of a second webhook being added beside it.
 * - **After a move**, the caller passes the receiver's address on the OLD
 *   site as `$previous` (since 0.85.0). A webhook still pointing there is
 *   ours too and is re-pointed, so the old host stops receiving the site's
 *   bounces and Postmark is not left calling two addresses.
 * - **Idempotent, and never destructive.** An existing webhook of ours is
 *   updated in place; a missing one is created; **anything else on the server
 *   is left alone and nothing is ever deleted.** Pulse's own webhook, or one
 *   the studio added for another tool, keeps working.
 * - All six triggers, on every stream. Opens and clicks on the transactional
 *   stream never fire (tracking is marketing-only), so enabling them there
 *   costs nothing and saves a special case.
 *
 * @since 0.64.0
 */
final class PostmarkWebhooks {

	private const API = 'https://api.postmarkapp.com';

	public const STATE_OK      = 'ok';
	public const STATE_MISSING = 'missing';
	public const STATE_STALE   = 'stale';
	public const STATE_CREATED = 'created';
	public const STATE_UPDATED = 'updated';
	public const STATE_FAILED  = 'failed';

	public function __construct( private readonly ProviderClient $client ) {}

	/**
	 * The triggers core needs, in Postmark's shape.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function triggers(): array {
		return array(
			'Open'               => array(
				'Enabled'           => true,
				'PostFirstOpenOnly' => false,
			),
			'Click'              => array( 'Enabled' => true ),
			'Delivery'           => array( 'Enabled' => true ),
			'Bounce'             => array(
				'Enabled'        => true,
				'IncludeContent' => false,
			),
			'SpamComplaint'      => array(
				'Enabled'        => true,
				'IncludeContent' => false,
			),
			'SubscriptionChange' => array( 'Enabled' => true ),
		);
	}

	/**
	 * Where each stream stands, without changing anything.
	 *
	 * @param array<int, string> $streams  e.g. `array( 'outbound', 'broadcast' )`.
	 * @param array<int, string> $previous Receiver addresses on an old site (after a move).
	 * @return array<string, array{state:string, id:int, message:string}> Keyed by stream.
	 */
	public function status( string $api_key, string $url, array $streams, array $previous = array() ): array {
		$out = array();

		foreach ( $streams as $stream ) {
			$out[ $stream ] = $this->stream_status( $api_key, $url, $stream, $previous );
		}

		return $out;
	}

	/**
	 * Creates or re-points core's webhook on every stream given.
	 *
	 * @param array<int, string> $streams
	 * @param array<int, string> $previous Receiver addresses on an old site (after a move).
	 * @return array<string, array{state:string, id:int, message:string}> Keyed by stream.
	 */
	public function ensure( string $api_key, string $url, array $streams, array $previous = array() ): array {
		$out = array();

		foreach ( $streams as $stream ) {
			$status = $this->stream_status( $api_key, $url, $stream, $previous );

			switch ( $status['state'] ) {
				case self::STATE_MISSING:
					$out[ $stream ] = $this->write(
						'POST',
						'/webhooks',
						$api_key,
						array(
							'Url'           => $url,
							'MessageStream' => $stream,
							'Triggers'      => self::triggers(),
						),
						self::STATE_CREATED
					);
					break;

				case self::STATE_STALE:
					// ⚠ `MessageStream` cannot be changed on an edit, and is
					// not sent: the webhook found is already on this stream.
					$out[ $stream ] = $this->write(
						'PUT',
						'/webhooks/' . $status['id'],
						$api_key,
						array(
							'Url'      => $url,
							'Triggers' => self::triggers(),
						),
						self::STATE_UPDATED
					);
					break;

				default:
					$out[ $stream ] = $status;
			}
		}

		return $out;
	}

	/**
	 * @param array<int, string> $previous Receiver addresses on an old site.
	 * @return array{state:string, id:int, message:string}
	 */
	private function stream_status( string $api_key, string $url, string $stream, array $previous = array() ): array {
		$response = $this->client->request(
			'GET',
			self::API . '/webhooks?MessageStream=' . rawurlencode( $stream ),
			array(),
			array( 'X-Postmark-Server-Token' => $this->server_token( $api_key ) )
		);

		if ( 200 !== $response['status'] ) {
			return array(
				'state'   => self::STATE_FAILED,
				'id'      => 0,
				'message' => $this->failure_message( $response ),
			);
		}

		$stale = null;
		$moved = null;

		foreach ( (array) ( $response['body']['Webhooks'] ?? array() ) as $hook ) {
			$hook_url = (string) ( $hook['Url'] ?? '' );

			if ( ! self::same_endpoint( $hook_url, $url ) ) {
				foreach ( $previous as $old ) {
					if ( null === $moved && self::same_endpoint( $hook_url, (string) $old ) ) {
						$moved = (int) ( $hook['ID'] ?? 0 );
					}
				}
				continue;
			}

			$id = (int) ( $hook['ID'] ?? 0 );

			if ( $hook_url === $url && self::has_all_triggers( (array) ( $hook['Triggers'] ?? array() ) ) ) {
				return array(
					'state'   => self::STATE_OK,
					'id'      => $id,
					'message' => '',
				);
			}

			$stale = $stale ?? $id;
		}

		if ( null !== $stale ) {
			return array(
				'state'   => self::STATE_STALE,
				'id'      => $stale,
				'message' => __( 'The webhook is there but out of date, for example after the secret in its address was changed.', 'gather-grove-core' ),
			);
		}

		if ( null !== $moved ) {
			return array(
				'state'   => self::STATE_STALE,
				'id'      => $moved,
				'message' => __( 'The webhook still sends to the site’s old address.', 'gather-grove-core' ),
			);
		}

		return array(
			'state'   => self::STATE_MISSING,
			'id'      => 0,
			'message' => __( 'Postmark is not reporting deliveries and bounces on this stream yet.', 'gather-grove-core' ),
		);
	}

	/**
	 * @param array<string, mixed> $body
	 * @return array{state:string, id:int, message:string}
	 */
	private function write( string $method, string $path, string $api_key, array $body, string $success_state ): array {
		$response = $this->client->request(
			$method,
			self::API . $path,
			$body,
			array( 'X-Postmark-Server-Token' => $this->server_token( $api_key ) )
		);

		if ( 200 !== $response['status'] ) {
			return array(
				'state'   => self::STATE_FAILED,
				'id'      => 0,
				'message' => $this->failure_message( $response ),
			);
		}

		return array(
			'state'   => $success_state,
			'id'      => (int) ( $response['body']['ID'] ?? 0 ),
			'message' => '',
		);
	}

	/**
	 * Same scheme, host and path, whatever the query string says.
	 */
	public static function same_endpoint( string $a, string $b ): bool {
		$strip = static function ( string $url ): string {
			$parts = wp_parse_url( $url );

			if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
				return '';
			}

			return strtolower( ( $parts['scheme'] ?? '' ) . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) )
				. rtrim( (string) ( $parts['path'] ?? '' ), '/' );
		};

		$left = $strip( $a );

		return '' !== $left && $left === $strip( $b );
	}

	/**
	 * @param array<string, mixed> $triggers
	 */
	private static function has_all_triggers( array $triggers ): bool {
		foreach ( array_keys( self::triggers() ) as $name ) {
			if ( empty( $triggers[ $name ]['Enabled'] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The server half of a `server-token:account-token` key.
	 */
	private function server_token( string $api_key ): string {
		return trim( explode( ':', trim( $api_key ), 2 )[0] );
	}

	/**
	 * @param array{status:int, body:array<string, mixed>, error:string} $response
	 */
	private function failure_message( array $response ): string {
		if ( '' !== $response['error'] ) {
			return sprintf(
				/* translators: %s: an HTTP error message. */
				__( 'Could not reach Postmark: %s', 'gather-grove-core' ),
				$response['error']
			);
		}

		$detail = (string) ( $response['body']['Message'] ?? '' );

		return '' !== $detail
			? sprintf(
				/* translators: %s: the provider's own error message. */
				__( 'Postmark said: %s', 'gather-grove-core' ),
				$detail
			)
			: sprintf(
				/* translators: %d: an HTTP status code. */
				__( 'Postmark returned HTTP %d.', 'gather-grove-core' ),
				$response['status']
			);
	}
}
