<?php
/**
 * Suppressions — addresses the studio must not market to, kept as hashes.
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Consent;

use GatherGrove\Core\Identity\MemberDeletion;
use GatherGrove\Core\Mail\Router;
use GatherGrove\Core\Mail\Webhooks\MailEvent;
use GatherGrove\Core\Support\Logger;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * The suite's suppression list (member lifecycle spec §3.5, phase A2).
 *
 * `Consent` records a member's decisions in their user meta. That has two
 * holes, and this list closes both:
 *
 * 1. **A deleted or erased member's opt-out went with their account** (audit
 *    L6b, spec §3.2 "As built"). The same address signing up again, or
 *    sitting on a guest booking row, was marketed to again.
 * 2. **People with no account** — a guest's unsubscribe, a spam complaint or
 *    a hard bounce from an address no account holds — had nowhere to be
 *    recorded that every plugin reads (CS-16).
 *
 * ## What is stored
 *
 * One row per **address hash**, channel and reason: `sha256` of the
 * normalized address ({@see normalize()}), never the address itself. Reasons:
 *
 * | Reason | Comes from | Lifted by |
 * |---|---|---|
 * | `unsubscribed` | the person's own `Consent::withdraw()` / `opt_out()` for marketing (not an operator's import since core#245), an unsubscribe link, a provider's unsubscribe, a guest's opt-out | the account holder granting marketing again (`Consent::grant()`) |
 * | `complained`   | a spam complaint | the same — an affirmative grant |
 * | `bounced`      | a permanent bounce | nothing automatic ({@see lift()} only) |
 *
 * ## 🔑 Why the hash is not keyed
 *
 * A keyed hash (HMAC with the site's salts) would be harder to reverse, but
 * the list must survive what salts do not: a site moved to a new host with
 * fresh keys (Site\KeyCanary exists because that happens), a staging copy
 * made live. A suppression that silently stops matching after a move is the
 * one failure this list exists to prevent — the opt-out must be honoured
 * forever (spec §9 Q7). So: plain `sha256(normalized address)`, as the spec
 * says. It reveals nothing to anyone who does not already hold the address.
 *
 * ## 🚨 Marketing only
 *
 * Nothing on this list ever gates a transactional send. A member who
 * unsubscribed still gets their class reminder (`pulse-spec-draft.md`
 * §16.7(a)), and {@see is_suppressed()} answers false for every purpose but
 * marketing — even for a bounce, whose transactional handling stays with the
 * sender that heard it (Pulse's own undeliverable check).
 *
 * ## It survives deletion and erasure — on purpose
 *
 * Nothing in the suite removes a row when an account is deleted or a privacy
 * erasure runs. Keeping the hash after an erase is the standard basis for a
 * suppression list under GDPR and CAN-SPAM (spec §9 Q7, decided): without it
 * the erasure would re-subscribe the person.
 *
 * @since 0.84.0
 */
final class Suppressions {

	public const REASON_UNSUBSCRIBED = 'unsubscribed';
	public const REASON_COMPLAINED   = 'complained';
	public const REASON_BOUNCED      = 'bounced';

	/** The reasons an account holder's own "yes" lifts. A bounce is not one. */
	public const OPT_OUT_REASONS = array( self::REASON_UNSUBSCRIBED, self::REASON_COMPLAINED );

	/** The list's `source` column is VARCHAR(64); a row's source is cut to fit. */
	public const SOURCE_MAX = 64;

	/** Schema version, kept in a network option so the table is made once. */
	public const SCHEMA_VERSION = '1';

	public const VERSION_OPTION = 'gather_grove_core_suppressions_schema';

	/**
	 * Fires when core refuses a marketing wp_mail() because every recipient is
	 * suppressed: do_action( SUPPRESSED_SEND, array $recipients, array $atts ).
	 */
	public const SUPPRESSED_SEND = 'gather_grove/consent/suppressed_send';

	private static ?SuppressionStore $store = null;

	/**
	 * Per-request answers, keyed "hash|channel".
	 *
	 * @var array<string, array<int, string>>
	 */
	private static array $cache = array();

	private function __construct() {}

	/**
	 * Wired once, from the winning core copy's bootstrap (via Consent).
	 */
	public static function register_hooks(): void {
		// The table is made up front, never mid-save — and on an UPDATE, because
		// the version option is read on every init, not only on activation.
		add_action( 'init', array( self::class, 'maybe_install' ), 5 );

		// A provider's permanent bounce, spam complaint or unsubscribe — heard
		// by core's own receiver (and Pulse's, which forwards to it).
		add_action( MailEvent::ACTION, array( self::class, 'on_mail_event' ), 5, 3 );

		// Before the account and its user meta go: keep the refusal as a hash.
		add_action( MemberDeletion::DELETING, array( self::class, 'on_member_deleting' ), 5, 2 );

		// The net under every marketing wp_mail(): one to a suppressed address
		// is not sent, whoever forgot to ask. Before the router (10).
		add_filter( 'pre_wp_mail', array( self::class, 'filter_pre_wp_mail' ), 5, 2 );
	}

	/**
	 * Test seam — and the way a plugin's unit tests run without a database.
	 */
	public static function use_store( ?SuppressionStore $store ): void {
		self::$store = $store;
		self::$cache = array();
	}

	public static function store(): SuppressionStore {
		if ( null === self::$store ) {
			self::$store = new DbSuppressionStore();
		}
		return self::$store;
	}

	// ---------------------------------------------------------------------
	// Addresses
	// ---------------------------------------------------------------------

	/**
	 * The address in the one form its hash is taken of, or '' when it is not
	 * an address on that channel.
	 *
	 * - **email:** trimmed and lower-cased. Nothing cleverer (no Gmail dot
	 *   folding, no `+tag` stripping): those are one provider's rules, and a
	 *   wrong fold would suppress a stranger.
	 * - **sms:** digits only (a leading `+` and `00` dropped), at least seven.
	 *   ⚠ No country code is guessed, so "+1 505 555 0100" and "505 555 0100"
	 *   are different numbers here. Core will own the member's phone in E.164
	 *   (spec §9 Q4, phase A3); until then callers pass what they hold.
	 *
	 * @param string $address An email address or phone number.
	 * @param string $channel A `Consent::CHANNEL_*` constant.
	 */
	public static function normalize( string $address, string $channel = Consent::CHANNEL_EMAIL ): string {
		$address = trim( $address );

		if ( Consent::CHANNEL_SMS === $channel ) {
			$digits = (string) preg_replace( '/\D+/', '', $address );
			if ( str_starts_with( $digits, '00' ) ) {
				$digits = substr( $digits, 2 );
			}
			return strlen( $digits ) >= 7 ? $digits : '';
		}

		if ( Consent::CHANNEL_EMAIL !== $channel ) {
			return '';
		}

		$address = strtolower( $address );
		$valid   = function_exists( 'is_email' ) ? false !== is_email( $address ) : false !== filter_var( $address, FILTER_VALIDATE_EMAIL );
		return $valid ? $address : '';
	}

	/**
	 * `sha256` of the normalized address, or '' when it is not one.
	 *
	 * @param string $address An email address or phone number.
	 * @param string $channel A `Consent::CHANNEL_*` constant.
	 */
	public static function hash( string $address, string $channel = Consent::CHANNEL_EMAIL ): string {
		$normalized = self::normalize( $address, $channel );
		return '' === $normalized ? '' : hash( 'sha256', $normalized );
	}

	// ---------------------------------------------------------------------
	// The list
	// ---------------------------------------------------------------------

	/**
	 * Puts an address on the list. True when the row is new.
	 *
	 * @param string $address An email address or phone number.
	 * @param string $channel A `Consent::CHANNEL_*` constant.
	 * @param string $reason  A `REASON_*` constant.
	 * @param string $source  Where it came from — 'unsubscribe_link',
	 *                        'complaint:postmark', 'member_deleted', a plugin
	 *                        slug. Kept with the row; the first one wins.
	 */
	public static function add( string $address, string $channel, string $reason, string $source = '' ): bool {
		$hash = self::hash( $address, $channel );
		if ( '' === $hash || ! self::is_reason( $reason ) ) {
			return false;
		}
		return self::add_hash( $hash, $channel, $reason, $source );
	}

	/**
	 * {@see add()} for a caller that holds only the hash.
	 *
	 * @param string $hash    sha256 of the normalized address.
	 * @param string $channel A `Consent::CHANNEL_*` constant.
	 * @param string $reason  A `REASON_*` constant.
	 * @param string $source  Provenance.
	 */
	public static function add_hash( string $hash, string $channel, string $reason, string $source = '' ): bool {
		if ( 1 !== preg_match( '/^[0-9a-f]{64}$/', $hash ) || ! in_array( $channel, Consent::channels(), true ) || ! self::is_reason( $reason ) ) {
			return false;
		}

		unset( self::$cache[ $hash . '|' . $channel ] );

		try {
			$source = trim( $source );
			return self::store()->insert( $hash, $channel, $reason, '' === $source ? 'unspecified' : $source );
		} catch ( Throwable $e ) {
			Logger::error( 'Could not record a suppression.', array( 'error' => $e->getMessage() ) );
			return false;
		}
	}

	/**
	 * Takes an address off the list for these reasons (default: the opt-out
	 * reasons, never a bounce). Returns how many rows went.
	 *
	 * @param string                  $address An email address or phone number.
	 * @param string                  $channel A `Consent::CHANNEL_*` constant.
	 * @param array<int, string>|null $reasons `REASON_*` constants; null = OPT_OUT_REASONS.
	 */
	public static function lift( string $address, string $channel, ?array $reasons = null ): int {
		$hash = self::hash( $address, $channel );
		if ( '' === $hash ) {
			return 0;
		}

		unset( self::$cache[ $hash . '|' . $channel ] );
		$reasons = array_values( array_filter( $reasons ?? self::OPT_OUT_REASONS, array( self::class, 'is_reason' ) ) );

		try {
			return self::store()->delete( $hash, $channel, $reasons );
		} catch ( Throwable $e ) {
			Logger::error( 'Could not lift a suppression.', array( 'error' => $e->getMessage() ) );
			return 0;
		}
	}

	/**
	 * Lifts the `unsubscribed` rows an operator's import wrote before core#245
	 * — when, and only when, each one can be shown to be that import's and
	 * nothing the person did since. Behind `wp gg consent
	 * lift-operator-suppressions` ({@see SuppressionsCommand}).
	 *
	 * The list itself cannot tell an import's row from the person's own
	 * unsubscribe: it keeps a hash, a reason and the FIRST source (a later
	 * opt-out of the same address folds into the row already there). So the
	 * operator names the import's source, exactly as it was recorded, and a
	 * member's row is lifted only if all of these hold:
	 *
	 * 1. the address's `unsubscribed` row carries that source — a row an
	 *    earlier unsubscribe, deletion or backfill wrote does not. A source
	 *    longer than the column is on the row cut short ({@see row_sources()}),
	 *    so the operator still names the FULL source, as the account's
	 *    consent history shows it;
	 * 2. the account's email-marketing record is still `withdrawn` with that
	 *    same source — an unsubscribe link, a My Account switch, a provider
	 *    report or a later "yes" all overwrite it;
	 * 3. the account has no global email stop (`opt_out()`).
	 *
	 * The account stays `withdrawn`: this only stops the address being
	 * treated as an unsubscribe, so the person's own later "yes" works. A
	 * member who said yes since keeps their row, and Reconfirm stays the way
	 * off the list for them (Rob 2026-10-18).
	 *
	 * @since core#245
	 *
	 * @param string          $source     The import's source, as recorded.
	 * @param array<int, int> $member_ids Accounts to consider.
	 * @param bool            $dry_run    True to report only.
	 * @return array{lifted: array<int, int>, skipped: array<int, string>} Member ids lifted
	 *         (or that would be), and skipped ids => why. Accounts with no such
	 *         row are left out of both.
	 */
	public static function lift_operator_rows( string $source, array $member_ids, bool $dry_run = true ): array {
		$out = array(
			'lifted'  => array(),
			'skipped' => array(),
		);

		$source = trim( $source );
		if ( ! self::is_operator_source( $source ) ) {
			return $out;
		}
		// The account's record keeps up to 191 bytes of the source; the row only
		// SOURCE_MAX. A long source is on the row cut short, so the row is
		// matched on every way that cut can have been made.
		$meta_source = self::cut_source( $source, 191 );
		$row_sources = self::row_sources( $source );
		$channel     = Consent::CHANNEL_EMAIL;

		foreach ( array_unique( array_map( 'intval', $member_ids ) ) as $member_id ) {
			$email = $member_id > 0 ? Consent::email_of( $member_id ) : '';
			$hash  = self::hash( $email, $channel );
			if ( '' === $hash ) {
				continue;
			}

			try {
				$on_row = self::store()->source( $hash, $channel, self::REASON_UNSUBSCRIBED );
			} catch ( Throwable $e ) {
				$out['skipped'][ $member_id ] = 'unreadable';
				continue;
			}

			if ( null === $on_row ) {
				continue;
			}
			if ( ! in_array( $on_row, $row_sources, true ) ) {
				$out['skipped'][ $member_id ] = 'row_has_other_source';
				continue;
			}
			if ( Consent::is_opted_out( $member_id, $channel ) ) {
				$out['skipped'][ $member_id ] = 'global_stop';
				continue;
			}

			$record = Consent::basis( $member_id, $channel, Consent::PURPOSE_MARKETING );
			if ( Consent::STATUS_WITHDRAWN !== $record['status'] || $meta_source !== (string) $record['source'] ) {
				$out['skipped'][ $member_id ] = 'changed_since';
				continue;
			}

			if ( ! $dry_run ) {
				self::lift( $email, $channel, array( self::REASON_UNSUBSCRIBED ) );
			}
			$out['lifted'][] = $member_id;
		}

		return $out;
	}

	/**
	 * A source cut to at most `$bytes` bytes, never through the middle of a
	 * character. A plain `substr()` can leave half of an em dash or an accented
	 * letter at the end; MySQL then drops or refuses the value, and what is on
	 * file no longer equals what the code thinks it wrote.
	 *
	 * @param string $source A source, already trimmed.
	 * @param int    $bytes  The most bytes to keep.
	 */
	public static function cut_source( string $source, int $bytes ): string {
		if ( strlen( $source ) <= $bytes ) {
			return $source;
		}
		if ( function_exists( 'mb_strcut' ) ) {
			return mb_strcut( $source, 0, $bytes, 'UTF-8' );
		}

		$cut = substr( $source, 0, $bytes );
		// Drop the bytes of a character the cut went through (at most three).
		$tries = 0;
		while ( $tries < 3 && '' !== $cut && 1 !== preg_match( '//u', $cut ) ) {
			$cut = substr( $cut, 0, -1 );
			++$tries;
		}
		return $cut;
	}

	/**
	 * Every form a source can have on a row of the list, whose column holds
	 * SOURCE_MAX characters: itself when it fits, otherwise cut short — at
	 * SOURCE_MAX bytes (how core has always written it), at the last whole
	 * character before that (what MySQL keeps when the byte cut splits one),
	 * or at SOURCE_MAX characters (a row written or altered outside core).
	 *
	 * Not a prefix match: "Notion" must never claim the rows of "Notion
	 * client import".
	 *
	 * @param string $source The full source, already trimmed.
	 * @return array<int, string>
	 */
	public static function row_sources( string $source ): array {
		$forms = array(
			$source,
			self::cut_source( $source, self::SOURCE_MAX ),
			substr( $source, 0, self::SOURCE_MAX ),
		);
		if ( function_exists( 'mb_substr' ) ) {
			$forms[] = mb_substr( $source, 0, self::SOURCE_MAX, 'UTF-8' );
		}
		return array_values( array_unique( array_filter( $forms, static fn ( string $form ): bool => '' !== $form ) ) );
	}

	/**
	 * Whether a source could be an operator's import, not a person's act or
	 * core's own bookkeeping. {@see lift_operator_rows()} refuses the rest.
	 *
	 * @param string $source A recorded source.
	 */
	public static function is_operator_source( string $source ): bool {
		$source = strtolower( trim( $source ) );
		if ( in_array( $source, array( '', 'unspecified', 'backfill', 'member_deleted', 'profile' ), true ) ) {
			return false;
		}
		foreach ( array( 'unsubscribe', 'complaint', 'bounce', 'reconfirm', 'sms_stop' ) as $person ) {
			if ( str_starts_with( $source, $person ) ) {
				return false;
			}
		}
		return self::REASON_UNSUBSCRIBED === self::reason_for_source( $source );
	}

	/**
	 * The reasons this address is on the list, or [] when it is not.
	 *
	 * @param string $address An email address or phone number.
	 * @param string $channel A `Consent::CHANNEL_*` constant.
	 * @return array<int, string>
	 */
	public static function reasons( string $address, string $channel = Consent::CHANNEL_EMAIL ): array {
		$hash = self::hash( $address, $channel );
		if ( '' === $hash ) {
			return array();
		}

		$key = $hash . '|' . $channel;
		if ( ! isset( self::$cache[ $key ] ) ) {
			try {
				self::$cache[ $key ] = self::store()->reasons( $hash, $channel );
			} catch ( Throwable $e ) {
				// Unknown is not "suppressed": a database hiccup must not stop
				// every marketing send. Not cached, so the next ask retries.
				Logger::warning( 'Could not read the suppression list.', array( 'error' => $e->getMessage() ) );
				return array();
			}
		}
		return self::$cache[ $key ];
	}

	/**
	 * Whether a send of this purpose to this address is suppressed.
	 *
	 * 🚨 Always false for a transactional send — see the class docblock.
	 *
	 * @param string $address An email address or phone number.
	 * @param string $channel A `Consent::CHANNEL_*` constant.
	 * @param string $purpose A `Consent::PURPOSE_*` constant.
	 */
	public static function is_suppressed( string $address, string $channel = Consent::CHANNEL_EMAIL, string $purpose = Consent::PURPOSE_MARKETING ): bool {
		if ( Consent::PURPOSE_MARKETING !== $purpose ) {
			return false;
		}
		return array() !== self::reasons( $address, $channel );
	}

	/**
	 * The reason an opt-out with this source is filed under: a spam complaint
	 * is `complained`, everything else `unsubscribed`.
	 *
	 * @param string $source Consent provenance.
	 */
	public static function reason_for_source( string $source ): string {
		$source = strtolower( $source );
		return ( str_contains( $source, 'complain' ) || str_contains( $source, 'spam' ) )
			? self::REASON_COMPLAINED
			: self::REASON_UNSUBSCRIBED;
	}

	// ---------------------------------------------------------------------
	// Install
	// ---------------------------------------------------------------------

	/**
	 * Creates the table once, and on the first run puts every opt-out already
	 * recorded in user meta on the list — so a member who unsubscribed before
	 * 0.84.0 and is deleted after it is still suppressed.
	 */
	public static function maybe_install(): void {
		if ( self::SCHEMA_VERSION === (string) self::get_network_option( self::VERSION_OPTION ) ) {
			return;
		}

		$store = self::store();
		if ( ! $store instanceof DbSuppressionStore ) {
			return;
		}

		DbSuppressionStore::install();
		$store->forget_existence();

		if ( ! $store->table_exists() ) {
			return; // Try again next request rather than record a version we don't have.
		}

		self::backfill( $store );
		self::update_network_option( self::VERSION_OPTION, self::SCHEMA_VERSION );
	}

	/**
	 * Every email marketing refusal on file, onto the list.
	 */
	private static function backfill( DbSuppressionStore $store ): void {
		try {
			$rows = $store->refusals_in_user_meta( Consent::stop_meta_key( Consent::CHANNEL_EMAIL ), Consent::record_meta_key( Consent::CHANNEL_EMAIL, Consent::PURPOSE_MARKETING ) );
		} catch ( Throwable $e ) {
			Logger::warning( 'Could not read existing opt-outs for the suppression list.', array( 'error' => $e->getMessage() ) );
			return;
		}

		foreach ( $rows as $row ) {
			$value = is_array( $row['value'] ) ? $row['value'] : array();

			if ( Consent::stop_meta_key( Consent::CHANNEL_EMAIL ) === $row['key'] ) {
				$refused = array() !== $value;
			} else {
				$refused = Consent::STATUS_WITHDRAWN === ( $value['status'] ?? '' );
			}

			if ( $refused ) {
				self::add( $row['email'], Consent::CHANNEL_EMAIL, self::reason_for_source( (string) ( $value['source'] ?? '' ) ), 'backfill' );
			}
		}
	}

	// ---------------------------------------------------------------------
	// Listeners
	// ---------------------------------------------------------------------

	/**
	 * A provider's report (`gather_grove/mail/event`).
	 *
	 * - **Permanent bounce** → `bounced`. Not an opt-out: nobody decided
	 *   anything, so consent is untouched and no `consent/changed` fires.
	 * - **Spam complaint**, or an **unsubscribe the recipient made**
	 *   (`opts_out`, set by core's normaliser only for those) → an opt-out
	 *   for the address: the account holder's `Consent::opt_out()` when an
	 *   account has it, otherwise the address alone
	 *   ({@see Consent::opt_out_address()}). Either way `consent/changed` fires
	 *   once, so Booking hears a complaint Pulse received.
	 *
	 * Idempotent: a redelivery finds the stop already set and the row already
	 * on file, and fires nothing.
	 *
	 * @param mixed $event      The normalised event.
	 * @param mixed $message_id Provider message id (unused).
	 * @param mixed $context    provider, stream.
	 */
	public static function on_mail_event( $event, $message_id = '', $context = array() ): void {
		if ( ! is_array( $event ) ) {
			return;
		}

		$recipient = (string) ( $event['recipient'] ?? '' );
		$kind      = (string) ( $event['event'] ?? '' );
		$provider  = is_array( $context ) ? sanitize_key( (string) ( $context['provider'] ?? '' ) ) : '';
		$provider  = '' === $provider ? 'provider' : $provider;

		if ( '' === self::hash( $recipient ) ) {
			return;
		}

		if ( MailEvent::BOUNCED === $kind && ! empty( $event['is_permanent'] ) ) {
			self::add( $recipient, Consent::CHANNEL_EMAIL, self::REASON_BOUNCED, 'bounce:' . $provider );
			return;
		}

		if ( empty( $event['opts_out'] ) || ! in_array( $kind, array( MailEvent::COMPLAINED, MailEvent::UNSUBSCRIBED ), true ) ) {
			return;
		}

		Consent::opt_out_address(
			$recipient,
			Consent::CHANNEL_EMAIL,
			( MailEvent::COMPLAINED === $kind ? 'complaint:' : 'unsubscribe_provider:' ) . $provider
		);
	}

	/**
	 * `gather_grove/member/deleting` — the account and its consent meta are
	 * still readable. A recorded email marketing refusal becomes a row, so the
	 * address stays suppressed after the account is gone (A4 follow-up).
	 *
	 * ⚠ For every reason, a merge included: the duplicate's address said no,
	 * and Pulse's merge carries the refusal onto the keeper separately.
	 *
	 * @param mixed $user_id The member being deleted.
	 * @param mixed $context The deletion context (unused).
	 */
	public static function on_member_deleting( $user_id, $context = array() ): void {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return;
		}

		$email = Consent::email_of( $user_id );
		if ( '' === $email ) {
			return;
		}

		$record  = Consent::basis( $user_id, Consent::CHANNEL_EMAIL, Consent::PURPOSE_MARKETING );
		$refused = Consent::is_opted_out( $user_id, Consent::CHANNEL_EMAIL ) || Consent::STATUS_WITHDRAWN === $record['status'];

		if ( $refused ) {
			self::add( $email, Consent::CHANNEL_EMAIL, self::reason_for_source( (string) $record['source'] ), 'member_deleted' );
		}
	}

	/**
	 * `pre_wp_mail` — a marketing wp_mail() (`X-GG-Purpose: marketing`, or
	 * the `gather_grove/mail/purpose` filter's answer) whose every recipient
	 * is suppressed is not sent. Returns false, which wp_mail() returns.
	 *
	 * A message with at least one deliverable recipient goes as it is: core
	 * cannot rewrite the recipients here, and marketing mail is addressed one
	 * person at a time. Senders ask {@see Consent::may_send()} /
	 * {@see is_suppressed()} first; this is the net.
	 *
	 * @param null|bool            $result Short-circuit value so far.
	 * @param array<string, mixed> $atts   wp_mail() arguments.
	 * @return null|bool
	 */
	public static function filter_pre_wp_mail( $result, $atts ) {
		if ( null !== $result || ! is_array( $atts ) ) {
			return $result;
		}

		try {
			$parsed  = Router::parse_headers( $atts['headers'] ?? array() );
			$purpose = Consent::PURPOSE_MARKETING === strtolower( (string) $parsed['purpose'] ) ? Consent::PURPOSE_MARKETING : Consent::PURPOSE_TRANSACTIONAL;
			$purpose = (string) apply_filters( Router::PURPOSE_FILTER, $purpose, $atts );

			if ( Consent::PURPOSE_MARKETING !== $purpose ) {
				return $result;
			}

			$recipients = self::recipients( $atts['to'] ?? '' );
			if ( array() === $recipients ) {
				return $result;
			}

			foreach ( $recipients as $address ) {
				if ( ! self::is_suppressed( $address ) ) {
					return $result;
				}
			}

			Logger::info( 'A marketing email to a suppressed address was not sent.', array( 'recipients' => count( $recipients ) ) );
			do_action( self::SUPPRESSED_SEND, $recipients, $atts );

			return false;
		} catch ( Throwable $e ) {
			// The net must never be the reason mail stops.
			Logger::warning( 'The suppression check on an email failed.', array( 'error' => $e->getMessage() ) );
			return $result;
		}
	}

	/**
	 * The bare addresses in a wp_mail() `to`.
	 *
	 * @param mixed $to String (comma-separated) or array, "Name <a@b>" allowed.
	 * @return array<int, string>
	 */
	public static function recipients( $to ): array {
		$list = is_array( $to ) ? $to : explode( ',', (string) $to );
		$out  = array();

		foreach ( $list as $entry ) {
			$entry = trim( (string) $entry );
			if ( preg_match( '/<([^>]+)>/', $entry, $m ) ) {
				$entry = trim( $m[1] );
			}
			if ( '' !== $entry ) {
				$out[] = $entry;
			}
		}
		return $out;
	}

	private static function is_reason( string $reason ): bool {
		return in_array( $reason, array( self::REASON_UNSUBSCRIBED, self::REASON_COMPLAINED, self::REASON_BOUNCED ), true );
	}

	/** @return mixed */
	private static function get_network_option( string $name ) {
		return function_exists( 'get_site_option' ) ? get_site_option( $name, '' ) : get_option( $name, '' );
	}

	private static function update_network_option( string $name, string $value ): void {
		if ( function_exists( 'update_site_option' ) ) {
			update_site_option( $name, $value );
		} elseif ( function_exists( 'update_option' ) ) {
			update_option( $name, $value );
		}
	}
}
