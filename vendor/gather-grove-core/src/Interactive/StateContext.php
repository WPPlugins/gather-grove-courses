<?php
/**
 * Signed keys for saved widget progress.
 *
 * @package GatherGrove\Core\Interactive
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Interactive;

defined( 'ABSPATH' ) || exit;

/**
 * Spec §6.1. A context names *where* a widget's progress lives —
 * `lesson:412:b7f2` (a lesson block) or `post:88:sat-1` (a widget on a page) —
 * and is built by the server, never by the widget.
 *
 * 🚨 **The browser only ever holds a signed context.** The renderer emits
 * `context.sig`, where `sig` is an HMAC over the context and the widget slug,
 * and the state route refuses anything else. So the client can read and write
 * only the contexts a page actually rendered for it, and a context minted for
 * one widget can't be replayed for another. A member can still only touch
 * their own rows (the route never takes a user id); the signature is what
 * stops a script from filling the table with invented keys.
 */
final class StateContext {

	private const SIG_LENGTH = 16;

	private function __construct() {
	}

	/**
	 * `type:id:instance` — a short lowercase type, a numeric id, and an
	 * instance of letters, digits, hyphens or underscores.
	 */
	public static function valid( string $context ): bool {
		return 1 === preg_match( '/^[a-z][a-z0-9_]{0,19}:\d{1,20}:[A-Za-z0-9_-]{1,64}$/', $context );
	}

	/**
	 * Build a context, or '' when a part is malformed.
	 */
	public static function build( string $type, int $id, string $instance ): string {
		$context = $type . ':' . $id . ':' . $instance;
		return self::valid( $context ) ? $context : '';
	}

	public static function sign( string $context, string $widget ): string {
		return $context . '.' . self::signature( $context, $widget );
	}

	/**
	 * The context inside a signed value, or null when the signature doesn't
	 * match this widget.
	 */
	public static function verify( string $signed, string $widget ): ?string {
		$dot = strrpos( $signed, '.' );
		if ( false === $dot ) {
			return null;
		}
		$context = substr( $signed, 0, $dot );
		$sig     = substr( $signed, $dot + 1 );

		if ( ! self::valid( $context ) || ! Config::valid_slug( $widget ) ) {
			return null;
		}

		return hash_equals( self::signature( $context, $widget ), $sig ) ? $context : null;
	}

	private static function signature( string $context, string $widget ): string {
		return substr( hash_hmac( 'sha256', $context . '|' . $widget, wp_salt( 'auth' ) ), 0, self::SIG_LENGTH );
	}
}
