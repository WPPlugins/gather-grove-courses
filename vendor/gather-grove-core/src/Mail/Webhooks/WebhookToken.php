<?php
/**
 * The shared secret on core's mail webhook URL.
 *
 * @package GatherGrove\Core\Mail\Webhooks
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Mail\Webhooks;

defined( 'ABSPATH' ) || exit;

/**
 * One per-site secret, carried in the webhook URL's query string.
 *
 * 🚨 **A token, because Postmark does not sign webhooks.** Its own docs
 * recommend basic auth or a secret URL. Pulse's receiver made the same call;
 * this is its token logic, in core's option.
 *
 * ⚠ **Rotating it breaks every registered webhook until they are re-pointed.**
 * That is why `Receiver`'s caller re-runs `PostmarkWebhooks::ensure()` after a
 * rotation (ADR 0017 §5.4: "rotating it re-registers automatically").
 *
 * @since 0.64.0
 */
final class WebhookToken {

	public const OPTION = 'gather_grove_mail_webhook_token';

	private function __construct() {}

	/**
	 * The site's secret, generated on first read.
	 *
	 * ⚠ No special characters: the value sits in a URL, and a `&` in it would
	 * truncate the query string in exactly the confusing way that costs an
	 * afternoon.
	 */
	public static function get(): string {
		$token = (string) get_option( self::OPTION, '' );

		if ( '' === $token ) {
			$token = wp_generate_password( 32, false, false );

			update_option( self::OPTION, $token, false );
		}

		return $token;
	}

	/**
	 * Whether a presented token is this site's.
	 *
	 * 🔑 `hash_equals`, not `===`, and never true for an unset secret. Reading
	 * the option directly rather than through `get()` means a probe cannot be
	 * what creates the secret it is being compared with.
	 */
	public static function matches( string $given ): bool {
		$expected = (string) get_option( self::OPTION, '' );

		return '' !== $expected && '' !== $given && hash_equals( $expected, $given );
	}

	public static function rotate(): string {
		update_option( self::OPTION, '', false );

		return self::get();
	}
}
