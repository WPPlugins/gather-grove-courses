<?php
/**
 * Can this host actually deliver a push?
 *
 * @package GatherGrove\Core\Pwa\Push
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Pwa\Push;

defined( 'ABSPATH' ) || exit;

/**
 * `pwa-tier-spec.md` §7.2's guard — *"checked at ACTIVATION with an honest
 * admin notice, not discovered at send time by a member who never got their
 * message."*
 *
 * ## 🚨 The spec's feared obstacle turned out not to exist
 *
 * §7.2 named `gmp`/`bcmath` as the portability risk, because the PHP web-push
 * libraries carry their own elliptic-curve arithmetic and need one of them.
 * **We do not use those libraries.** `ext-openssl` and `hash_hkdf()` do the
 * whole job (see {@see Payload}), and openssl is present on every host that
 * can serve HTTPS.
 *
 * So this check is much narrower than the spec expected, and the honest
 * conclusion is recorded there: the tier has no realistic hosting obstacle.
 *
 * ⚠ It still checks, because "surely everyone has openssl" is exactly the
 * assumption that produces a member who never got their message and a studio
 * with nothing to look at.
 */
final class Capability {

	/**
	 * Static payload — never instantiated.
	 */
	private function __construct() {
	}

	/** Everything the send path needs, in one answer. */
	public static function can_send(): bool {
		return self::has_openssl() && function_exists( 'hash_hkdf' );
	}

	/**
	 * Should a member be offered the subscribe control?
	 *
	 * ⚠ **No subscribe UI at all rather than a button that fails** (§7.2). A
	 * member who turns on notifications and never receives one has been told a
	 * lie by the interface, and will not try again.
	 */
	public static function can_offer(): bool {
		return self::can_send() && Keys::public_key() !== '';
	}

	/**
	 * What is missing, for the admin notice. Empty when nothing is.
	 *
	 * @return list<string>
	 */
	public static function missing(): array {
		$missing = array();

		if ( ! self::has_openssl() ) {
			$missing[] = 'openssl';
		}

		if ( ! function_exists( 'hash_hkdf' ) ) {
			$missing[] = 'hash (hkdf)';
		}

		return $missing;
	}

	private static function has_openssl(): bool {
		return function_exists( 'openssl_pkey_new' )
			&& function_exists( 'openssl_pkey_derive' )
			&& function_exists( 'openssl_encrypt' )
			&& function_exists( 'openssl_sign' );
	}
}
