<?php
/**
 * How core asks what is actually in DNS.
 *
 * @package GatherGrove\Core\Mail\Dns
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Mail\Dns;

defined( 'ABSPATH' ) || exit;

/**
 * The fifth seam in this plugin, after history, cohorts, households and provider
 * HTTP — and it exists for the same reason: a test must not depend on the
 * outside world answering.
 *
 * @since 0.64.0 (Pulse 0.10.0)
 */
interface DnsLookup {

	/**
	 * The values published at a host for a record type.
	 *
	 * @param string $type `TXT` or `CNAME`.
	 * @return array<int, string> Empty when nothing resolves.
	 */
	public function values( string $host, string $type ): array;
}
