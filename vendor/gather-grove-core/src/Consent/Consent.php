<?php
/**
 * Consent — may this Member be sent this, on this channel, for this reason?
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Consent;

defined( 'ABSPATH' ) || exit;

/**
 * The suite's single consent authority, split by **channel × purpose**.
 *
 * `pulse-spec-draft.md` §16.7 resolved this on 2026-08-19 and calls it *"the
 * cheapest decision in the spec to make now and one of the most expensive to
 * retrofit."* `messaging-channels.md` §4 specifies the same split for SMS and
 * requires that *"the two models must agree"* — so there is one implementation
 * for both channels rather than an email one and an SMS one that drift.
 *
 * ## The invariant everything else exists to protect
 *
 * 🚨 **A marketing opt-out may never gate a transactional send.** A member who
 * declines a win-back sequence still gets their class reminder, their booking
 * confirmation and their waiver link. The spec's words: *"a member silently
 * losing class reminders because they declined a promo is a support fire and an
 * angry studio owner."*
 *
 * This is enforced structurally, not by convention: {@see may_send()} reads a
 * key derived from the purpose it was asked about, so a transactional check
 * cannot read a marketing value even by mistake. {@see ConsentTest} pins it.
 *
 * ## Defaults differ by channel, deliberately
 *
 * | Channel | Transactional | Marketing | Why |
 * |---|---|---|---|
 * | `email` | allowed | **allowed** | CAN-SPAM is an opt-*out* regime: a studio may email its own members provided every marketing send carries a working unsubscribe — which {@see \GatherGrove\Core\Email\MarketingFooter} injects and does not leave to the studio. |
 * | `sms`   | allowed | **denied**  | TCPA requires prior express written consent for marketing texts, with per-message statutory damages. `messaging-channels.md` §4. Opt-in is the only safe default. |
 *
 * ⚠ A studio operating under GDPR wants email marketing to be opt-in too. That
 * is a posture, not a fact about the software, so the default is filterable via
 * `gather_grove/consent/default` — see {@see default_for()}. Flipping it is
 * safe at any time: it changes only what an *unrecorded* member resolves to,
 * and never overrides a recorded grant or withdrawal.
 *
 * ## What this class is not consulted for
 *
 * Per §16.7(c), **WordPress account mail — registration, password reset, email
 * change — is outside consent entirely.** Those are not the studio's sends to
 * suppress, and a member cannot opt out of being able to recover their account.
 * Callers must not route them through here; there is deliberately no purpose
 * constant that would let them.
 *
 * ## Storage
 *
 * 🚨 `wp_gg_members` still does not exist — the third component to hit this, after
 * `Activity\LastActivity` and Pulse Part 1 itself (`pulse-spec-draft.md`
 * §10.0.3). Storage is therefore **user meta**, behind this facade, exactly as
 * `LastActivity` does it and for the same reason: minting the Member table to
 * hold four flags would front-run an extraction `data-model.md` §6.1 defers to
 * post-2.0. When the table lands, the storage moves behind these methods and no
 * caller changes.
 */
final class Consent {

	/** Email channel. */
	public const CHANNEL_EMAIL = 'email';

	/** SMS channel. `messaging-channels.md` owns delivery; consent lives here. */
	public const CHANNEL_SMS = 'sms';

	/** Confirmations, reminders, receipts, waiver links, dunning. */
	public const PURPOSE_TRANSACTIONAL = 'transactional';

	/** Sequences, broadcasts, promotions, win-backs. */
	public const PURPOSE_MARKETING = 'marketing';

	/** Recorded when a member has actively agreed. */
	public const STATUS_GRANTED = 'granted';

	/** Recorded when a member has actively declined or unsubscribed. */
	public const STATUS_WITHDRAWN = 'withdrawn';

	/** Returned as the basis when nothing has ever been recorded. */
	public const STATUS_DEFAULT = 'default';

	/**
	 * The status `consent/changed` reports when a channel's global marketing
	 * stop is set ({@see opt_out()}). Never stored as a record's status.
	 *
	 * @since 0.84.0
	 */
	public const STATUS_OPTED_OUT = 'opted_out';

	/**
	 * Fires once, after the write, whenever a member's (or an address's)
	 * effective consent changes — never when nothing changed.
	 *
	 * Its shape: `do_action( CHANGED, int $user_id, string $channel, string $purpose, string $status, string $source, array $context )`.
	 *
	 * The arguments:
	 *
	 * - `$user_id` — the account, or **0** for an address with no account
	 *   (a guest's unsubscribe, a complaint from an address nobody holds);
	 *   `$context['email']` names it then.
	 * - `$status` ∈ `granted` | `withdrawn` | `opted_out` (the global stop).
	 * - `$source` — the provenance as recorded: 'unsubscribe_link',
	 *   'complaint:postmark', 'booking_checkout', 'admin', 'import', ….
	 * - `$context` — `from` (the effective status before: granted | withdrawn
	 *   | opted_out | default), `to` (= `$status`), `email` (the account's
	 *   address, normalized, or the guest address; '' when unknown),
	 *   `address` (the normalized address an address-only change was made
	 *   for — an email, or a phone's digits for sms; '' for an account),
	 *   `source_kind` (the source up to its first ':'), `actor_id`,
	 *   `changed_at` (UTC `Y-m-d H:i:s`).
	 *
	 * Subscribers mirror it (Booking's `marketing_opt_in`, an ESP list) and
	 * must be idempotent: a plugin that writes through `Consent` hears its own
	 * write back.
	 *
	 * @since 0.84.0
	 */
	public const CHANGED = 'gather_grove/consent/changed';

	/**
	 * Per-channel global stop. Set by an SMS STOP reply or an "unsubscribe from
	 * everything" click. Suppresses **marketing only** — see {@see may_send()}.
	 */
	private const OPT_OUT_META = '_gg_consent_optout_';

	/** Prefix for the per-(channel, purpose) record. */
	private const RECORD_META = '_gg_consent_';

	/**
	 * Wired once, from the winning core copy's bootstrap: the suppression
	 * list's table, and its listeners (provider reports, member deletion, the
	 * marketing wp_mail() net). See {@see Suppressions}.
	 *
	 * @since 0.84.0
	 */
	public static function register_hooks(): void {
		Suppressions::register_hooks();
		Reconfirm::register_hooks();
		SuppressionsCommand::register();
	}

	/**
	 * Whether a send of this kind is permitted right now.
	 *
	 * The only question a sender should ask. Resolution order:
	 *
	 * 1. Unknown channel or purpose → `false`. An unrecognised purpose is a
	 *    programming error, and the safe reading of "I don't know what this is"
	 *    is not to send it.
	 * 2. **Transactional → the global opt-out is not consulted at all.** A
	 *    member who texted STOP has stopped marketing, not their class
	 *    reminders. Only an explicit transactional withdrawal suppresses one.
	 * 3. Marketing → suppressed by the global opt-out, or by a withdrawal on
	 *    this channel, or (0.84.0) by the member's email address being on the
	 *    suppression list — an opt-out a deleted account with the same
	 *    address made, a guest's, a complaint, a permanent bounce.
	 * 4. Otherwise the channel default ({@see default_for()}).
	 *
	 * @param int    $member_id WP user ID.
	 * @param string $channel   A `CHANNEL_*` constant.
	 * @param string $purpose   A `PURPOSE_*` constant.
	 */
	public static function may_send( int $member_id, string $channel, string $purpose ): bool {
		if ( $member_id <= 0 || ! self::is_channel( $channel ) || ! self::is_purpose( $purpose ) ) {
			return false;
		}

		$status = self::status( $member_id, $channel, $purpose );

		if ( self::STATUS_WITHDRAWN === $status ) {
			return false;
		}

		// The global stop is a MARKETING stop. Reading it for a transactional
		// send is the §16.7 failure mode, so the branch is structural: this
		// line is unreachable when the purpose is transactional.
		if ( self::PURPOSE_MARKETING === $purpose && self::is_opted_out( $member_id, $channel ) ) {
			return false;
		}

		// 0.84.0: the address remembers what an account cannot. Email only —
		// core does not hold a member's phone yet (spec §9 Q4).
		if ( self::PURPOSE_MARKETING === $purpose && self::CHANNEL_EMAIL === $channel ) {
			$email = self::email_of( $member_id );
			if ( '' !== $email && Suppressions::is_suppressed( $email, $channel, $purpose ) ) {
				return false;
			}
		}

		if ( self::STATUS_GRANTED === $status ) {
			return true;
		}

		return self::default_for( $channel, $purpose );
	}

	/**
	 * Records agreement.
	 *
	 * @param int    $member_id WP user ID.
	 * @param string $channel   A `CHANNEL_*` constant.
	 * @param string $purpose   A `PURPOSE_*` constant.
	 * @param string $source    Where the agreement came from — 'booking_checkout',
	 *                          'profile', 'import', 'sms_reply'. Recorded verbatim
	 *                          and shown in the audit trail; be specific.
	 * @param bool   $person_said_yes 0.84.0. True (default) when the grant is the
	 *                          person's own act — a ticked box, their My Account
	 *                          switch, staff recording what they asked for at the
	 *                          desk. Since 0.86.0 that no longer lifts an earlier
	 *                          opt-out of their address by itself: it emails the
	 *                          person a confirmation link ({@see Reconfirm}), and
	 *                          the address comes off the list when they click it.
	 *                          **Pass false for an
	 *                          operator's assertion** — an import, a sheet — which
	 *                          records the grant but leaves the address suppressed,
	 *                          so `may_send()` keeps saying no until the person
	 *                          says yes themselves (CAN-SPAM: an opt-out is undone
	 *                          only by the recipient).
	 */
	public static function grant( int $member_id, string $channel, string $purpose, string $source = '', bool $person_said_yes = true ): bool {
		$from = self::effective( $member_id, $channel, $purpose );

		if ( ! self::write( $member_id, $channel, $purpose, self::STATUS_GRANTED, $source ) ) {
			return false;
		}

		// Granting on a channel clears that channel's global stop: the member
		// has affirmatively come back. Nothing else reverses it.
		if ( self::PURPOSE_MARKETING === $purpose && function_exists( 'delete_user_meta' ) ) {
			delete_user_meta( $member_id, self::OPT_OUT_META . $channel );
		}

		// …and their address's own opt-out (0.84.0) — not a bounce, which no
		// "yes" makes deliverable, and not on an operator's say-so. 0.86.0
		// (Rob 2026-10-18): not on this "yes" either. Only the person, from
		// that mailbox, undoes an unsubscribe or a spam report: Reconfirm sends
		// a link, and the address stays suppressed until it is clicked.
		if ( $person_said_yes && self::PURPOSE_MARKETING === $purpose && self::CHANNEL_EMAIL === $channel ) {
			$email = self::email_of( $member_id );
			if ( '' !== $email && Reconfirm::needed( $email, $channel ) ) {
				Reconfirm::request( $member_id, $email, $channel );
			}
		}

		self::announce( $member_id, $channel, $purpose, $from, self::STATUS_GRANTED, $source );

		return true;
	}

	/**
	 * Records a withdrawal — one channel, one purpose.
	 *
	 * This is the "unsubscribe from Pulse marketing email" case. For the
	 * broader "stop everything on this channel" case use {@see opt_out()}.
	 *
	 * @param int    $member_id WP user ID.
	 * @param string $channel   A `CHANNEL_*` constant.
	 * @param string $purpose   A `PURPOSE_*` constant.
	 * @param string $source    Where the withdrawal came from.
	 * @param bool   $person_said_no core#245. True (default) when the withdrawal
	 *                          is the person's own act — an unsubscribe link,
	 *                          their My Account switch, staff recording what
	 *                          they asked for. Their address goes on the
	 *                          suppression list ({@see Suppressions}) and stays
	 *                          there until they confirm a later "yes"
	 *                          ({@see Reconfirm}). **Pass false for an
	 *                          operator's assertion** — an import, a sheet:
	 *                          nobody asked the person, so
	 *                          the account's marketing record says withdrawn
	 *                          (the permissive default stays off) but the
	 *                          address is not filed as unsubscribed. Their own
	 *                          later "yes" then simply takes effect. Mirrors
	 *                          `grant()`'s `$person_said_yes`.
	 */
	public static function withdraw( int $member_id, string $channel, string $purpose, string $source = '', bool $person_said_no = true ): bool {
		$from = self::effective( $member_id, $channel, $purpose );

		if ( ! self::write( $member_id, $channel, $purpose, self::STATUS_WITHDRAWN, $source ) ) {
			return false;
		}

		// 🚨 Only the person's own "no" files their address as unsubscribed
		// (core#245). An operator's import used to land here too, and the row it
		// wrote outranked the person's own later opt-in: may_send() stayed false
		// and a recorded "yes" sent a Reconfirm email nobody expected.
		if ( $person_said_no ) {
			self::suppress_member( $member_id, $channel, $purpose, $source );
		}

		// Withdrawing under a global stop changes nothing a sender sees: the
		// effective status stays `opted_out`, and no event fires.
		self::announce( $member_id, $channel, $purpose, $from, self::effective( $member_id, $channel, $purpose ), $source );

		return true;
	}

	/**
	 * The global marketing stop for a channel — an SMS STOP reply, or the
	 * "unsubscribe from all marketing" arm of the footer's two-choice prompt
	 * (§16.7(b): unsubscribing offers *this sequence* and *all marketing*, and
	 * the global choice is honoured suite-wide rather than per-plugin).
	 *
	 * ⚠ Deliberately does **not** touch the transactional record. That is the
	 * whole point of it being a separate flag.
	 *
	 * @param int    $member_id WP user ID.
	 * @param string $channel   A `CHANNEL_*` constant.
	 * @param string $source    Where the stop came from.
	 */
	public static function opt_out( int $member_id, string $channel, string $source = '' ): bool {
		if ( $member_id <= 0 || ! self::is_channel( $channel ) ) {
			return false;
		}

		$from = self::effective( $member_id, $channel, self::PURPOSE_MARKETING );

		update_user_meta(
			$member_id,
			self::OPT_OUT_META . $channel,
			array(
				'at'     => self::now(),
				'source' => self::clean_source( $source ),
			)
		);

		// Mirror it onto the marketing record so a single read of the audit
		// trail explains the suppression without a second lookup.
		self::write( $member_id, $channel, self::PURPOSE_MARKETING, self::STATUS_WITHDRAWN, $source );

		self::suppress_member( $member_id, $channel, self::PURPOSE_MARKETING, $source );

		// ONE event for the stop, not a second one for the mirrored record.
		self::announce( $member_id, $channel, self::PURPOSE_MARKETING, $from, self::STATUS_OPTED_OUT, $source );

		return true;
	}

	/**
	 * An opt-out for an ADDRESS — a guest's unsubscribe, a provider's
	 * complaint or unsubscribe report — when the caller may not know whether
	 * an account holds it.
	 *
	 * - An account with this email → that member's {@see opt_out()}.
	 * - No account → the address goes on the suppression list
	 *   ({@see Suppressions}), and `consent/changed` fires with user 0 and
	 *   `context.email`, so a plugin holding a guest row (Booking) can follow.
	 *
	 * Idempotent: an address already opted out fires nothing.
	 *
	 * @since 0.84.0
	 *
	 * @param string $address An email address (or, for sms, a phone number).
	 * @param string $channel A `CHANNEL_*` constant.
	 * @param string $source  Where the stop came from.
	 */
	public static function opt_out_address( string $address, string $channel, string $source = '' ): bool {
		if ( ! self::is_channel( $channel ) ) {
			return false;
		}

		$normalized = Suppressions::normalize( $address, $channel );
		if ( '' === $normalized ) {
			return false;
		}

		$member_id = self::CHANNEL_EMAIL === $channel ? self::member_for_email( $normalized ) : 0;
		if ( $member_id > 0 ) {
			if ( self::STATUS_OPTED_OUT === self::effective( $member_id, $channel, self::PURPOSE_MARKETING ) ) {
				// Already stopped: the first stop's date and source are the
				// audit record, and a secondhand report must not overwrite them.
				self::suppress_member( $member_id, $channel, self::PURPOSE_MARKETING, $source );
				return true;
			}
			return self::opt_out( $member_id, $channel, $source );
		}

		if ( Suppressions::add( $normalized, $channel, Suppressions::reason_for_source( $source ), self::clean_source( $source ) ) ) {
			self::announce( 0, $channel, self::PURPOSE_MARKETING, self::STATUS_DEFAULT, self::STATUS_OPTED_OUT, $source, $normalized );
		}

		return true;
	}

	/**
	 * Whether this ADDRESS is on the suppression list for this purpose —
	 * the question for a recipient with no account (a guest client row, a
	 * form entry, an imported list). Always false for transactional.
	 *
	 * For an account holder ask {@see may_send()}, which checks this too.
	 *
	 * @since 0.84.0
	 *
	 * @param string $address An email address (or, for sms, a phone number).
	 * @param string $channel A `CHANNEL_*` constant.
	 * @param string $purpose A `PURPOSE_*` constant.
	 */
	public static function is_suppressed( string $address, string $channel = self::CHANNEL_EMAIL, string $purpose = self::PURPOSE_MARKETING ): bool {
		return Suppressions::is_suppressed( $address, $channel, $purpose );
	}

	/**
	 * {@see may_send()} for an address: the account's answer when an account
	 * holds it (email), else not suppressed and the channel default allows it.
	 * ⚠ The default for sms marketing is no, so a guest's sms marketing needs
	 * the caller's own recorded opt-in as well.
	 *
	 * @since 0.84.0
	 *
	 * @param string $address An email address (or, for sms, a phone number).
	 * @param string $channel A `CHANNEL_*` constant.
	 * @param string $purpose A `PURPOSE_*` constant.
	 */
	public static function may_send_to_address( string $address, string $channel, string $purpose ): bool {
		if ( ! self::is_channel( $channel ) || ! self::is_purpose( $purpose ) ) {
			return false;
		}

		if ( self::CHANNEL_EMAIL === $channel ) {
			$member_id = self::member_for_email( $address );
			if ( $member_id > 0 ) {
				return self::may_send( $member_id, $channel, $purpose );
			}
		}

		if ( Suppressions::is_suppressed( $address, $channel, $purpose ) ) {
			return false;
		}

		return self::default_for( $channel, $purpose );
	}

	/**
	 * Whether a channel's global marketing stop is set.
	 *
	 * @param int    $member_id WP user ID.
	 * @param string $channel   A `CHANNEL_*` constant.
	 */
	public static function is_opted_out( int $member_id, string $channel ): bool {
		if ( $member_id <= 0 || ! self::is_channel( $channel ) || ! function_exists( 'get_user_meta' ) ) {
			return false;
		}

		// ⚠ get_user_meta( ..., true ) returns '' — not null, not array() — when
		// the key is absent, and `(array) ''` is `array( '' )`, which is
		// truthy-shaped. Reading the raw value is the only correct test; the
		// cast version silently reported every member as opted out.
		$value = get_user_meta( $member_id, self::OPT_OUT_META . $channel, true );

		return is_array( $value ) && array() !== $value;
	}

	/**
	 * The recorded status, or `STATUS_DEFAULT` when nothing has been recorded.
	 *
	 * @param int    $member_id WP user ID.
	 * @param string $channel   A `CHANNEL_*` constant.
	 * @param string $purpose   A `PURPOSE_*` constant.
	 */
	public static function status( int $member_id, string $channel, string $purpose ): string {
		$record = self::record( $member_id, $channel, $purpose );

		return isset( $record['status'] ) && is_string( $record['status'] )
			? $record['status']
			: self::STATUS_DEFAULT;
	}

	/**
	 * The full audit record — status, timestamp, source, and the effective
	 * decision at the moment of the call.
	 *
	 * §16.7(d): *"the flag in force at send time is what
	 * `wp_gg_pulse_send_log` records as consent basis."* Senders call this once
	 * and store the result alongside the send, so a complaint months later can
	 * be answered with what was true when the mail left.
	 *
	 * @param int    $member_id WP user ID.
	 * @param string $channel   A `CHANNEL_*` constant.
	 * @param string $purpose   A `PURPOSE_*` constant.
	 * @return array{channel:string,purpose:string,status:string,at:?string,source:?string,permitted:bool,evaluated_at:string}
	 */
	public static function basis( int $member_id, string $channel, string $purpose ): array {
		$record = self::record( $member_id, $channel, $purpose );

		return array(
			'channel'      => $channel,
			'purpose'      => $purpose,
			'status'       => self::status( $member_id, $channel, $purpose ),
			'at'           => isset( $record['at'] ) && is_string( $record['at'] ) ? $record['at'] : null,
			'source'       => isset( $record['source'] ) && is_string( $record['source'] ) ? $record['source'] : null,
			'permitted'    => self::may_send( $member_id, $channel, $purpose ),
			'evaluated_at' => self::now(),
		);
	}

	/**
	 * The default decision for a channel and purpose when nothing is recorded.
	 *
	 * @param string $channel A `CHANNEL_*` constant.
	 * @param string $purpose A `PURPOSE_*` constant.
	 */
	public static function default_for( string $channel, string $purpose ): bool {
		// Transactional is always permitted by default on every channel: a
		// member who books a class has asked for its confirmation.
		$default = self::PURPOSE_TRANSACTIONAL === $purpose
			|| self::CHANNEL_EMAIL === $channel;

		if ( ! function_exists( 'apply_filters' ) ) {
			return $default;
		}

		/**
		 * Filters the consent default for an unrecorded member.
		 *
		 * The hook a GDPR-posture studio flips to make email marketing opt-in:
		 *
		 *     add_filter( 'gather_grove/consent/default', function ( $allow, $channel, $purpose ) {
		 *         return 'marketing' === $purpose ? false : $allow;
		 *     }, 10, 3 );
		 *
		 * ⚠ Affects only members with **no recorded decision**. A recorded
		 * grant or withdrawal always wins, so flipping this can never
		 * resurrect someone who unsubscribed.
		 *
		 * @param bool   $default Whether the send is permitted by default.
		 * @param string $channel A `CHANNEL_*` constant.
		 * @param string $purpose A `PURPOSE_*` constant.
		 */
		return (bool) apply_filters( 'gather_grove/consent/default', $default, $channel, $purpose );
	}

	/**
	 * Known channels.
	 *
	 * @return array<int, string>
	 */
	public static function channels(): array {
		return array( self::CHANNEL_EMAIL, self::CHANNEL_SMS );
	}

	/**
	 * Known purposes.
	 *
	 * @return array<int, string>
	 */
	public static function purposes(): array {
		return array( self::PURPOSE_TRANSACTIONAL, self::PURPOSE_MARKETING );
	}

	/**
	 * The member's email, lower-cased, or '' — what the suppression list keys
	 * an account's refusal on.
	 *
	 * @since 0.84.0
	 *
	 * @param int $member_id WP user ID.
	 */
	public static function email_of( int $member_id ): string {
		if ( $member_id <= 0 || ! function_exists( 'get_userdata' ) ) {
			return '';
		}
		$user = get_userdata( $member_id );
		$mail = is_object( $user ) && isset( $user->user_email ) ? (string) $user->user_email : '';
		return Suppressions::normalize( $mail, self::CHANNEL_EMAIL );
	}

	/**
	 * The user meta key of a channel's global stop — for the suppression
	 * list's one-off backfill.
	 *
	 * @since 0.84.0
	 *
	 * @param string $channel A `CHANNEL_*` constant.
	 */
	public static function stop_meta_key( string $channel ): string {
		return self::OPT_OUT_META . $channel;
	}

	/**
	 * The user meta key of a channel × purpose record — for the backfill.
	 *
	 * @since 0.84.0
	 *
	 * @param string $channel A `CHANNEL_*` constant.
	 * @param string $purpose A `PURPOSE_*` constant.
	 */
	public static function record_meta_key( string $channel, string $purpose ): string {
		return self::meta_key( $channel, $purpose );
	}

	// ---------------------------------------------------------------------
	// Internals
	// ---------------------------------------------------------------------

	/**
	 * What a sender sees: `opted_out` under a marketing stop, else the
	 * record's status (granted | withdrawn | default).
	 *
	 * @param int    $member_id WP user ID.
	 * @param string $channel   A `CHANNEL_*` constant.
	 * @param string $purpose   A `PURPOSE_*` constant.
	 */
	private static function effective( int $member_id, string $channel, string $purpose ): string {
		if ( self::PURPOSE_MARKETING === $purpose && self::is_opted_out( $member_id, $channel ) ) {
			return self::STATUS_OPTED_OUT;
		}
		return self::status( $member_id, $channel, $purpose );
	}

	/**
	 * Fires {@see CHANGED} — only when the effective status moved.
	 *
	 * @param int    $member_id WP user ID, or 0 for an address alone.
	 * @param string $channel   A `CHANNEL_*` constant.
	 * @param string $purpose   A `PURPOSE_*` constant.
	 * @param string $from      Effective status before.
	 * @param string $to        Effective status after.
	 * @param string $source    Provenance.
	 * @param string $address   The address, when there is no account.
	 */
	private static function announce( int $member_id, string $channel, string $purpose, string $from, string $to, string $source, string $address = '' ): void {
		if ( $from === $to || ! function_exists( 'do_action' ) ) {
			return;
		}

		$source = self::clean_source( $source );
		$email  = $member_id > 0 ? self::email_of( $member_id ) : ( self::CHANNEL_EMAIL === $channel ? $address : '' );
		$colon  = strpos( $source, ':' );

		do_action(
			self::CHANGED,
			$member_id,
			$channel,
			$purpose,
			$to,
			$source,
			array(
				'from'        => $from,
				'to'          => $to,
				'email'       => $email,
				'address'     => $address,
				'source_kind' => false === $colon ? $source : substr( $source, 0, $colon ),
				'actor_id'    => function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0,
				'changed_at'  => self::now(),
			)
		);
	}

	/**
	 * A member's marketing refusal, onto the suppression list by their email
	 * — so it outlives the account (spec §3.4 / §9 Q7).
	 *
	 * @param int    $member_id WP user ID.
	 * @param string $channel   A `CHANNEL_*` constant.
	 * @param string $purpose   A `PURPOSE_*` constant.
	 * @param string $source    Provenance.
	 */
	private static function suppress_member( int $member_id, string $channel, string $purpose, string $source ): void {
		if ( self::PURPOSE_MARKETING !== $purpose || self::CHANNEL_EMAIL !== $channel ) {
			return;
		}
		$email = self::email_of( $member_id );
		if ( '' !== $email ) {
			Suppressions::add( $email, $channel, Suppressions::reason_for_source( $source ), self::clean_source( $source ) );
		}
	}

	/**
	 * The account holding this email, or 0.
	 *
	 * @param string $address An email address.
	 */
	private static function member_for_email( string $address ): int {
		$address = Suppressions::normalize( $address, self::CHANNEL_EMAIL );
		if ( '' === $address || ! function_exists( 'get_user_by' ) ) {
			return 0;
		}
		$user = get_user_by( 'email', $address );
		return is_object( $user ) && isset( $user->ID ) ? (int) $user->ID : 0;
	}

	/**
	 * Persists a status record.
	 *
	 * @param int    $member_id WP user ID.
	 * @param string $channel   A `CHANNEL_*` constant.
	 * @param string $purpose   A `PURPOSE_*` constant.
	 * @param string $status    A `STATUS_*` constant.
	 * @param string $source    Free-text provenance.
	 */
	private static function write( int $member_id, string $channel, string $purpose, string $status, string $source ): bool {
		if ( $member_id <= 0 || ! self::is_channel( $channel ) || ! self::is_purpose( $purpose ) ) {
			return false;
		}

		if ( ! function_exists( 'update_user_meta' ) ) {
			return false;
		}

		update_user_meta(
			$member_id,
			self::meta_key( $channel, $purpose ),
			array(
				'status' => $status,
				'at'     => self::now(),
				'source' => self::clean_source( $source ),
			)
		);

		return true;
	}

	/**
	 * Reads a stored record.
	 *
	 * @param int    $member_id WP user ID.
	 * @param string $channel   A `CHANNEL_*` constant.
	 * @param string $purpose   A `PURPOSE_*` constant.
	 * @return array<string, mixed>
	 */
	private static function record( int $member_id, string $channel, string $purpose ): array {
		if ( $member_id <= 0 || ! self::is_channel( $channel ) || ! self::is_purpose( $purpose ) ) {
			return array();
		}

		if ( ! function_exists( 'get_user_meta' ) ) {
			return array();
		}

		// See is_opted_out() — '' is the absent case and must not become
		// array( '' ).
		$value = get_user_meta( $member_id, self::meta_key( $channel, $purpose ), true );

		return is_array( $value ) ? $value : array();
	}

	/**
	 * The meta key for a channel and purpose.
	 *
	 * Derived from the purpose being asked about, which is what makes it
	 * impossible for a transactional check to read a marketing value.
	 *
	 * @param string $channel A `CHANNEL_*` constant.
	 * @param string $purpose A `PURPOSE_*` constant.
	 */
	private static function meta_key( string $channel, string $purpose ): string {
		return self::RECORD_META . $channel . '_' . $purpose;
	}

	/**
	 * Whether a string names a channel this class knows about.
	 *
	 * @param string $channel Candidate channel.
	 */
	private static function is_channel( string $channel ): bool {
		return in_array( $channel, self::channels(), true );
	}

	/**
	 * Whether a string names a purpose this class knows about.
	 *
	 * ⚠ Returns false for anything else — including 'account'. §16.7(c) puts
	 * WordPress account mail outside consent entirely, and the way that is
	 * enforced is that there is no purpose here it could match.
	 *
	 * @param string $purpose Candidate purpose.
	 */
	private static function is_purpose( string $purpose ): bool {
		return in_array( $purpose, self::purposes(), true );
	}

	/**
	 * Provenance, trimmed and length-capped. Stored verbatim otherwise — it is
	 * an audit field, and normalising it would lose the detail that makes it
	 * useful.
	 *
	 * @param string $source Raw source string.
	 */
	private static function clean_source( string $source ): string {
		$source = trim( $source );

		// Never through the middle of a character: a half one makes the meta
		// write fail, and the decision would not be recorded at all.
		return '' === $source ? 'unspecified' : Suppressions::cut_source( $source, 191 );
	}

	/**
	 * Now, as a UTC `Y-m-d H:i:s` string — the same shape `LastActivity` uses,
	 * so timestamps across core sort against each other lexically.
	 */
	private static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}
}
