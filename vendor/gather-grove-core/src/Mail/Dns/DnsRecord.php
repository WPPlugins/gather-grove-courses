<?php
/**
 * One DNS record a studio must publish.
 *
 * @package GatherGrove\Core\Mail\Dns
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Mail\Dns;

defined( 'ABSPATH' ) || exit;

/**
 * §2.2b #3–4: *"generates the exact SPF, DKIM and DMARC records the studio
 * needs"*, then either writes them or shows them and polls.
 *
 * @since 0.64.0 (Pulse 0.10.0)
 */
final class DnsRecord {

	public function __construct(
		public readonly string $type,
		public readonly string $host,
		public readonly string $value,
		public readonly string $purpose
	) {}

	/**
	 * The SPF record a provider needs on the studio's domain.
	 *
	 * 🚨 An `include:`, never a whole record to paste over theirs. A studio on
	 * Google Workspace already has an SPF record; replacing it would stop their
	 * ordinary email working — far worse than a message that does not send.
	 * Generated here, not by the provider, because it is a record about the
	 * studio's whole domain (moved from Pulse's `Onboarding::spf_record()`).
	 */
	public static function spf( string $domain, string $include_host ): self {
		return new self(
			'TXT',
			$domain,
			'v=spf1 include:' . $include_host . ' ~all',
			__( 'Tells receiving mail servers your provider may send for you. If you already have an SPF record, add only the include: part to it — do not replace it.', 'gather-grove-core' )
		);
	}

	/**
	 * Whether this record is live in DNS.
	 *
	 * 🚨 **Substring, not equality, and that is not laziness.** A studio's SPF
	 * record legitimately contains other senders — `v=spf1 include:_spf.google.com
	 * include:spf.mtasv.net ~all` is a correct record for a studio on Google
	 * Workspace and Postmark. Demanding an exact match would tell them their
	 * working configuration is broken and invite them to delete their own email.
	 *
	 * ⚠ DKIM is the exception and is compared whole: it is a key, and a partial
	 * match means a truncated key, which fails silently at the receiver.
	 */
	public function is_published( string $actual ): bool {
		$actual = trim( $actual );

		if ( '' === $actual ) {
			return false;
		}

		if ( 'TXT' === $this->type && str_starts_with( $this->value, 'v=DKIM1' ) ) {
			return $this->normalise( $actual ) === $this->normalise( $this->value );
		}

		if ( 'CNAME' === $this->type ) {
			return rtrim( strtolower( $actual ), '.' ) === rtrim( strtolower( $this->value ), '.' );
		}

		if ( str_starts_with( $this->value, 'v=spf1' ) ) {
			return $this->spf_includes_present( $actual );
		}

		return false !== strpos( $this->normalise( $actual ), $this->normalise( $this->value ) );
	}

	/**
	 * Whether every `include:` this record asks for is in the live SPF record.
	 *
	 * 🚨 **Not a substring of the whole record, which is what this used to do.**
	 * Core generates `v=spf1 include:spf.mtasv.net ~all`; a studio already on
	 * Zoho publishes `v=spf1 include:zohomail.com include:spf.mtasv.net ~all`.
	 * The generated string is *not* a substring of that — the other sender sits
	 * in the middle — so a perfectly correct record read as missing.
	 *
	 * 🔑 The check has to match what the record's own instructions say: **add
	 * the `include:` part to what you already have.** So the include tokens are
	 * what gets compared, and everything else — the mechanism, the ordering,
	 * the other senders — is the studio's business.
	 */
	private function spf_includes_present( string $actual ): bool {
		$normalised = $this->normalise( $actual );

		// Only a real SPF record can satisfy an SPF requirement; a TXT record
		// that merely mentions the host is not one.
		if ( ! str_starts_with( $normalised, 'v=spf1' ) ) {
			return false;
		}

		if ( ! preg_match_all( '/include:([^\s]+)/', $this->normalise( $this->value ), $wanted ) ) {
			return false;
		}

		foreach ( $wanted[1] as $include ) {
			if ( false === strpos( $normalised, 'include:' . $include ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * DNS providers wrap long TXT values and vary on whitespace; comparing raw
	 * strings makes a correct record read as missing.
	 */
	private function normalise( string $value ): string {
		return strtolower( (string) preg_replace( '/\s+/', ' ', trim( $value, " \t\n\r\0\x0B\"" ) ) );
	}

	/**
	 * @return array<string, string>
	 */
	public function to_array(): array {
		return array(
			'type'    => $this->type,
			'host'    => $this->host,
			'value'   => $this->value,
			'purpose' => $this->purpose,
		);
	}
}
