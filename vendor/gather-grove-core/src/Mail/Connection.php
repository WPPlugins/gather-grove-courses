<?php
/**
 * The site's email delivery connection, and how far through setup it is.
 *
 * @package GatherGrove\Core\Mail
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Mail;

use GatherGrove\Core\Mail\Dns\DnsRecord;
use GatherGrove\Core\Security\CredentialVault;

defined( 'ABSPATH' ) || exit;

/**
 * The connection's configuration and its verification state.
 *
 * ## Promoted from Pulse (ADR 0017 step 2)
 *
 * This is Pulse's `Transport\TransportSettings`, state machine unchanged, now
 * owned by core so every plugin's mail can go through one connection. The
 * `§` references are to Pulse's spec (`pulse-spec-draft.md`). What is new:
 *
 * - The option is core's (`gather_grove_mail_connection`). Pulse's
 *   `gg_pulse_transport` is carried over by Pulse when it adopts this (step 6);
 *   core does not read another plugin's options (ADR 0012 Decision 2).
 * - The provider key lives in `Core\Security\CredentialVault` under the
 *   `mail` owner, reached through `key()` / `save_key()` / `forget_key()`.
 *   It is never in the option.
 *
 * ## 🚨 Verification is a state, not a boolean
 *
 * §2.3 #3: *"No broadcast can be sent until a transport is configured **and**
 * verified with a live test send."* Those are three distinct things, and a
 * single `is_verified` flag would collapse them into one and lose the ability
 * to tell a studio what to do next:
 *
 * - `unconfigured` — no provider chosen.
 * - `key_saved` — a key that the provider accepted.
 * - `domain_pending` — records generated, DNS not yet resolving.
 * - `domain_verified` — the provider confirms the domain.
 * - `verified` — **a live test send has actually gone through.**
 *
 * ⚠ The last step is separate from the one before it on purpose. A verified
 * domain proves DNS; it does not prove the account can send — an SES account in
 * sandbox verifies its domain perfectly and then reaches nobody. Only a message
 * that arrives proves the path.
 *
 * @since 0.64.0 (Pulse 0.10.0)
 */
final class Connection {

	public const OPTION = 'gather_grove_mail_connection';

	/** The vault owner the provider key is stored under. */
	public const VAULT_OWNER = 'mail';

	public const STATE_UNCONFIGURED    = 'unconfigured';
	public const STATE_KEY_SAVED       = 'key_saved';
	public const STATE_DOMAIN_PENDING  = 'domain_pending';
	public const STATE_DOMAIN_VERIFIED = 'domain_verified';
	public const STATE_VERIFIED        = 'verified';

	/**
	 * @return array<string, mixed>
	 */
	public function all(): array {
		$stored = get_option( self::OPTION, array() );

		return array_merge(
			array(
				'provider'            => '',
				'domain'              => '',
				'from_email'          => '',
				'from_name'           => '',
				'state'               => self::STATE_UNCONFIGURED,
				'records'             => array(),
				'verified_at'         => '',
				'last_error'          => '',
				'last_error_at'       => '',
				'last_sent_at'        => '',
				'routing'             => false,
				'webhooks'            => array(),
				'webhooks_checked_at' => '',
				'last_reports'        => array(),
				// Which provider account the stored key sends through
				// (`server:<ID>` for Postmark) — what lets a re-saved key for
				// the SAME account keep the setup it already proved (#193).
				'sending_account'     => '',
			),
			is_array( $stored ) ? $stored : array()
		);
	}

	/**
	 * @param array<string, mixed> $changes
	 */
	public function update( array $changes ): void {
		update_option( self::OPTION, array_merge( $this->all(), $changes ), false );
	}

	public function provider_id(): string {
		return (string) $this->all()['provider'];
	}

	/**
	 * The stored key for the connected provider, or null when there is none or
	 * it cannot be decrypted (for example after an `AUTH_KEY` rotation).
	 */
	public function key(): ?string {
		$provider = $this->provider_id();

		return '' === $provider ? null : $this->vault()->get( $provider );
	}

	/**
	 * Stores a key the provider has accepted.
	 *
	 * ⚠ Callers check the key with `Provider::check_key()` first. A key the
	 * provider refused is never stored: a stored key is the claim that setup got
	 * at least that far.
	 */
	public function save_key( string $provider_id, string $api_key ): bool {
		return $this->vault()->set( $provider_id, $api_key );
	}

	public function forget_key( string $provider_id ): bool {
		return $this->vault()->delete( $provider_id );
	}

	/**
	 * 🚨 Callers must check before offering setup. Without `openssl` or
	 * `AUTH_KEY` there is nowhere safe to keep the key, and the honest answer is
	 * to say so rather than store it in plaintext.
	 */
	public function can_store_keys(): bool {
		return $this->vault()->is_available();
	}

	private function vault(): CredentialVault {
		return new CredentialVault( self::VAULT_OWNER );
	}

	public function domain(): string {
		return (string) $this->all()['domain'];
	}

	/**
	 * The name a recipient sees in their mail client.
	 *
	 * 🚨 **Blank is not "no name" — it is a bad name.** A bare address in a
	 * `From` header makes every mail client invent a display name from the
	 * local part, so `info@hudsonvalleyinterarts.org` arrives from **"Info"**.
	 * A studio never chose that and would never choose it; falling back to the
	 * site's own name is the only default that is not actively wrong.
	 *
	 * ⚠ The site name, not the plugin's idea of one. A studio that has named
	 * their WordPress install has already told us what they are called.
	 */
	public function from_name(): string {
		$name = trim( (string) $this->all()['from_name'] );

		return '' !== $name ? $name : (string) get_bloginfo( 'name' );
	}

	/**
	 * The `From` header, RFC 5322 shaped.
	 *
	 * 🚨 **The display name is quoted and stripped of control characters**, and
	 * both matter. A raw newline here is header injection — the classic way to
	 * turn a "from name" field into a Bcc — and an unescaped quote or comma
	 * silently truncates the address so the send fails with a provider error
	 * that blames the account.
	 */
	public function from_header(): string {
		$email = $this->from_email();

		if ( '' === $email ) {
			return '';
		}

		// ⚠ **Truncated at the first control character, not flattened.**
		// Replacing a newline with a space is safe — the header cannot be split
		// — but it leaves the smuggled text sitting in the display name, so a
		// studio would see `"Maple Bcc: victim@example.com"` in their own
		// settings and have no idea why. Cutting at the break keeps the part
		// somebody actually typed and discards the rest.
		$name = (string) preg_replace( '/[\r\n\t].*$/s', '', $this->from_name() );
		$name = trim( str_replace( array( '"', '\\' ), '', $name ) );

		return '' === $name ? $email : sprintf( '"%s" <%s>', $name, $email );
	}

	/**
	 * The address mail goes out as.
	 *
	 * 🚨 **Must be on the verified domain, and `admin_email` usually is not.**
	 * Postmark, SES and Brevo all refuse a From address that is neither on a
	 * verified domain nor a separately-confirmed sender — and on a dev site
	 * `admin_email` is typically a personal address or `…@localhost`. Falling
	 * straight back to it produces a rejected test send whose error blames the
	 * sender signature, which reads as a provider problem rather than a
	 * settings one.
	 *
	 * So the fallback is built from the **verified domain** when there is one,
	 * and only drops to `admin_email` when there is not.
	 */
	public function from_email(): string {
		$from = trim( (string) $this->all()['from_email'] );

		if ( '' !== $from ) {
			return $from;
		}

		$domain = $this->domain();

		return '' !== $domain
			? 'hello@' . $domain
			: (string) get_option( 'admin_email', '' );
	}

	/**
	 * Whether the From address can actually send on this setup.
	 *
	 * ⚠ Checked rather than assumed, because the failure it prevents is the
	 * single most confusing one in this flow: a correct key, correct DNS, a
	 * verified domain — and a test send refused because the address is on a
	 * different domain entirely.
	 */
	public function from_matches_domain(): bool {
		return $this->is_on_domain( $this->from_email() );
	}

	/**
	 * Whether an address sits on the sending domain.
	 *
	 * 🔑 **Used for the test RECIPIENT as well as the From address**, and that
	 * second use is the one that matters. A provider account awaiting approval
	 * may send only to its own domain — so a test to an on-domain address
	 * succeeds identically whether the account can reach the studio's members
	 * or cannot reach anybody at all. See `Onboarding::send_test()`.
	 */
	public function is_on_domain( string $email ): bool {
		$domain = strtolower( $this->domain() );
		$email  = strtolower( trim( $email ) );

		if ( '' === $domain || '' === $email || false === strpos( $email, '@' ) ) {
			return false;
		}

		return substr( $email, - ( strlen( $domain ) + 1 ) ) === '@' . $domain;
	}

	public function state(): string {
		return (string) $this->all()['state'];
	}

	public function is_verified(): bool {
		return self::STATE_VERIFIED === $this->state();
	}

	/**
	 * Whether the studio has chosen to send ALL site mail through this
	 * connection (ADR 0017 Decision 3).
	 *
	 * ⚠ Off by default, and a separate choice from finishing setup. Pulse's
	 * broadcasts use the connection as soon as it is verified; taking over
	 * every `wp_mail()` on the site is a bigger step, so the studio takes it
	 * on the card, where any SMTP plugin already sending is named.
	 */
	public function routes_all_mail(): bool {
		return (bool) filter_var( $this->all()['routing'], FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * Remembers the latest report the provider sent back for a stream.
	 *
	 * 🔑 This is the proof a webhook's CONFIGURATION cannot give: that
	 * reports actually reach the site. Postmark can hold a perfectly
	 * configured webhook whose posts a firewall or a stale cache drops.
	 *
	 * ⚠ **Throttled, but never while a report is owed.** A broadcast's opens
	 * arrive by the thousand, so a report within a minute of the last one is
	 * not written — unless the last one is older than the last send, in which
	 * case this report is the answer the health check is waiting for.
	 */
	public function note_report( string $stream, string $event, string $occurred_at ): void {
		if ( '' === $stream ) {
			return;
		}

		$all     = $this->all();
		$reports = (array) ( $all['last_reports'] ?? array() );
		$last    = (array) ( $reports[ $stream ] ?? array() );
		$now     = time();

		$last_at = isset( $last['received_at'] ) ? strtotime( (string) $last['received_at'] . ' UTC' ) : false;
		$sent_at = '' !== (string) $all['last_sent_at'] ? strtotime( (string) $all['last_sent_at'] . ' UTC' ) : false;
		$owed    = false !== $sent_at && ( false === $last_at || $last_at < $sent_at );

		if ( false !== $last_at && ( $now - $last_at ) < MINUTE_IN_SECONDS && ! $owed ) {
			return;
		}

		$reports[ $stream ] = array(
			'event'       => $event,
			'occurred_at' => $occurred_at,
			'received_at' => gmdate( 'Y-m-d H:i:s', $now ),
		);

		$this->update( array( 'last_reports' => $reports ) );
	}

	/**
	 * The DNS records the studio must publish.
	 *
	 * @return array<int, DnsRecord>
	 */
	public function records(): array {
		$out = array();

		foreach ( (array) $this->all()['records'] as $row ) {
			if ( ! is_array( $row ) || empty( $row['type'] ) ) {
				continue;
			}

			$out[] = new DnsRecord(
				(string) $row['type'],
				(string) ( $row['host'] ?? '' ),
				(string) ( $row['value'] ?? '' ),
				(string) ( $row['purpose'] ?? '' )
			);
		}

		return $out;
	}

	/**
	 * @param array<int, DnsRecord> $records
	 */
	public function store_records( array $records ): void {
		$this->update(
			array(
				'records' => array_map( static fn( DnsRecord $r ): array => $r->to_array(), $records ),
			)
		);
	}

	/**
	 * Discards the proof a live test send gave, keeping the proof DNS gave.
	 *
	 * ⚠ Never resets to `verified`: changing who the mail comes from
	 * invalidates a previous test send, because the path that was proven is not
	 * the path that would now be used.
	 *
	 * 🚨 **But it must not reset to `key_saved` either, which is what it used
	 * to do.** `SendingScreen::render_test_step()` returns early on
	 * `key_saved`, so saving a new From address showed *"Send one more test,
	 * since the address changed"* and, in the same request, removed the button
	 * that sends one. Every studio that edited their sending address after
	 * finishing setup hit a dead end, and the only way out was to re-run the
	 * domain Check — which is not something the screen suggests.
	 *
	 * 🔑 `domain_verified` is the truthful state: the DNS is untouched and the
	 * provider still holds the domain verified. Its own `explain()` string is
	 * already *"Your domain is verified. One test email left to prove the whole
	 * path works."* — word for word what the operator was being told, while the
	 * code put them somewhere that contradicted it.
	 */
	public function invalidate_verification(): void {
		$this->update(
			array(
				'state'       => self::STATE_DOMAIN_VERIFIED,
				'verified_at' => '',
			)
		);
	}

	/**
	 * A plain-language description of where setup has got to.
	 */
	public static function explain( string $state ): string {
		switch ( $state ) {
			case self::STATE_KEY_SAVED:
				return __( 'Connected, but your sending domain is not set up yet.', 'gather-grove-core' );
			case self::STATE_DOMAIN_PENDING:
				return __( 'Waiting for your DNS records to go live. This usually takes a few minutes.', 'gather-grove-core' );
			case self::STATE_DOMAIN_VERIFIED:
				return __( 'Your domain is verified. One test email left to prove the whole path works.', 'gather-grove-core' );
			case self::STATE_VERIFIED:
				return __( 'Ready to send.', 'gather-grove-core' );
			default:
				return __( 'No sending provider connected yet.', 'gather-grove-core' );
		}
	}
}
