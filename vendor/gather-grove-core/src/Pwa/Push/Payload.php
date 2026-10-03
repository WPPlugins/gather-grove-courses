<?php
/**
 * RFC 8291 — encrypting a push so only the member's browser can read it.
 *
 * @package GatherGrove\Core\Pwa\Push
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Pwa\Push;

defined( 'ABSPATH' ) || exit;

/**
 * Message Encryption for Web Push (RFC 8291) over the `aes128gcm` content
 * coding (RFC 8188).
 *
 * ## 🔑 Why the payload is encrypted at all
 *
 * A push travels through Google's or Apple's servers to reach a phone. **They
 * must not be able to read it**, and with this they cannot: the key is derived
 * from a secret the browser generated and shared only with this site. That is
 * also why the payload can carry a member's name — and why it still carries
 * **only** *"Ada sent you a message"* and never the message body (§7.5, the
 * same rule the hooks that announce a message follow: ids, never the body).
 *
 * ## 🚨 The portability finding — the spec was wrong, and better than it feared
 *
 * `pwa-tier-spec.md` §7.2 named `gmp`/`bcmath` as *"the actual portability
 * risk"*, because the PHP web-push libraries carry their own elliptic-curve
 * arithmetic. **They are not needed.** PHP ≥7.3 does the whole thing in
 * `ext-openssl` and `hash_hkdf()`:
 *
 * - `openssl_pkey_new()` with `prime256v1` for the ephemeral keypair,
 * - `openssl_pkey_derive()` for the ECDH shared secret,
 * - `hash_hkdf()` for every key derivation,
 * - `openssl_encrypt()` with `aes-128-gcm` for the sealing.
 *
 * `ext-openssl` is present on every host that can serve HTTPS. So the tier's
 * one feared obstacle is not one; §7.2 is corrected in the same PR.
 */
final class Payload {

	/** The record size a push service will accept. 4096 is the floor. */
	private const RECORD_SIZE = 4096;

	/**
	 * The 26-byte ASN.1 header of a P-256 SubjectPublicKeyInfo.
	 *
	 * 🔑 `openssl_pkey_derive()` wants a key resource, and a browser gives us
	 * 65 raw bytes. Wrapping those bytes in this fixed prefix and PEM-armouring
	 * the result is the whole conversion — the header is constant for the curve,
	 * so there is no ASN.1 encoder here and no need for one.
	 */
	private const P256_SPKI_HEADER = "\x30\x59\x30\x13\x06\x07\x2a\x86\x48\xce\x3d\x02\x01\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07\x03\x42\x00";

	/**
	 * Static payload — never instantiated.
	 */
	private function __construct() {
	}

	/**
	 * Seal `$plaintext` for one subscription.
	 *
	 * @param string $plaintext   What the service worker will read. Never a message body.
	 * @param string $client_key  The subscription's `p256dh`, base64url.
	 * @param string $auth_secret The subscription's `auth`, base64url.
	 * @return string The `aes128gcm` body, or '' when anything was unusable.
	 */
	public static function encrypt( string $plaintext, string $client_key, string $auth_secret ): string {
		$client_public = Keys::base64url_decode( $client_key );
		$auth          = Keys::base64url_decode( $auth_secret );

		// 65 bytes is an uncompressed P-256 point; 16 is the auth secret RFC
		// 8291 specifies. Anything else is a subscription we cannot use, and
		// guessing would produce a push the browser silently drops.
		if ( 65 !== strlen( $client_public ) || 16 !== strlen( $auth ) ) {
			return '';
		}

		$ephemeral = openssl_pkey_new(
			array(
				'curve_name'       => 'prime256v1',
				'private_key_type' => OPENSSL_KEYTYPE_EC,
			)
		);

		if ( false === $ephemeral ) {
			return '';
		}

		$details = openssl_pkey_get_details( $ephemeral );
		$as_public = "\x04"
			. str_pad( (string) ( $details['ec']['x'] ?? '' ), 32, "\0", STR_PAD_LEFT )
			. str_pad( (string) ( $details['ec']['y'] ?? '' ), 32, "\0", STR_PAD_LEFT );

		// ⚠ No `$key_length`: it is deprecated on PHP 8.4+ (it either truncates
		// or is ignored, which is a fine way to produce a silently wrong key),
		// and P-256 already yields exactly the 32 bytes RFC 8291 wants.
		$shared = openssl_pkey_derive( self::public_key_resource( $client_public ), $ephemeral );
		if ( false === $shared || '' === (string) $shared ) {
			return '';
		}

		// RFC 8291 §3.4 — the info string binds the derivation to BOTH public
		// keys, so a secret derived for one subscription cannot decrypt
		// another's push even if the ECDH output were somehow reused.
		$prk = hash_hkdf(
			'sha256',
			(string) $shared,
			32,
			"WebPush: info\x00" . $client_public . $as_public,
			$auth
		);

		$salt  = random_bytes( 16 );
		$cek   = hash_hkdf( 'sha256', $prk, 16, "Content-Encoding: aes128gcm\x00", $salt );
		$nonce = hash_hkdf( 'sha256', $prk, 12, "Content-Encoding: nonce\x00", $salt );

		$tag        = '';
		$ciphertext = openssl_encrypt(
			// 0x02 is the record's padding delimiter: "this is the last
			// record". Omitting it is a payload every browser discards.
			$plaintext . "\x02",
			'aes-128-gcm',
			$cek,
			OPENSSL_RAW_DATA,
			$nonce,
			$tag
		);

		if ( false === $ciphertext ) {
			return '';
		}

		// RFC 8188 header: salt | record size | key id length | key id.
		return $salt
			. pack( 'N', self::RECORD_SIZE )
			. chr( strlen( $as_public ) )
			. $as_public
			. $ciphertext . $tag;
	}

	/**
	 * A raw uncompressed point as something `openssl_pkey_derive()` accepts.
	 *
	 * @return \OpenSSLAsymmetricKey|false
	 */
	private static function public_key_resource( string $point ) {
		$pem = "-----BEGIN PUBLIC KEY-----\n"
			. chunk_split( base64_encode( self::P256_SPKI_HEADER . $point ), 64, "\n" )
			. "-----END PUBLIC KEY-----\n";

		return openssl_pkey_get_public( $pem );
	}
}
