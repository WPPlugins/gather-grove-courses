<?php
/**
 * Slow down password guessing on WordPress's own login.
 *
 * GG's login endpoint (`/gather-grove/booking/v1/auth/login`) has limited
 * attempts per IP since it shipped. WordPress's own doors did not:
 * `wp-login.php`, XML-RPC, and anything else that authenticates through
 * `wp_authenticate()` let a single address try passwords as fast as it could
 * send them. Paired with the account names core publishes (see
 * {@see UserEnumeration}), that is a complete brute-force kit.
 *
 * The rule: after {@see self::DEFAULT_LIMIT} failed logins from one address
 * within {@see self::DEFAULT_WINDOW} seconds, every login from that address —
 * right password or not — is refused until the window that began with its
 * first failure ends. A successful login before the limit clears the count.
 *
 * ⚠ The window is fixed from the FIRST failure and is not extended by further
 * attempts, so a real person who fat-fingers their password is never locked
 * out for longer than the window, however many times they retry.
 *
 * ⚠ Keyed on {@see \GatherGrove\Core\Support\ClientIp::bucket()}, which
 * resolves Cloudflare (orange cloud) visitors on its own. Behind any OTHER
 * proxy that hides the visitor's address (some load balancers), every visitor
 * shares one address — a studio there must set
 * `gather_grove/trusted_proxy_header`, or one attacker locks everyone out of
 * wp-login.php for the window. With no usable address at all the throttle
 * stands aside rather than lump every request into one bucket.
 *
 * Studios with their own login-security plugin return false from
 * {@see self::ENABLED_FILTER}.
 *
 * @package GatherGrove\Core\Security
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Security;

use GatherGrove\Core\Support\ClientIp;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Failed-login limiter for WordPress core authentication.
 */
final class LoginThrottle {

	public const ENABLED_FILTER = 'gather_grove/security/throttle_logins';

	public const LIMIT_FILTER = 'gather_grove/security/login_attempt_limit';

	public const WINDOW_FILTER = 'gather_grove/security/login_window_seconds';

	public const DEFAULT_LIMIT = 10;

	public const DEFAULT_WINDOW = 900;

	public const ERROR_CODE = 'gg_too_many_login_attempts';

	private const PREFIX = 'gg_core_login_fail_';

	/**
	 * @return void
	 */
	public static function register_hooks(): void {
		// 🚨 99, not early. Core's wp_authenticate_username_password() (20)
		// only short-circuits on a WP_User and ignores an earlier WP_Error,
		// so refusing at a low priority would be overwritten by a correct
		// password. Refuse last.
		add_filter( 'authenticate', array( self::class, 'refuse_when_locked' ), 99, 1 );
		add_action( 'wp_login_failed', array( self::class, 'record_failure' ), 10, 1 );
		add_action( 'wp_login', array( self::class, 'clear' ), 10, 0 );
	}

	/**
	 * @param mixed $user WP_User, WP_Error or null — the verdict so far.
	 * @return mixed
	 */
	public static function refuse_when_locked( $user ) {
		$state = self::state();
		if ( null === $state || $state['count'] < self::limit() ) {
			return $user;
		}

		return new WP_Error(
			self::ERROR_CODE,
			sprintf(
				/* translators: %s: how long until the visitor may try again, e.g. "12 mins". */
				__( '<strong>Error:</strong> Too many failed login attempts. Please try again in %s.', 'gather-grove-core' ),
				human_time_diff( time(), $state['started'] + self::window() )
			)
		);
	}

	/**
	 * Count a failure. Attempts made while already locked are not counted,
	 * so they cannot stretch the lock.
	 *
	 * @param mixed $username Unused — the count is per address, not per account.
	 * @return void
	 */
	public static function record_failure( $username = '' ): void {
		unset( $username );

		$key = self::key();
		if ( null === $key ) {
			return;
		}

		$now   = time();
		$state = self::state();
		if ( null === $state ) {
			$state = array(
				'count'   => 0,
				'started' => $now,
			);
		}
		if ( $state['count'] >= self::limit() ) {
			return;
		}

		++$state['count'];
		$remaining = max( 1, ( $state['started'] + self::window() ) - $now );
		set_transient( $key, $state, $remaining );
	}

	/**
	 * A successful login clears the address's count.
	 *
	 * @return void
	 */
	public static function clear(): void {
		$key = self::key();
		if ( null !== $key ) {
			delete_transient( $key );
		}
	}

	/**
	 * The live count for this address, or null (none / disabled / no address).
	 *
	 * @return array{count:int, started:int}|null
	 */
	private static function state(): ?array {
		$key = self::key();
		if ( null === $key ) {
			return null;
		}

		$state = get_transient( $key );
		if ( ! is_array( $state ) || ! isset( $state['count'], $state['started'] ) ) {
			return null;
		}
		if ( (int) $state['started'] + self::window() <= time() ) {
			return null;
		}

		return array(
			'count'   => (int) $state['count'],
			'started' => (int) $state['started'],
		);
	}

	/**
	 * @return string|null Null when disabled or the address is unknown.
	 */
	private static function key(): ?string {
		if ( ! (bool) apply_filters( self::ENABLED_FILTER, true ) || '' === ClientIp::resolve() ) {
			return null;
		}

		return self::PREFIX . ClientIp::bucket();
	}

	/**
	 * @return int
	 */
	private static function limit(): int {
		return max( 1, (int) apply_filters( self::LIMIT_FILTER, self::DEFAULT_LIMIT ) );
	}

	/**
	 * @return int
	 */
	private static function window(): int {
		return max( 60, (int) apply_filters( self::WINDOW_FILTER, self::DEFAULT_WINDOW ) );
	}
}
