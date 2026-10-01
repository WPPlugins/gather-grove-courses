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
	 * Per-channel global stop. Set by an SMS STOP reply or an "unsubscribe from
	 * everything" click. Suppresses **marketing only** — see {@see may_send()}.
	 */
	private const OPT_OUT_META = '_gg_consent_optout_';

	/** Prefix for the per-(channel, purpose) record. */
	private const RECORD_META = '_gg_consent_';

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
	 *    this channel.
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
	 */
	public static function grant( int $member_id, string $channel, string $purpose, string $source = '' ): bool {
		if ( ! self::write( $member_id, $channel, $purpose, self::STATUS_GRANTED, $source ) ) {
			return false;
		}

		// Granting on a channel clears that channel's global stop: the member
		// has affirmatively come back. Nothing else reverses it.
		if ( self::PURPOSE_MARKETING === $purpose && function_exists( 'delete_user_meta' ) ) {
			delete_user_meta( $member_id, self::OPT_OUT_META . $channel );
		}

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
	 */
	public static function withdraw( int $member_id, string $channel, string $purpose, string $source = '' ): bool {
		return self::write( $member_id, $channel, $purpose, self::STATUS_WITHDRAWN, $source );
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

		return true;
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

	// ---------------------------------------------------------------------
	// Internals
	// ---------------------------------------------------------------------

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

		return '' === $source ? 'unspecified' : substr( $source, 0, 191 );
	}

	/**
	 * Now, as a UTC `Y-m-d H:i:s` string — the same shape `LastActivity` uses,
	 * so timestamps across core sort against each other lexically.
	 */
	private static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}
}
