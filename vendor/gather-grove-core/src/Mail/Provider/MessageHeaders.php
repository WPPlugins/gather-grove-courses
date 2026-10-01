<?php
/**
 * The message headers a provider payload has to carry.
 *
 * @package GatherGrove\Core\Mail\Provider
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Mail\Provider;

defined( 'ABSPATH' ) || exit;

/**
 * Turns `Send\Mailer`'s `Name: value` header lines into name → value pairs.
 *
 * ## 🚨 Why every provider maps these, not just `WpMailTransport`
 *
 * `Mailer` sets `List-Unsubscribe` and `List-Unsubscribe-Post` on every
 * marketing send — the RFC 8058 one-click pair Gmail and Yahoo require of a
 * bulk sender. `wp_mail()` forwards arbitrary headers, so the built-in rail
 * always carried them; the provider payloads were built from `to`, `subject`
 * and `body` alone and silently dropped the lot. Every real broadcast — the
 * ones on a provider rail, which is every studio past the built-in cap —
 * went out without the headers the compliance footer exists to pair with.
 *
 * ⚠ `Content-Type` is left out on purpose. Each provider declares the body
 * as HTML through its own field (`HtmlBody`, `Body.Html`, `htmlContent`), and
 * a caller-supplied content type would either be ignored or contradict it.
 *
 * @since 0.64.0 (Pulse 0.14.0)
 */
final class MessageHeaders {

	/**
	 * @param array<string, mixed> $message The message handed to `Provider::send()`.
	 * @return array<string, string> Header name → value, in the order given.
	 */
	public static function pairs( array $message ): array {
		$out = array();

		foreach ( (array) ( $message['headers'] ?? array() ) as $line ) {
			if ( ! is_string( $line ) || false === strpos( $line, ':' ) ) {
				continue;
			}

			[ $name, $value ] = explode( ':', $line, 2 );

			$name  = trim( $name );
			$value = trim( $value );

			if ( '' === $name || '' === $value || self::is_reserved( $name ) ) {
				continue;
			}

			$out[ $name ] = $value;
		}

		return $out;
	}

	/**
	 * Headers a provider sets ITSELF, from its own payload fields.
	 *
	 * 🚨 **Forwarding one of these as a custom header does not duplicate it —
	 * it breaks the send.** Postmark builds `From`, `To` and `Subject` from
	 * top-level payload keys and refuses them in the `Headers` array; the call
	 * fails with a 422 that names the header, and the studio sees only "the
	 * test was not sent".
	 *
	 * ⚠ That is not hypothetical. Adding a `From:` line to the mailer's headers
	 * — correct and necessary for the `wp_mail` rail, which has no other way to
	 * be told — silently took the provider rail down with it, and every send on
	 * a live site failed until it was found. The rails need different things
	 * from the same array, so the array has to say which is which.
	 */
	private static function is_reserved( string $name ): bool {
		return in_array(
			strtolower( $name ),
			array( 'content-type', 'from', 'to', 'cc', 'bcc', 'subject' ),
			true
		);
	}

	/**
	 * The same pairs in the `[{Name, Value}, …]` list shape Postmark and SES take.
	 *
	 * @param array<string, mixed> $message
	 * @return array<int, array{Name:string, Value:string}>
	 */
	public static function name_value_list( array $message ): array {
		$out = array();

		foreach ( self::pairs( $message ) as $name => $value ) {
			$out[] = array(
				'Name'  => $name,
				'Value' => $value,
			);
		}

		return $out;
	}
}
