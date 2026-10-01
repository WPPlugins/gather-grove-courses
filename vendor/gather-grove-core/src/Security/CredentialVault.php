<?php
/**
 * Encrypted storage for third-party secrets (provider API keys, tokens).
 *
 * @package GatherGrove\Core\Security
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Security;

use InvalidArgumentException;
use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * Secrets, encrypted at rest, namespaced by the code that owns them.
 *
 * ## 🔑 Promoted from Pulse, construction unchanged (ADR 0017 Decision 2)
 *
 * Pulse's `Transport\CredentialVault` was itself a faithful port of
 * Companion's `Credentials\LegacyVault`. Two copies of the same security code
 * is the promotion argument, and this is the one copy. The construction moves
 * **as is**: AES-256-CBC, encrypt-then-MAC over IV ‖ ciphertext, and two keys
 * derived from `AUTH_KEY` by distinct HKDF contexts. Security code is ported,
 * not improved.
 *
 * ## What is new: an owner
 *
 * `new CredentialVault( 'mail' )` and `new CredentialVault( 'companion' )` keep
 * separate stores AND derive separate keys (the owner is part of the HKDF
 * context). One owner can never decrypt another's blobs, even by copying them
 * between options.
 *
 * ## Storage shape
 *
 * - `gather_grove_vault_{owner}` — id => base64( IV ‖ ciphertext ‖ HMAC ), not autoloaded.
 * - `gather_grove_vault_salt` — one 32-byte salt, generated on first use. **Kept
 *   in its own option deliberately**, so a partial `wp_options` dump does not
 *   yield both halves.
 *
 * ## Moving a key in from a legacy vault
 *
 * The legacy owner decrypts with its own vault and calls `set()` here. Core
 * does not read other plugins' options (ADR 0012 Decision 2).
 *
 * ## AUTH_KEY rotation
 *
 * A rotated `AUTH_KEY` makes every stored blob undecryptable, and `get()`
 * returns null. That is correct: silently re-encrypting under the new key would
 * defeat the rotation. The studio re-pastes the key.
 *
 * @since 0.64.0
 */
final class CredentialVault {

	public const OPTION_PREFIX = 'gather_grove_vault_';
	public const SALT_OPTION   = 'gather_grove_vault_salt';

	private const CIPHER     = 'aes-256-cbc';
	private const IV_LENGTH  = 16;
	private const MAC_LENGTH = 32;

	private string $owner;

	/**
	 * @param string $owner Lowercase slug naming the code that owns these
	 *                      secrets, e.g. `mail`, `companion`.
	 *
	 * @throws InvalidArgumentException When the owner is not a lowercase slug.
	 */
	public function __construct( string $owner ) {
		if ( 1 !== preg_match( '/^[a-z0-9][a-z0-9_-]{0,31}$/', $owner ) || 'salt' === $owner ) {
			throw new InvalidArgumentException( 'CredentialVault owner must be a lowercase slug (not "salt").' );
		}

		$this->owner = $owner;
	}

	/**
	 * The option this owner's secrets live in.
	 */
	public function option_name(): string {
		return self::OPTION_PREFIX . $this->owner;
	}

	/**
	 * Whether this host can store a secret safely.
	 *
	 * 🚨 Callers must check. A site without `openssl` or without `AUTH_KEY` has
	 * nowhere safe to put a key, and the honest response is to refuse the
	 * feature rather than write the key in plaintext.
	 */
	public function is_available(): bool {
		return function_exists( 'openssl_encrypt' )
			&& function_exists( 'hash_hkdf' )
			&& defined( 'AUTH_KEY' )
			&& '' !== (string) constant( 'AUTH_KEY' );
	}

	public function has( string $id ): bool {
		$store = $this->load();

		return isset( $store[ $id ] );
	}

	/**
	 * The stored secret, or null when absent, tampered with, or undecryptable.
	 */
	public function get( string $id ): ?string {
		$store = $this->load();

		if ( ! isset( $store[ $id ] ) || ! $this->is_available() ) {
			return null;
		}

		return $this->decrypt( (string) $store[ $id ] );
	}

	public function set( string $id, string $secret ): bool {
		if ( ! $this->is_available() || '' === trim( $secret ) ) {
			return false;
		}

		try {
			$blob = $this->encrypt( trim( $secret ) );
		} catch ( RuntimeException $e ) {
			return false;
		}

		$store        = $this->load();
		$store[ $id ] = $blob;

		return update_option( $this->option_name(), $store, false );
	}

	public function delete( string $id ): bool {
		$store = $this->load();

		if ( ! isset( $store[ $id ] ) ) {
			return true;
		}

		unset( $store[ $id ] );

		return update_option( $this->option_name(), $store, false );
	}

	/**
	 * A masked form for a settings screen.
	 *
	 * ⚠ Never returns the secret. A settings screen that re-renders a key into
	 * a form field puts it in the page source, the browser's autofill, and any
	 * screenshot the studio sends to support.
	 */
	public function hint( string $id ): string {
		$secret = $this->get( $id );

		if ( null === $secret || strlen( $secret ) < 4 ) {
			return '';
		}

		return str_repeat( '•', 8 ) . substr( $secret, -4 );
	}

	// ── Crypto ──────────────────────────────────────────────────────────

	/**
	 * @throws RuntimeException When the cipher fails.
	 */
	private function encrypt( string $plaintext ): string {
		[ $enc_key, $mac_key ] = $this->keys();

		$iv = random_bytes( self::IV_LENGTH );

		$ciphertext = openssl_encrypt( $plaintext, self::CIPHER, $enc_key, OPENSSL_RAW_DATA, $iv );

		if ( false === $ciphertext ) {
			throw new RuntimeException( 'Core credential vault: openssl_encrypt failed.' );
		}

		// Encrypt-then-MAC, over IV ‖ ciphertext.
		$mac = hash_hmac( 'sha256', $iv . $ciphertext, $mac_key, true );

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary ciphertext and salt stored in an option, not code obfuscation.
		return base64_encode( $iv . $ciphertext . $mac );
	}

	private function decrypt( string $blob ): ?string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- binary ciphertext and salt stored in an option, not code obfuscation.
		$decoded = base64_decode( $blob, true );

		if ( false === $decoded || strlen( $decoded ) <= self::IV_LENGTH + self::MAC_LENGTH ) {
			return null;
		}

		[ $enc_key, $mac_key ] = $this->keys();

		$iv         = substr( $decoded, 0, self::IV_LENGTH );
		$mac        = substr( $decoded, -self::MAC_LENGTH );
		$ciphertext = substr( $decoded, self::IV_LENGTH, -self::MAC_LENGTH );

		// 🚨 Verified BEFORE decrypting, with a constant-time comparison. A
		// tampered blob must never reach openssl_decrypt, and `===` on a MAC
		// leaks timing.
		if ( ! hash_equals( hash_hmac( 'sha256', $iv . $ciphertext, $mac_key, true ), $mac ) ) {
			return null;
		}

		$plaintext = openssl_decrypt( $ciphertext, self::CIPHER, $enc_key, OPENSSL_RAW_DATA, $iv );

		return false === $plaintext ? null : $plaintext;
	}

	/**
	 * Encryption and MAC keys, derived from one secret by distinct contexts.
	 *
	 * 🔑 **Two contexts, two keys**, and both contexts carry the owner, so each
	 * owner's keys are independent of every other owner's.
	 *
	 * @return array{0: string, 1: string}
	 */
	private function keys(): array {
		$secret = (string) constant( 'AUTH_KEY' );
		$salt   = $this->salt();

		return array(
			hash_hkdf( 'sha256', $secret, 32, 'gg-core-vault-enc:' . $this->owner, $salt ),
			hash_hkdf( 'sha256', $secret, 32, 'gg-core-vault-mac:' . $this->owner, $salt ),
		);
	}

	private function salt(): string {
		$raw = (string) get_option( self::SALT_OPTION, '' );

		if ( '' !== $raw ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- binary ciphertext and salt stored in an option, not code obfuscation.
			$decoded = base64_decode( $raw, true );

			if ( false !== $decoded && 32 === strlen( $decoded ) ) {
				return $decoded;
			}
		}

		$salt = random_bytes( 32 );

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary ciphertext and salt stored in an option, not code obfuscation.
		update_option( self::SALT_OPTION, base64_encode( $salt ), false );

		return $salt;
	}

	/**
	 * @return array<string, string>
	 */
	private function load(): array {
		$store = get_option( $this->option_name(), array() );

		return is_array( $store ) ? $store : array();
	}
}
