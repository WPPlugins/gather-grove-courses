<?php
/**
 * VAPID — the keypair that proves a push came from this studio.
 *
 * @package GatherGrove\Core\Pwa\Push
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Pwa\Push;

defined( 'ABSPATH' ) || exit;

/**
 * Slice **P3** of `pwa-tier-spec.md` §7. RFC 8292 (VAPID) in ~120 lines of
 * `openssl`, generated once per site and never leaving it.
 *
 * ## 🔑 There is no Gather Grove server anywhere in this
 *
 * A studio's site signs its own pushes with its own key and posts them
 * straight to the browser vendor's endpoint. No GG relay, no per-message cost,
 * nobody else holding a copy of a studio's notifications — which is the whole
 * reason push does not compromise the self-hosted posture (§7.1).
 *
 * ## 🚨 The private key is a secret, and `security-standard.md` now says so
 *
 * It is an option, and it must **never** be exposed through REST, printed on
 * an admin screen, or included in a diagnostic export. Treated exactly as
 * Booking's Stripe secret is. The **public** half is the opposite: it is
 * handed to every browser that subscribes, and is meaningless without its
 * pair.
 *
 * ⚠ **Rotating the keypair invalidates every existing subscription.** Browsers
 * bind a subscription to the application server key it was created with, so a
 * new key means every member silently stops receiving pushes until they
 * re-subscribe. There is therefore no "regenerate" button, and adding one
 * would need a re-subscribe sweep to go with it.
 */
final class Keys {

	private const OPTION_PRIVATE = 'gg_core_vapid_private';

	private const OPTION_PUBLIC = 'gg_core_vapid_public';

	/** How long a signed request stays valid. RFC 8292 caps this at 24h. */
	private const JWT_TTL = 12 * HOUR_IN_SECONDS;

	/**
	 * Static payload — never instantiated.
	 */
	private function __construct() {
	}

	/**
	 * The site's public application-server key, base64url, uncompressed point.
	 *
	 * This is what the browser is handed as `applicationServerKey` when a
	 * member subscribes. Generated on first ask.
	 */
	public static function public_key(): string {
		$stored = (string) get_option( self::OPTION_PUBLIC, '' );
		if ( '' !== $stored ) {
			return $stored;
		}

		return self::generate()['public'];
	}

	/** Whether this site already has a keypair. */
	public static function exists(): bool {
		return '' !== (string) get_option( self::OPTION_PUBLIC, '' )
			&& '' !== (string) get_option( self::OPTION_PRIVATE, '' );
	}

	/**
	 * Make one. ⚠ Idempotent by check, not by lock: two simultaneous first
	 * subscriptions could in principle both generate, and the loser's key would
	 * be the one a browser had already bound to. Vanishingly unlikely (one
	 * request per site, ever) and the recovery is the member re-subscribing —
	 * but it is why nothing else calls this directly.
	 *
	 * @return array{public: string, private: string}
	 */
	private static function generate(): array {
		$resource = openssl_pkey_new(
			array(
				'curve_name'       => 'prime256v1',
				'private_key_type' => OPENSSL_KEYTYPE_EC,
			)
		);

		if ( false === $resource ) {
			return array(
				'public'  => '',
				'private' => '',
			);
		}

		$details = openssl_pkey_get_details( $resource );
		$pem     = '';
		openssl_pkey_export( $resource, $pem );

		$x = (string) ( $details['ec']['x'] ?? '' );
		$y = (string) ( $details['ec']['y'] ?? '' );

		// The uncompressed point: 0x04 || X || Y, each coordinate padded to the
		// curve's 32 bytes. A browser rejects anything else.
		$point = "\x04" . str_pad( $x, 32, "\0", STR_PAD_LEFT ) . str_pad( $y, 32, "\0", STR_PAD_LEFT );

		$public = self::base64url( $point );

		update_option( self::OPTION_PUBLIC, $public, true );
		// ⚠ Autoload OFF for the private half: it is read only when something
		// is actually being sent, and an autoloaded secret is a secret in every
		// page's memory.
		update_option( self::OPTION_PRIVATE, $pem, false );

		return array(
			'public'  => $public,
			'private' => $pem,
		);
	}

	/**
	 * The `Authorization: vapid …` header value for one push endpoint.
	 *
	 * 🔑 **`aud` is the endpoint's ORIGIN, not the endpoint.** A token minted
	 * for `https://fcm.googleapis.com` is valid for every push to Google and
	 * useless to anybody else — which is the point: the signature says "this
	 * studio", the audience says "and only to you".
	 */
	public static function authorization( string $endpoint, string $subject ): string {
		$private = (string) get_option( self::OPTION_PRIVATE, '' );
		if ( '' === $private ) {
			self::generate();
			$private = (string) get_option( self::OPTION_PRIVATE, '' );
		}

		$key = openssl_pkey_get_private( $private );
		if ( false === $key ) {
			return '';
		}

		$parts = wp_parse_url( $endpoint );
		$aud   = ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? '' );

		$header  = self::base64url( (string) wp_json_encode( array( 'typ' => 'JWT', 'alg' => 'ES256' ) ) );
		$payload = self::base64url(
			(string) wp_json_encode(
				array(
					'aud' => $aud,
					'exp' => time() + self::JWT_TTL,
					'sub' => $subject,
				)
			)
		);

		$signature = '';
		if ( ! openssl_sign( $header . '.' . $payload, $signature, $key, OPENSSL_ALGO_SHA256 ) ) {
			return '';
		}

		$jwt = $header . '.' . $payload . '.' . self::base64url( self::der_to_raw( $signature ) );

		return 'vapid t=' . $jwt . ', k=' . self::public_key();
	}

	/**
	 * 🚨 **`openssl_sign()` returns ASN.1 DER; JWS ES256 wants raw R‖S.**
	 * Skipping this conversion produces a signature every push service rejects
	 * with a 401 that says nothing about why — the single easiest way to spend
	 * a day on this feature.
	 */
	private static function der_to_raw( string $der ): string {
		$offset = 0;

		// SEQUENCE
		if ( "\x30" !== $der[0] ) {
			return $der;
		}
		$offset = 2;
		if ( "\x81" === $der[1] ) {
			// A long-form length byte shifts everything by one.
			++$offset;
		}

		$read = static function ( string $der, int &$offset ): string {
			// INTEGER tag, then a length, then the value — which carries a
			// leading zero byte whenever the high bit would make it negative.
			++$offset;
			$length = ord( $der[ $offset ] );
			++$offset;
			$value   = substr( $der, $offset, $length );
			$offset += $length;

			return str_pad( ltrim( $value, "\0" ), 32, "\0", STR_PAD_LEFT );
		};

		$r = $read( $der, $offset );
		$s = $read( $der, $offset );

		return $r . $s;
	}

	public static function base64url( string $raw ): string {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' );
	}

	public static function base64url_decode( string $encoded ): string {
		$padded = strtr( $encoded, '-_', '+/' );
		$remain = strlen( $padded ) % 4;
		if ( 0 !== $remain ) {
			$padded .= str_repeat( '=', 4 - $remain );
		}

		return (string) base64_decode( $padded, true );
	}
}
