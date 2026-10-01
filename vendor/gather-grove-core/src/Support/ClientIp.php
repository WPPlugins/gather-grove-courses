<?php
/**
 * Client-IP resolution for rate limiting and abuse controls.
 *
 * @package GatherGrove\Core\Support
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves the caller's IP for a rate-limit bucket key.
 *
 * The default is `REMOTE_ADDR` — the one value a client cannot spoof, because
 * the web server sets it from the actual TCP connection. Forwarded headers
 * (`X-Forwarded-For`, `CF-Connecting-IP`, …) ARE client-spoofable, so they are
 * trusted ONLY when the site operator declares a trusted reverse proxy / CDN
 * sits in front of the app, via the {@see self::TRUSTED_PROXY_FILTER} filter.
 *
 * This is the shared fix for the ecosystem-wide "rate limiter keys on
 * REMOTE_ADDR only" gap: correct for a direct-served site, but behind a CDN it
 * collapses every visitor onto the edge IP — one shared bucket, so legitimate
 * users trip each other's limits and a single attacker IP is indistinguishable
 * from the crowd. Setting the filter restores per-visitor buckets WITHOUT
 * opening a spoofing hole, because the operator has asserted the proxy is real.
 * Consumers swap `$_SERVER['REMOTE_ADDR']` for `ClientIp::bucket()` in their
 * rate limiters.
 */
final class ClientIp {

	/**
	 * Filter naming the `$_SERVER` key that carries the real client IP when a
	 * TRUSTED proxy sits in front (e.g. `'HTTP_CF_CONNECTING_IP'` or
	 * `'HTTP_X_FORWARDED_FOR'`). Default `''` — trust nothing, use REMOTE_ADDR.
	 */
	public const TRUSTED_PROXY_FILTER = 'gather_grove/trusted_proxy_header';

	/**
	 * Filter over the Cloudflare edge ranges {@see self::from_cloudflare()}
	 * trusts. Return `array()` to turn Cloudflare detection off.
	 */
	public const CLOUDFLARE_RANGES_FILTER = 'gather_grove/cloudflare_ip_ranges';

	/**
	 * Cloudflare's published edge ranges — https://www.cloudflare.com/ips-v4
	 * and /ips-v6, copied 2026-09-26. They change rarely; a stale list only
	 * means a new edge falls back to REMOTE_ADDR (the old behaviour), never
	 * that a spoofed header is believed.
	 *
	 * @var list<string>
	 */
	private const CLOUDFLARE_RANGES = array(
		'173.245.48.0/20',
		'103.21.244.0/22',
		'103.22.200.0/22',
		'103.31.4.0/22',
		'141.101.64.0/18',
		'108.162.192.0/18',
		'190.93.240.0/20',
		'188.114.96.0/20',
		'197.234.240.0/22',
		'198.41.128.0/17',
		'162.158.0.0/15',
		'104.16.0.0/13',
		'104.24.0.0/14',
		'172.64.0.0/13',
		'131.0.72.0/22',
		'2400:cb00::/32',
		'2606:4700::/32',
		'2803:f800::/32',
		'2405:b500::/32',
		'2405:8100::/32',
		'2a06:98c0::/29',
		'2c0f:f248::/32',
	);

	/**
	 * The caller's IP, or `''` when none is resolvable.
	 */
	public static function resolve(): string {
		$remote = self::valid_ip( isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '' );

		/**
		 * The `$_SERVER` key of the header to trust for the real client IP when
		 * a trusted reverse proxy / CDN fronts the app. Only set this when such
		 * a proxy is guaranteed — the header is otherwise client-spoofable.
		 *
		 * @param string $header The `$_SERVER` key to read, or `''` to disable.
		 */
		$header = (string) apply_filters( self::TRUSTED_PROXY_FILTER, '' );
		if ( '' === $header || ! isset( $_SERVER[ $header ] ) ) {
			return self::from_cloudflare( $remote );
		}

		// X-Forwarded-For is a "client, proxy1, proxy2" list, and every entry
		// but the LAST was written by whoever sent the request — a client can
		// put anything it likes on the left. The rightmost entry is the one the
		// trusted proxy itself appended: the address that actually connected
		// to it. Taking the leftmost would let a caller rotate a fake IP
		// through every rate limiter keyed on bucket(). A single-value header
		// (CF-Connecting-IP) has just one entry, so rightmost is that one.
		$forwarded = explode( ',', sanitize_text_field( wp_unslash( $_SERVER[ $header ] ) ) );
		$candidate = self::valid_ip( (string) end( $forwarded ) );

		return '' !== $candidate ? $candidate : $remote;
	}

	/**
	 * A stable hash of the resolved IP, suitable for a rate-limit bucket key.
	 * Never the raw IP, so PII stays out of transient keys and logs.
	 */
	public static function bucket(): string {
		return md5( self::resolve() );
	}

	/**
	 * With no proxy declared, a request that ARRIVED from a Cloudflare edge
	 * (REMOTE_ADDR inside Cloudflare's ranges) is attributed to the visitor
	 * Cloudflare names in `CF-Connecting-IP`.
	 *
	 * 🔑 Why this is safe without the operator's say-so: the header is only
	 * believed when the TCP connection itself came from Cloudflare, and
	 * Cloudflare overwrites any client-sent `CF-Connecting-IP`. A client
	 * connecting directly (not via Cloudflare) has a non-Cloudflare
	 * REMOTE_ADDR, so its forged header is ignored.
	 *
	 * 🐛 Without it, every visitor to an orange-cloud studio shared the edge
	 * address — one rate-limit bucket, so one attacker failing logins
	 * locked everyone out (Security\LoginThrottle, core 0.65.0).
	 *
	 * @param string $remote The validated REMOTE_ADDR ('' when none).
	 * @return string
	 */
	private static function from_cloudflare( string $remote ): string {
		if ( '' === $remote || ! isset( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) {
			return $remote;
		}

		$ranges = (array) apply_filters( self::CLOUDFLARE_RANGES_FILTER, self::CLOUDFLARE_RANGES );
		if ( ! self::in_ranges( $remote, $ranges ) ) {
			return $remote;
		}

		$visitor = self::valid_ip( sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) );

		return '' !== $visitor ? $visitor : $remote;
	}

	/**
	 * Is $ip inside any of the CIDR $ranges? IPv4 and IPv6; a range of the
	 * other family never matches.
	 *
	 * @param string       $ip     A valid IP.
	 * @param array<mixed> $ranges CIDR strings.
	 * @return bool
	 */
	private static function in_ranges( string $ip, array $ranges ): bool {
		$address = inet_pton( $ip );
		if ( false === $address ) {
			return false;
		}

		foreach ( $ranges as $range ) {
			$parts = explode( '/', (string) $range, 2 );
			$net   = inet_pton( $parts[0] );
			if ( false === $net || strlen( $net ) !== strlen( $address ) ) {
				continue;
			}

			$bits = isset( $parts[1] ) ? (int) $parts[1] : strlen( $net ) * 8;
			if ( $bits < 0 || $bits > strlen( $net ) * 8 ) {
				continue;
			}
			$full = intdiv( $bits, 8 );
			if ( 0 !== strncmp( $address, $net, $full ) ) {
				continue;
			}

			$rest = $bits % 8;
			if ( 0 === $rest ) {
				return true;
			}

			$mask = ( 0xFF << ( 8 - $rest ) ) & 0xFF;
			if ( ( ord( $address[ $full ] ) & $mask ) === ( ord( $net[ $full ] ) & $mask ) ) {
				return true;
			}
		}

		return false;
	}

	private static function valid_ip( string $value ): string {
		$value = trim( $value );
		return false !== filter_var( $value, FILTER_VALIDATE_IP ) ? $value : '';
	}
}
