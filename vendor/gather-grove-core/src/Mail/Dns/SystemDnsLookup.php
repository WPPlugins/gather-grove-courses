<?php
/**
 * The real DNS lookup.
 *
 * @package GatherGrove\Core\Mail\Dns
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Mail\Dns;

defined( 'ABSPATH' ) || exit;

/**
 * `dns_get_record()`, with the two shapes this plugin needs.
 *
 * ⚠ **A long TXT value comes back split.** DNS chunks strings at 255 bytes, and
 * a 2048-bit DKIM key is longer than that — PHP exposes the pieces as `entries`
 * and only sometimes joins them into `txt`. Reading `txt` alone truncates the
 * key, which would report a correctly-published record as wrong.
 *
 * ⚠ Errors are suppressed and an empty result returned. A host with DNS lookups
 * disabled, or a transient resolver failure, must degrade to "cannot tell"
 * rather than to a fatal in the middle of a settings screen.
 *
 * @since 0.64.0 (Pulse 0.10.0)
 */
final class SystemDnsLookup implements DnsLookup {

	/**
	 * @return array<int, string>
	 */
	public function values( string $host, string $type ): array {
		$host = trim( $host, " \t\n\r\0\x0B." );

		if ( '' === $host || ! function_exists( 'dns_get_record' ) ) {
			return array();
		}

		$constant = 'CNAME' === strtoupper( $type ) ? DNS_CNAME : DNS_TXT;

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a resolver failure must not fatal a settings screen.
		$records = @dns_get_record( $host, $constant );

		if ( ! is_array( $records ) ) {
			return array();
		}

		$out = array();

		foreach ( $records as $record ) {
			if ( 'CNAME' === strtoupper( $type ) ) {
				if ( ! empty( $record['target'] ) ) {
					$out[] = (string) $record['target'];
				}

				continue;
			}

			// See the class docblock — `entries` is the un-truncated form.
			if ( ! empty( $record['entries'] ) && is_array( $record['entries'] ) ) {
				$out[] = implode( '', array_map( 'strval', $record['entries'] ) );

				continue;
			}

			if ( ! empty( $record['txt'] ) ) {
				$out[] = (string) $record['txt'];
			}
		}

		return $out;
	}
}
