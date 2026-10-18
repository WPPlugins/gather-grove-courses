<?php
/**
 * The message registry — which plugin sends which email, suite-wide.
 *
 * @package GatherGrove\Core\Messages
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Messages;

defined( 'ABSPATH' ) || exit;

/**
 * Every plugin DECLARES the emails it sends, so the suite can answer two
 * questions no single plugin can:
 *
 *   1. **Who sends this one?** Booking sends a no-show follow-up; Pulse can run
 *      a no-show automation. A studio that switches Pulse's on must not get
 *      two emails per no-show. The owner registers the message
 *      ({@see register()}); another plugin that can send the same thing
 *      COVERS it ({@see cover()}) with an `is_active` callback. While that
 *      callback answers true, the cover sends and the owner stays quiet
 *      ({@see is_covered()}); the moment it answers false (automation paused,
 *      Pulse deactivated), the owner sends again. 🔑 **A cover counts only
 *      while active** — a registered-but-paused automation never silences the
 *      owner, so a paused automation can never leave a message unsent.
 *   2. **May I send marketing to this person right now?** A suite-wide
 *      frequency limit needs one question every sender asks
 *      ({@see marketing_allowed()}) and one report every sender files after
 *      a marketing email actually went out ({@see report_marketing_sent()}).
 *      Pulse answers both through a filter and an action; without Pulse the
 *      answer is always "yes" and the report is a no-op.
 *
 * **Hand-back.** A studio may prefer the owner's version even while a cover is
 * active ("keep Booking's no-show email, I use Pulse for other things"). The
 * key goes into {@see OPTION_HANDBACK} ({@see hand_back()}); the owner sends
 * again regardless of the cover until {@see release()} removes it. The option
 * is core-owned so neither plugin has to know the other's settings.
 *
 * **Registration timing.** Plugins register inside {@see HOOK_REGISTER}, which
 * fires ONCE, lazily, on the first read ({@see all()} / {@see get()} /
 * {@see sender()} / {@see is_covered()}). Nothing is built on a request that
 * never sends an email. The hook fires even if the first read happens before
 * `init` — a registrant whose labels are translated should therefore call
 * `__()` lazily or accept the just-in-time textdomain notice; the registry
 * itself never translates. register()/cover() calls made directly, or after
 * the hook has fired, still work: they append to the registry.
 *
 * **Ownership.** Keys are namespaced `<plugin>.<id>` (`booking.no_show_followup`)
 * and the first registrant owns a key — a later duplicate is ignored, like
 * {@see \GatherGrove\Core\Vocabulary\Vocabulary}. One cover per key (first
 * wins); a plugin may not cover its own key.
 *
 * This registry only answers questions. Each sender enforces its own answer:
 * the owner checks {@see is_covered()} before sending, the cover checks
 * {@see sender()} === itself, and a marketing sender checks
 * {@see marketing_allowed()}. See `docs/bundle-handshakes.md` §2.16.
 */
final class MessageRegistry {

	/** A message a person can be asked not to receive (promotions, newsletters, win-backs). */
	public const KIND_MARKETING = 'marketing';

	/** A message a person needs because of something they did (confirmations, receipts, reminders). */
	public const KIND_OPERATIONAL = 'operational';

	/** Action: fired once, lazily, on the first read. Plugins call register()/cover() inside it. */
	public const HOOK_REGISTER = 'gather_grove/messages/register';

	/** Option: `array<string, true>` of message keys handed back to their owner. Autoloaded. */
	public const OPTION_HANDBACK = 'gather_grove_messages_handback';

	/** Filter: `( bool $allowed, string $email, string $key, array $context )` — may this person get marketing now? */
	public const FILTER_MARKETING_ALLOWED = 'gather_grove/messages/marketing_allowed';

	/** Action: `( string $email, string $key, array $context )` — a marketing email actually went out. */
	public const ACTION_MARKETING_SENT = 'gather_grove/messages/marketing_sent';

	/**
	 * Filter: `( bool $paused )` — is the studio's marketing email paused
	 * suite-wide right now? Default false. A sender HOLDS (defers, not
	 * drops) marketing while it answers true. core 0.68.0.
	 */
	public const FILTER_MARKETING_PAUSED = 'gather_grove/messages/marketing_paused';

	/** Audience: the studio's members (clients, guests, payers). The default. core 0.69.0. */
	public const AUDIENCE_MEMBERS = 'members';

	/** Audience: the studio's own people (instructors, front desk, owners). core 0.69.0. */
	public const AUDIENCE_STAFF = 'staff';

	/**
	 * Action: `( string $key, string $what, array $by )` — the OWNER fires it
	 * after every successful write to a message it manages, from every path
	 * (its own settings screen, Pulse, Studio Voice). `$what` is
	 * 'wording' | 'enabled' | 'reset'; `$by` is `{user_id:int, source:'pulse'|'voice'|'owner'}`.
	 * core 0.69.0.
	 */
	public const ACTION_CHANGED = 'gather_grove/messages/changed';

	/**
	 * Action: `( string $key, array $sent )` — a TAGGED, non-test email went
	 * out through wp_mail(). Fired by {@see SentTracker} on `wp_mail_succeeded`.
	 * `$sent` = `{to: list<string>, cc: list<string>, user_id:int, ref:string,
	 * subject:string, provider:string, provider_message_id:string,
	 * stream:string, sent_at:string}` (see SentTracker). core 0.69.0.
	 * Since 0.75.0 `$sent` also carries `channel` ('email') and `send_group`
	 * (the tag's {@see HEADER_GROUP}, '' when the sender gave none).
	 */
	public const ACTION_SENT = 'gather_grove/messages/sent';

	/**
	 * Action: `( array $sent )` — an UNTAGGED, non-test email went out through
	 * wp_mail(): another plugin's mail, or one of WordPress's own whose tag a
	 * later filter dropped. `$sent` is ACTION_SENT's shape with `user_id` 0 and
	 * `ref` ''. Fired by {@see SentTracker}. core 0.70.0.
	 */
	public const ACTION_SENT_UNTAGGED = 'gather_grove/messages/sent_untagged';

	/**
	 * Action: `( string $key, array $failed )` — a non-test wp_mail() failed,
	 * tagged or not (`$key` is '' when not). `$failed` is ACTION_SENT's shape
	 * plus `error` (string, ≤ 255 chars: the provider's or PHPMailer's own
	 * words). `sent_at` is when it was attempted. Fired by {@see SentTracker}.
	 * core 0.70.0.
	 */
	public const ACTION_FAILED = 'gather_grove/messages/failed';

	/**
	 * Action: `( string $key, array $delivery )` — one delivery attempt on a
	 * channel that is NOT an email through wp_mail(), or an email that was
	 * deliberately not sent: an account notice written (the bell on the
	 * person's account page — Booking's "In-account"), a
	 * channel skipped and why, an account notice later read or dismissed, an
	 * SMS sent. Fired by {@see report_delivery()}, never by core itself.
	 * `$key` is '' when the reporter cannot name the message (a read of a row
	 * it no longer knows the key of). `$delivery` = `{channel: 'email'|'account'|'sms',
	 * status: 'written'|'skipped'|'read'|'dismissed'|'sent'|'failed',
	 * reason: string, user_id: int, email: string, ref: string, subject: string,
	 * send_group: string, item_id: int, plugin: string, occurred_at: string}`
	 * (see {@see report_delivery()}). core 0.75.0.
	 */
	public const ACTION_DELIVERY = 'gather_grove/messages/delivery';

	/** Channel: an email through wp_mail(). core 0.75.0. */
	public const CHANNEL_EMAIL = 'email';

	/** Channel: a notice on the person's account page on the site (Booking's "In-account"). core 0.75.0. */
	public const CHANNEL_ACCOUNT = 'account';

	/** Channel: a text message. Reserved; nothing sends one yet. core 0.75.0. */
	public const CHANNEL_SMS = 'sms';

	/** Delivery status: an account notice was written. core 0.75.0. */
	public const DELIVERY_WRITTEN = 'written';

	/** Delivery status: the channel was deliberately not used (see `reason`). core 0.75.0. */
	public const DELIVERY_SKIPPED = 'skipped';

	/** Delivery status: the person read an account notice written earlier. core 0.75.0. */
	public const DELIVERY_READ = 'read';

	/** Delivery status: the person dismissed an account notice written earlier. core 0.75.0. */
	public const DELIVERY_DISMISSED = 'dismissed';

	/** Delivery status: a non-email channel's message left (SMS). core 0.75.0. */
	public const DELIVERY_SENT = 'sent';

	/** Delivery status: a non-email channel's message did not leave (SMS). core 0.75.0. */
	public const DELIVERY_FAILED = 'failed';

	/** Skip reason: the person switched this message (or its category) off for the channel. core 0.75.0. */
	public const SKIP_CLIENT_PREFERENCE_OFF = 'client_preference_off';

	/** Skip reason: a staff member chose "don't tell the client" for this action. core 0.75.0. */
	public const SKIP_STAFF_CHOSE_SILENT = 'staff_chose_silent';

	/** Skip reason: the studio locked the channel off for this kind of message. core 0.75.0. */
	public const SKIP_STUDIO_LOCK = 'studio_lock';

	/** Skip reason: the studio's default for the channel is off and the person never chose. core 0.75.0. */
	public const SKIP_STUDIO_DEFAULT_OFF = 'studio_default_off';

	/** Skip reason: a marketing message to someone without marketing consent. core 0.75.0. */
	public const SKIP_NO_CONSENT = 'no_consent';

	/** Skip reason: the channel needs a site account or a phone number (SMS) the person does not have. core 0.75.0. */
	public const SKIP_NO_ACCOUNT = 'no_account';

	/** Skip reason: the address cannot receive mail (empty, invalid, or an RFC-reserved domain). core 0.75.0. */
	public const SKIP_UNDELIVERABLE = 'undeliverable_address';

	/** Header: the message key. Set by {@see tag()}; stripped before any send. core 0.69.0. */
	public const HEADER_MESSAGE = 'X-GG-Message';

	/** Header: the recipient's WP user id, when known. core 0.69.0. */
	public const HEADER_USER = 'X-GG-Message-User';

	/** Header: the sender's own reference (e.g. `booking:1234`), at most 60 chars. core 0.69.0. */
	public const HEADER_REF = 'X-GG-Message-Ref';

	/** Header: present on a test send, which is never announced. core 0.69.0. */
	public const HEADER_TEST = 'X-GG-Message-Test';

	/**
	 * Header: the send group — one id the sender gives every channel of ONE
	 * send (the email and its account-notice copy), so a log can show them as one
	 * row. Announced as `send_group` on ACTION_SENT / ACTION_FAILED. core 0.75.0.
	 */
	public const HEADER_GROUP = 'X-GG-Message-Group';

	/** The longest send group id. A UUID is 36 characters. core 0.75.0. */
	public const GROUP_MAX = 40;

	/** The shape every message key must have: `<plugin>.<id>`, lowercase. */
	public const KEY_PATTERN = '/^[a-z0-9_-]+\.[a-z0-9_.-]+$/';

	/**
	 * Registered messages, keyed by message key, in registration order.
	 *
	 * @var array<string, array{plugin:string, key:string, label:string, kind:string, description:string, group:string, topic:string, audience:string}>
	 */
	private static array $messages = array();

	/**
	 * Covers, keyed by message key. A cover may arrive before its owner
	 * registers, so covers live apart from messages and join at read time.
	 *
	 * @var array<string, array{plugin:string, is_active:callable, label:string, manage_url:string}>
	 */
	private static array $covers = array();

	/**
	 * Owner-declared "is this message switched on?" callbacks, keyed by
	 * message key (only keys whose registration declared one). Kept apart
	 * from {@see $messages} so the public message shape is unchanged.
	 *
	 * @var array<string, callable>
	 */
	private static array $enabled = array();

	/**
	 * Message managers, keyed by plugin slug (first per plugin wins). core 0.69.0.
	 *
	 * @var array<string, ManageableMessages>
	 */
	private static array $managers = array();

	/**
	 * The one plugin that shows managed messages to the studio, and how to
	 * link to one. First wins. core 0.69.0.
	 *
	 * @var array{plugin:string, url_for_key:callable}|null
	 */
	private static ?array $manager_ui = null;

	/**
	 * Whether HOOK_REGISTER has fired (set BEFORE firing, so a read made by a
	 * registrant inside the hook cannot fire it again).
	 *
	 * @var bool
	 */
	private static bool $fired = false;

	private function __construct() {
	}

	/**
	 * Declare the emails a plugin sends. The first registrant of a key owns it;
	 * a later registration of the same key — by anyone — is ignored. An entry
	 * with a malformed key, an empty label or an unknown kind is ignored with a
	 * `_doing_it_wrong()` notice, never a fatal.
	 *
	 * @param string                              $plugin   Registrant slug (e.g. 'booking').
	 * @param array<string, array<string, mixed>> $messages Keyed by `<plugin>.<id>`:
	 *                                                      `label` (string, required),
	 *                                                      `kind` (KIND_MARKETING|KIND_OPERATIONAL, required),
	 *                                                      `description` (string, optional),
	 *                                                      `is_enabled` (callable `(): bool`, optional,
	 *                                                      core 0.68.0 — is the owner's own send of
	 *                                                      this message switched on? See {@see is_enabled()}),
	 *                                                      `group` (string slug, optional, core 0.69.0 —
	 *                                                      e.g. bookings|marketing|forms|communities|courses;
	 *                                                      default the registrant's plugin slug),
	 *                                                      `topic` (string, optional, core 0.69.0 — a
	 *                                                      sub-heading inside the group; default ''),
	 *                                                      `audience` (AUDIENCE_MEMBERS|AUDIENCE_STAFF,
	 *                                                      optional, core 0.69.0; default members).
	 */
	public static function register( string $plugin, array $messages ): void {
		$plugin = trim( $plugin );
		if ( '' === $plugin ) {
			self::wrong( __METHOD__, 'A message registrant needs a plugin slug.' );
			return;
		}

		foreach ( $messages as $key => $def ) {
			$key = (string) $key;
			if ( ! self::valid_key( $key ) ) {
				self::wrong( __METHOD__, sprintf( 'Message key "%s" must look like "<plugin>.<id>" (lowercase).', $key ) );
				continue;
			}
			if ( ! is_array( $def ) ) {
				self::wrong( __METHOD__, sprintf( 'Message "%s" must be an array.', $key ) );
				continue;
			}

			$label = trim( is_string( $def['label'] ?? null ) ? $def['label'] : '' );
			$kind  = $def['kind'] ?? '';
			if ( '' === $label ) {
				self::wrong( __METHOD__, sprintf( 'Message "%s" needs a label.', $key ) );
				continue;
			}
			if ( self::KIND_MARKETING !== $kind && self::KIND_OPERATIONAL !== $kind ) {
				self::wrong( __METHOD__, sprintf( 'Message "%s" has an unknown kind; use "marketing" or "operational".', $key ) );
				continue;
			}
			if ( isset( self::$messages[ $key ] ) ) {
				continue;
			}

			self::$messages[ $key ] = array(
				'plugin'      => $plugin,
				'key'         => $key,
				'label'       => $label,
				'kind'        => $kind,
				'description' => is_string( $def['description'] ?? null ) ? trim( $def['description'] ) : '',
				'group'       => self::group_of( $key, $plugin, $def['group'] ?? null ),
				'topic'       => is_string( $def['topic'] ?? null ) ? trim( $def['topic'] ) : '',
				'audience'    => self::audience_of( $key, $def['audience'] ?? null ),
			);

			if ( array_key_exists( 'is_enabled', $def ) && null !== $def['is_enabled'] ) {
				if ( is_callable( $def['is_enabled'] ) ) {
					self::$enabled[ $key ] = $def['is_enabled'];
				} else {
					self::wrong( __METHOD__, sprintf( 'Message "%s" has an is_enabled that is not callable; it was ignored.', $key ) );
				}
			}
		}
	}

	/**
	 * Say "I also send <key>". While `$is_active()` answers true (evaluated at
	 * every read, never cached) and the key is not handed back, the covering
	 * plugin is the sender and the owner stays quiet.
	 *
	 * One cover per key: the first wins, later ones are ignored. A plugin may
	 * not cover its own key (rejected here when the owner is already known,
	 * and ignored at read time when the owner registers afterwards). A cover
	 * of a key nobody registers never appears and never changes anything.
	 *
	 * @param string               $plugin    The covering plugin's slug (e.g. 'pulse').
	 * @param string               $key       The message key it covers.
	 * @param callable             $is_active `(): bool` — "is my version switched on right now?".
	 * @param array<string, mixed> $args      UI: `label` (what the cover calls its version),
	 *                                        `manage_url` (where a studio switches it off).
	 */
	public static function cover( string $plugin, string $key, callable $is_active, array $args = array() ): void {
		$plugin = trim( $plugin );
		if ( '' === $plugin || ! self::valid_key( $key ) ) {
			self::wrong( __METHOD__, sprintf( 'A cover needs a plugin slug and a "<plugin>.<id>" key (got "%s").', $key ) );
			return;
		}
		if ( isset( self::$messages[ $key ] ) && self::$messages[ $key ]['plugin'] === $plugin ) {
			self::wrong( __METHOD__, sprintf( 'Plugin "%s" owns "%s" and cannot also cover it.', $plugin, $key ) );
			return;
		}
		if ( isset( self::$covers[ $key ] ) ) {
			return;
		}

		self::$covers[ $key ] = array(
			'plugin'     => $plugin,
			'is_active'  => $is_active,
			'label'      => is_string( $args['label'] ?? null ) ? trim( $args['label'] ) : '',
			'manage_url' => is_string( $args['manage_url'] ?? null ) ? trim( $args['manage_url'] ) : '',
		);
	}

	/**
	 * Every registered message, in registration order, with its cover resolved
	 * for display: `cover` is null, or `{plugin, label, manage_url, active}`
	 * where `active` is the cover's own switch (hand-back is reported
	 * separately by {@see is_handed_back()}).
	 *
	 * `group`, `topic` and `audience` (core 0.69.0) always appear, defaulted
	 * for a registration that did not declare them.
	 *
	 * @return array<string, array{plugin:string, key:string, label:string, kind:string, description:string, group:string, topic:string, audience:string, cover:?array{plugin:string, label:string, manage_url:string, active:bool}}>
	 */
	public static function all(): array {
		self::maybe_fire();
		$out = array();
		foreach ( array_keys( self::$messages ) as $key ) {
			$out[ $key ] = self::describe( $key );
		}
		return $out;
	}

	/**
	 * One registered message in the {@see all()} shape, or null when unknown.
	 *
	 * @param string $key Message key.
	 * @return array{plugin:string, key:string, label:string, kind:string, description:string, group:string, topic:string, audience:string, cover:?array{plugin:string, label:string, manage_url:string, active:bool}}|null
	 */
	public static function get( string $key ): ?array {
		self::maybe_fire();
		return isset( self::$messages[ $key ] ) ? self::describe( $key ) : null;
	}

	/**
	 * Who sends `$key` NOW: the covering plugin when its cover is active and
	 * the key is not handed back; otherwise the owner. Null for an unknown key.
	 *
	 * @param string $key Message key.
	 * @return string|null Plugin slug.
	 */
	public static function sender( string $key ): ?string {
		self::maybe_fire();
		if ( ! isset( self::$messages[ $key ] ) ) {
			return null;
		}
		$cover = self::valid_cover( $key );
		if ( null !== $cover && self::cover_active( $cover ) && ! self::is_handed_back( $key ) ) {
			return $cover['plugin'];
		}
		return self::$messages[ $key ]['plugin'];
	}

	/**
	 * True iff someone other than the owner sends `$key` right now — i.e. the
	 * OWNER must not send. False for an unknown key (nothing silences a
	 * message the registry has never heard of).
	 *
	 * @param string $key Message key.
	 */
	public static function is_covered( string $key ): bool {
		$sender = self::sender( $key );
		return null !== $sender && $sender !== self::$messages[ $key ]['plugin'];
	}

	/**
	 * Is the OWNER's own send of `$key` switched on right now (the owner's
	 * setting, e.g. Booking's automation toggle)? Answered by the `is_enabled`
	 * callable declared at {@see register()}, evaluated at every call and
	 * never cached. core 0.68.0.
	 *
	 * Null means "don't know": an unknown key, a registration that declared
	 * no `is_enabled`, or a callable that throws. A caller keeps its
	 * pre-0.68 behaviour on null.
	 *
	 * This is the owner's switch only; whether a cover sends instead is
	 * {@see sender()} / {@see is_covered()}.
	 *
	 * @param string $key Message key.
	 */
	public static function is_enabled( string $key ): ?bool {
		self::maybe_fire();
		if ( ! isset( self::$messages[ $key ], self::$enabled[ $key ] ) ) {
			return null;
		}
		try {
			return (bool) ( self::$enabled[ $key ] )();
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Is the studio's marketing email paused suite-wide right now? The
	 * promoter/marketing plugin (Pulse) answers through
	 * {@see FILTER_MARKETING_PAUSED}; without a listener the answer is false.
	 * A marketing sender that sees true should HOLD its send (defer it), not
	 * drop it. core 0.68.0.
	 */
	public static function marketing_paused(): bool {
		return (bool) apply_filters( self::FILTER_MARKETING_PAUSED, false );
	}

	/**
	 * The owning plugin says "you may manage my messages through this object"
	 * (wording, on/off, preview, test — see {@see ManageableMessages}). One
	 * manager per plugin: the first wins, a later one is ignored. core 0.69.0.
	 *
	 * The plugin slug comes from `$m->plugin()`. A manager whose `plugin()`
	 * throws or answers an empty string is rejected (false), never a fatal.
	 *
	 * @param ManageableMessages $m The owner's manager.
	 * @return bool True when this manager was accepted.
	 */
	public static function manage( ManageableMessages $m ): bool {
		try {
			$plugin = trim( (string) $m->plugin() );
		} catch ( \Throwable $e ) {
			self::wrong( __METHOD__, 'A message manager threw from plugin(); it was ignored.' );
			return false;
		}
		if ( '' === $plugin ) {
			self::wrong( __METHOD__, 'A message manager needs a plugin slug.' );
			return false;
		}
		if ( isset( self::$managers[ $plugin ] ) ) {
			return false;
		}
		self::$managers[ $plugin ] = $m;
		return true;
	}

	/**
	 * The manager of `$key`'s OWNER (the plugin that registered it), or null
	 * when the key is unknown or its owner registered no manager. core 0.69.0.
	 *
	 * 🚨 The object is the owner's own. A caller wraps every call it makes on
	 * it in `try { … } catch ( \Throwable $e )` — a broken owner must degrade
	 * to "can't manage this here", never take the caller's screen down.
	 * Null from `describe()` means the owner does not manage this key.
	 *
	 * @param string $key Message key.
	 */
	public static function manager( string $key ): ?ManageableMessages {
		self::maybe_fire();
		if ( ! isset( self::$messages[ $key ] ) ) {
			return null;
		}
		return self::$managers[ self::$messages[ $key ]['plugin'] ] ?? null;
	}

	/**
	 * The plugin that shows managed messages to the studio (Pulse → Messages)
	 * says so, with how to link to one message. First wins. core 0.69.0.
	 *
	 * @param string   $plugin      The UI plugin's slug (e.g. 'pulse').
	 * @param callable $url_for_key `( string $key ): string` — the admin URL
	 *                              that opens that message for editing.
	 */
	public static function set_manager_ui( string $plugin, callable $url_for_key ): void {
		$plugin = trim( $plugin );
		if ( '' === $plugin ) {
			self::wrong( __METHOD__, 'A message manager UI needs a plugin slug.' );
			return;
		}
		if ( null !== self::$manager_ui ) {
			return;
		}
		self::$manager_ui = array(
			'plugin'      => $plugin,
			'url_for_key' => $url_for_key,
		);
	}

	/**
	 * Where the studio edits `$key` when another plugin manages it — the
	 * owner's cue to show its own wording and on/off read-only with an
	 * "Edit in …" link. core 0.69.0.
	 *
	 * Null unless ALL hold: a manager UI is set, `$key` is registered, its
	 * owner registered a manager, and the UI's callable answers a non-empty
	 * string. A callable that throws counts as null: the owner keeps its own
	 * screen editable, which is the safe failure.
	 *
	 * @param string $key Message key.
	 */
	public static function managed_url( string $key ): ?string {
		if ( null === self::$manager_ui || null === self::manager( $key ) ) {
			return null;
		}
		try {
			$url = ( self::$manager_ui['url_for_key'] )( $key );
		} catch ( \Throwable $e ) {
			return null;
		}
		if ( ! is_string( $url ) ) {
			return null;
		}
		$url = trim( $url );
		return '' === $url ? null : $url;
	}

	/**
	 * The header lines that mark an outgoing `wp_mail()` as message `$key`,
	 * to append to the call's headers. {@see SentTracker} reads them,
	 * STRIPS them (they never reach a provider or PHPMailer), and announces
	 * the send on {@see ACTION_SENT}. core 0.69.0.
	 *
	 * A malformed key answers an empty list (the email still sends, untracked).
	 *
	 * @param string               $key Message key.
	 * @param array<string, mixed> $ctx Optional: `user_id` (int — the
	 *                                  recipient's WP user, when known), `ref`
	 *                                  (string — the sender's own reference,
	 *                                  e.g. `booking:1234`; [A-Za-z0-9:_.#/-],
	 *                                  at most 60 chars), `test` (bool — a test
	 *                                  send: stripped like the rest, never
	 *                                  announced), `group` (string — the send
	 *                                  group from {@see new_send_group()}, the
	 *                                  same id the sender passes to
	 *                                  {@see report_delivery()} for this send's
	 *                                  other channels; core 0.75.0).
	 * @return list<string> `Name: value` lines.
	 */
	public static function tag( string $key, array $ctx = array() ): array {
		if ( ! self::valid_key( $key ) ) {
			self::wrong( __METHOD__, sprintf( 'Cannot tag an email as "%s"; a key looks like "<plugin>.<id>".', $key ) );
			return array();
		}

		$lines   = array( self::HEADER_MESSAGE . ': ' . $key );
		$user_id = is_numeric( $ctx['user_id'] ?? null ) ? (int) $ctx['user_id'] : 0;
		if ( $user_id > 0 ) {
			$lines[] = self::HEADER_USER . ': ' . $user_id;
		}
		$ref = SentTracker::clean_ref( $ctx['ref'] ?? '' );
		if ( '' !== $ref ) {
			$lines[] = self::HEADER_REF . ': ' . $ref;
		}
		if ( ! empty( $ctx['test'] ) ) {
			$lines[] = self::HEADER_TEST . ': 1';
		}
		$group = self::clean_group( $ctx['group'] ?? '' );
		if ( '' !== $group ) {
			$lines[] = self::HEADER_GROUP . ': ' . $group;
		}
		return $lines;
	}

	/**
	 * A fresh send group id: one per send, shared by every channel of it
	 * (the email's {@see tag()} and each {@see report_delivery()}). core 0.75.0.
	 */
	public static function new_send_group(): string {
		if ( function_exists( 'wp_generate_uuid4' ) ) {
			return (string) wp_generate_uuid4();
		}
		return bin2hex( random_bytes( 16 ) );
	}

	/**
	 * A send group id, safe for a header and a VARCHAR(40) column:
	 * `[A-Za-z0-9-]`, at most {@see GROUP_MAX} characters. core 0.75.0.
	 *
	 * @param mixed $group Raw id.
	 */
	public static function clean_group( $group ): string {
		if ( ! is_string( $group ) ) {
			return '';
		}
		return substr( (string) preg_replace( '/[^A-Za-z0-9-]/', '', $group ), 0, self::GROUP_MAX );
	}

	/**
	 * Report one delivery attempt that core cannot see for itself — anything
	 * but an email that went through wp_mail() (that one is announced by
	 * {@see SentTracker} on ACTION_SENT / ACTION_FAILED, with the same
	 * `send_group` when the sender put it in {@see tag()}). core 0.75.0.
	 *
	 * What a reporter files, per send:
	 * - the email deliberately NOT sent → `channel` email, `status` skipped,
	 *   `reason` (one of the SKIP_* slugs, or the reporter's own slug);
	 * - an account notice written → `channel` account, `status` written,
	 *   `item_id` the reporter's row id; a copy not written → skipped + reason;
	 * - later, that notice read or dismissed → `status` read / dismissed with
	 *   the same `item_id` (and the `plugin` that wrote it) — the listener
	 *   stamps the row it already has; `send_group` is not needed.
	 *
	 * Fires {@see ACTION_DELIVERY} with a normalised payload. Ignored (with
	 * `_doing_it_wrong()`) when the channel or status is unknown, or for an
	 * email whose status is not `skipped` — an email that was attempted has
	 * exactly one announcement, core's. A malformed `$key` is reported as ''.
	 * Without a listener this is a no-op; it stores nothing.
	 *
	 * @param string               $key      Message key (`booking.reminder`), or ''.
	 * @param array<string, mixed> $delivery `channel`, `status` (required);
	 *                                       optional `reason` (slug ≤ 60),
	 *                                       `user_id`, `email`, `ref`, `subject`,
	 *                                       `send_group`, `item_id`, `plugin`
	 *                                       (default: the key's prefix),
	 *                                       `occurred_at` (UTC `Y-m-d H:i:s`;
	 *                                       default now).
	 */
	public static function report_delivery( string $key, array $delivery ): void {
		$channel = is_string( $delivery['channel'] ?? null ) ? strtolower( trim( $delivery['channel'] ) ) : '';
		$status  = is_string( $delivery['status'] ?? null ) ? strtolower( trim( $delivery['status'] ) ) : '';

		if ( ! in_array( $channel, array( self::CHANNEL_EMAIL, self::CHANNEL_ACCOUNT, self::CHANNEL_SMS ), true ) ) {
			self::wrong( __METHOD__, sprintf( 'Unknown delivery channel "%s".', $channel ) );
			return;
		}
		if ( ! in_array( $status, array( self::DELIVERY_WRITTEN, self::DELIVERY_SKIPPED, self::DELIVERY_READ, self::DELIVERY_DISMISSED, self::DELIVERY_SENT, self::DELIVERY_FAILED ), true ) ) {
			self::wrong( __METHOD__, sprintf( 'Unknown delivery status "%s".', $status ) );
			return;
		}
		if ( self::CHANNEL_EMAIL === $channel && self::DELIVERY_SKIPPED !== $status ) {
			self::wrong( __METHOD__, 'An email that was attempted is announced by core; report only a skipped one.' );
			return;
		}

		$key    = self::valid_key( $key ) ? $key : '';
		$plugin = is_string( $delivery['plugin'] ?? null ) ? strtolower( trim( $delivery['plugin'] ) ) : '';
		$plugin = (string) preg_replace( '/[^a-z0-9_-]/', '', $plugin );
		if ( '' === $plugin && '' !== $key ) {
			$plugin = (string) strstr( $key, '.', true );
		}

		$reason = is_string( $delivery['reason'] ?? null ) ? strtolower( trim( $delivery['reason'] ) ) : '';
		$reason = substr( (string) preg_replace( '/[^a-z0-9_:.-]/', '', $reason ), 0, 60 );

		$at = is_string( $delivery['occurred_at'] ?? null ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $delivery['occurred_at'] )
			? $delivery['occurred_at']
			: gmdate( 'Y-m-d H:i:s' );

		$payload = array(
			'channel'     => $channel,
			'status'      => $status,
			'reason'      => $reason,
			'user_id'     => is_numeric( $delivery['user_id'] ?? null ) ? max( 0, (int) $delivery['user_id'] ) : 0,
			'email'       => is_string( $delivery['email'] ?? null ) ? self::normalise_email( $delivery['email'] ) : '',
			'ref'         => SentTracker::clean_ref( $delivery['ref'] ?? '' ),
			'subject'     => is_scalar( $delivery['subject'] ?? null ) ? trim( (string) $delivery['subject'] ) : '',
			'send_group'  => self::clean_group( $delivery['send_group'] ?? '' ),
			'item_id'     => is_numeric( $delivery['item_id'] ?? null ) ? max( 0, (int) $delivery['item_id'] ) : 0,
			'plugin'      => substr( $plugin, 0, 40 ),
			'occurred_at' => $at,
		);

		do_action( self::ACTION_DELIVERY, $key, $payload );
	}

	/**
	 * Give `$key` back to its owner: the owner sends even while a cover is active.
	 *
	 * @param string $key Message key.
	 */
	public static function hand_back( string $key ): void {
		if ( ! self::valid_key( $key ) ) {
			return;
		}
		$keys         = self::handed_back();
		$keys[ $key ] = true;
		update_option( self::OPTION_HANDBACK, $keys, true );
	}

	/**
	 * Undo {@see hand_back()}: the cover (if active) sends again.
	 *
	 * @param string $key Message key.
	 */
	public static function release( string $key ): void {
		$keys = self::handed_back();
		if ( ! isset( $keys[ $key ] ) ) {
			return;
		}
		unset( $keys[ $key ] );
		update_option( self::OPTION_HANDBACK, $keys, true );
	}

	/**
	 * Whether `$key` has been handed back to its owner.
	 *
	 * @param string $key Message key.
	 */
	public static function is_handed_back( string $key ): bool {
		return isset( self::handed_back()[ $key ] );
	}

	/**
	 * Normalise a stored hand-back value to `array<string, true>` of well-shaped
	 * keys. Accepts the canonical map or a plain list of keys; anything else
	 * (a corrupted option, a hand-edited string) degrades to nothing handed back.
	 *
	 * @param mixed $value Raw option value.
	 * @return array<string, true>
	 */
	public static function sanitize_handback( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}
		$out = array();
		foreach ( $value as $k => $v ) {
			if ( is_int( $k ) && is_string( $v ) ) {
				$key = $v;
			} elseif ( is_string( $k ) && true === (bool) $v ) {
				$key = $k;
			} else {
				continue;
			}
			if ( self::valid_key( $key ) ) {
				$out[ $key ] = true;
			}
		}
		return $out;
	}

	/**
	 * May `$email` receive the marketing message `$key` now? Pulse answers
	 * through {@see FILTER_MARKETING_ALLOWED} (its frequency limit); without a
	 * listener the answer is always true. Operational messages never ask.
	 *
	 * @param string               $email   Recipient address (normalised: trimmed, lowercased).
	 * @param string               $key     Message key being sent.
	 * @param array<string, mixed> $context Optional: `user_id`, `scheduled_for`, anything the answerer can use.
	 */
	public static function marketing_allowed( string $email, string $key, array $context = array() ): bool {
		return (bool) apply_filters( self::FILTER_MARKETING_ALLOWED, true, self::normalise_email( $email ), $key, $context );
	}

	/**
	 * Report that a marketing email actually went out (call AFTER the send
	 * succeeds, never on an attempt), so the frequency limit counts it. A
	 * no-op without a listener.
	 *
	 * @param string               $email   Recipient address (normalised: trimmed, lowercased).
	 * @param string               $key     Message key that was sent.
	 * @param array<string, mixed> $context Optional: `user_id`, anything the listener can use.
	 */
	public static function report_marketing_sent( string $email, string $key, array $context = array() ): void {
		do_action( self::ACTION_MARKETING_SENT, self::normalise_email( $email ), $key, $context );
	}

	/**
	 * Tests only — the registry is process-static. Clears messages, covers,
	 * `is_enabled` callables, managers, the manager UI and the fired flag (the hand-back option is
	 * stored state, not registry state).
	 */
	public static function reset(): void {
		self::$messages   = array();
		self::$covers     = array();
		self::$enabled    = array();
		self::$managers   = array();
		self::$manager_ui = null;
		self::$fired      = false;
	}

	/**
	 * Fire HOOK_REGISTER once. The flag is set before firing, so a registrant
	 * that reads the registry inside the hook sees what is registered so far
	 * rather than re-entering it.
	 */
	private static function maybe_fire(): void {
		if ( self::$fired ) {
			return;
		}
		self::$fired = true;
		do_action( self::HOOK_REGISTER );
	}

	/**
	 * A message in the public shape, cover resolved.
	 *
	 * @param string $key A registered message key.
	 * @return array<string, mixed>
	 */
	private static function describe( string $key ): array {
		$message          = self::$messages[ $key ];
		$cover            = self::valid_cover( $key );
		$message['cover'] = null === $cover ? null : array(
			'plugin'     => $cover['plugin'],
			'label'      => $cover['label'],
			'manage_url' => $cover['manage_url'],
			'active'     => self::cover_active( $cover ),
		);
		return $message;
	}

	/**
	 * The cover for a registered key, unless it names the owner (an owner that
	 * registered AFTER covering its own key).
	 *
	 * @param string $key A registered message key.
	 * @return array{plugin:string, is_active:callable, label:string, manage_url:string}|null
	 */
	private static function valid_cover( string $key ): ?array {
		$cover = self::$covers[ $key ] ?? null;
		if ( null === $cover || $cover['plugin'] === self::$messages[ $key ]['plugin'] ) {
			return null;
		}
		return $cover;
	}

	/**
	 * Evaluate a cover's switch. A callback that throws counts as inactive:
	 * the owner sending is always the safe failure.
	 *
	 * @param array{is_active:callable} $cover A cover entry.
	 */
	private static function cover_active( array $cover ): bool {
		try {
			return (bool) ( $cover['is_active'] )();
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * The stored hand-back map, sanitised.
	 *
	 * @return array<string, true>
	 */
	private static function handed_back(): array {
		return self::sanitize_handback( get_option( self::OPTION_HANDBACK, array() ) );
	}

	/**
	 * A registration's group: a lowercase slug, defaulting to the plugin's.
	 *
	 * @param string $key    Message key (for the notice).
	 * @param string $plugin Registrant slug.
	 * @param mixed  $group  Declared group.
	 */
	private static function group_of( string $key, string $plugin, $group ): string {
		$fallback = strtolower( (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $plugin ) );
		if ( null === $group ) {
			return $fallback;
		}
		$clean = is_string( $group ) ? strtolower( trim( $group ) ) : '';
		if ( '' === $clean || 1 !== preg_match( '/^[a-z0-9_-]+$/', $clean ) ) {
			self::wrong( __METHOD__, sprintf( 'Message "%s" has a group that is not a lowercase slug; the plugin slug was used.', $key ) );
			return $fallback;
		}
		return $clean;
	}

	/**
	 * A registration's audience: members (default) or staff.
	 *
	 * @param string $key      Message key (for the notice).
	 * @param mixed  $audience Declared audience.
	 */
	private static function audience_of( string $key, $audience ): string {
		if ( null === $audience || self::AUDIENCE_MEMBERS === $audience ) {
			return self::AUDIENCE_MEMBERS;
		}
		if ( self::AUDIENCE_STAFF === $audience ) {
			return self::AUDIENCE_STAFF;
		}
		self::wrong( __METHOD__, sprintf( 'Message "%s" has an unknown audience; use "members" or "staff". It was read as members.', $key ) );
		return self::AUDIENCE_MEMBERS;
	}

	private static function valid_key( string $key ): bool {
		return 1 === preg_match( self::KEY_PATTERN, $key );
	}

	private static function normalise_email( string $email ): string {
		return strtolower( trim( $email ) );
	}

	private static function wrong( string $method, string $message ): void {
		if ( function_exists( '_doing_it_wrong' ) ) {
			_doing_it_wrong( esc_html( $method ), esc_html( $message ), '0.66.0' );
		}
	}
}
