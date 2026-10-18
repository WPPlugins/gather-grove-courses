<?php
/**
 * Changes a member's login email — the one path every surface uses, and the
 * one event every plugin listens to (docs/member-email-change-spec.md, phase 1).
 *
 * WHY: a member's email is copied all over the suite (Booking's client row,
 * the Stripe customer, Pulse, Notion rows, invites, guest bookings…), and
 * until 0.79.0 nothing told those copies it had changed. The visible bug was
 * Stripe receipts going to the old address (Booking 1.246.1). Now:
 *
 *   - {@see apply()} is how Front Desk, admin screens (and, in phase 3, the
 *     member themselves) change an email: it validates, saves the WordPress
 *     account WITHOUT WordPress's own notice, records one audit row, sends
 *     the two Gather Grove notices (old + new address), then fires
 *     {@see EVENT} once.
 *   - {@see on_profile_update()} is the bridge: an email changed any OTHER way
 *     (wp-admin Users, a plugin calling wp_update_user() directly) fires the
 *     same event, so a subscriber never misses a change. WordPress already
 *     told the old address in that case, so the bridge sends no notice.
 *
 * Subscribers must be idempotent and must never block: an outside service
 * (Stripe, Notion, Kit) is updated with a retry, as Booking's
 * StripeCustomerSync does.
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Identity;

defined( 'ABSPATH' ) || exit;

final class EmailChange {

	/**
	 * Fires once, after the WordPress account holds the new email.
	 *
	 * do_action( EVENT, int $user_id, string $old_email, string $new_email, array $context )
	 * $context: actor_id (int), actor_role (member|front_desk|admin), source (string), changed_at (UTC Y-m-d H:i:s).
	 */
	public const EVENT = 'gather_grove/member/email_changed';

	public const ROLE_MEMBER     = 'member';
	public const ROLE_FRONT_DESK = 'front_desk';
	public const ROLE_ADMIN      = 'admin';

	/** `notify` value: tell only the new address (correcting a typo). */
	public const NOTIFY_NEW_ONLY = 'new';

	/** The bridge's source: the email changed outside apply(). */
	public const SOURCE_WP_PROFILE = 'wp_profile';

	/** Result codes. */
	public const OK          = 'ok';
	public const UNCHANGED   = 'unchanged';
	public const NO_ACCOUNT  = 'no_account';
	public const INVALID     = 'invalid';
	public const TAKEN       = 'taken';
	public const STAFF       = 'staff_account';
	public const NOT_ALLOWED = 'not_allowed';
	public const FAILED      = 'failed';

	private AccountDirectory $accounts;

	/** @var callable(int, string, string, array): mixed */
	private $notify;

	/** @var callable(array): void */
	private $log;

	/** @var array<int, true> Users apply() is saving right now — the bridge stands down for them. */
	private static array $applying = array();

	private static ?self $instance = null;

	/**
	 * @param callable|null $notify fn( int $user_id, string $old, string $new, array $context ) — defaults to EmailChangeNotice::send.
	 * @param callable|null $log    fn( array $row ) — defaults to EmailChangeLog::record.
	 */
	public function __construct( ?AccountDirectory $accounts = null, ?callable $notify = null, ?callable $log = null ) {
		$this->accounts = $accounts ?? new WpAccountDirectory();
		$this->notify   = $notify ?? array( EmailChangeNotice::class, 'send' );
		$this->log      = $log ?? array( EmailChangeLog::class, 'record' );
	}

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	/** Test seam. */
	public static function set_instance( ?self $instance ): void {
		self::$instance = $instance;
	}

	/**
	 * Wired once, from the winning core copy's bootstrap.
	 */
	public static function register_hooks(): void {
		// Early, so the event reaches plugins before their own profile_update work.
		add_action( 'profile_update', array( self::class, 'on_profile_update' ), 5, 2 );
		// The audit table is made up front, never mid-save (EmailChangeLog::maybe_install()).
		add_action( 'init', array( EmailChangeLog::class, 'maybe_install' ), 5 );
	}

	/**
	 * Change a member's login email now.
	 *
	 * @param array{actor_id?: int, actor_role?: string, source?: string, notify?: bool|string} $context
	 *        actor_role: who is acting (ROLE_*; default admin). notify: true
	 *        (default) tells the old AND new address; NOTIFY_NEW_ONLY tells only
	 *        the new one — for correcting a TYPO, where the old address may be
	 *        a stranger's and must not learn the member's real one; false sends
	 *        nothing. source: a slug for the audit row, e.g. 'booking.front_desk'.
	 * @return array{ok: bool, code: string, message: string, old_email?: string, new_email?: string}
	 */
	public static function apply( int $user_id, string $new_email, array $context = array() ): array {
		return self::instance()->change( $user_id, $new_email, $context );
	}

	/**
	 * @param array{actor_id?: int, actor_role?: string, source?: string, notify?: bool} $context
	 * @return array{ok: bool, code: string, message: string, old_email?: string, new_email?: string}
	 */
	public function change( int $user_id, string $new_email, array $context = array() ): array {
		$account = $this->accounts->get( $user_id );
		if ( null === $account ) {
			return self::refuse( self::NO_ACCOUNT, __( 'That account doesn’t exist.', 'gather-grove-core' ) );
		}

		$new_email = trim( sanitize_email( $new_email ) );
		if ( '' === $new_email || ! is_email( $new_email ) ) {
			return self::refuse( self::INVALID, __( 'That email address doesn’t look right.', 'gather-grove-core' ) );
		}

		$old_email = (string) $account['email'];
		if ( strtolower( $old_email ) === strtolower( $new_email ) ) {
			return array(
				'ok'        => true,
				'code'      => self::UNCHANGED,
				'message'   => '',
				'old_email' => $old_email,
				'new_email' => $old_email,
			);
		}

		$role = in_array( $context['actor_role'] ?? '', array( self::ROLE_MEMBER, self::ROLE_FRONT_DESK, self::ROLE_ADMIN ), true )
			? (string) $context['actor_role']
			: self::ROLE_ADMIN;

		if ( self::ROLE_ADMIN !== $role && $this->accounts->is_staff( $user_id ) ) {
			return self::refuse( self::STAFF, __( 'This is a staff account. Staff details are changed in wp-admin.', 'gather-grove-core' ) );
		}

		$owner = $this->accounts->owner_of( $new_email );
		if ( $owner > 0 && $owner !== $user_id ) {
			return self::refuse( self::TAKEN, __( 'Someone else already uses that email address.', 'gather-grove-core' ) );
		}

		/**
		 * Last word on a change before it is saved — a plugin refuses when its
		 * own records say the address belongs to someone else (Booking: another
		 * client's row). Return true to allow, or a reason (string) to refuse.
		 *
		 * @param true|string $allowed
		 * @param int         $user_id
		 * @param string      $new_email
		 * @param string      $role
		 */
		$allowed = apply_filters( 'gather_grove/member/email_change_allowed', true, $user_id, $new_email, $role );
		if ( true !== $allowed ) {
			return self::refuse( self::NOT_ALLOWED, is_string( $allowed ) && '' !== $allowed ? $allowed : __( 'That email address can’t be used for this account.', 'gather-grove-core' ) );
		}

		$ctx = array(
			'actor_id'   => (int) ( $context['actor_id'] ?? get_current_user_id() ),
			'actor_role' => $role,
			// A dotted slug like 'booking.front_desk' (sanitize_key() would drop the dot).
			'source'     => substr( (string) preg_replace( '/[^a-z0-9._-]/', '', strtolower( (string) ( $context['source'] ?? '' ) ) ), 0, 64 ),
			'changed_at' => gmdate( 'Y-m-d H:i:s' ),
		);

		self::$applying[ $user_id ] = true;
		try {
			$error = $this->accounts->set_email( $user_id, $new_email );
		} finally {
			unset( self::$applying[ $user_id ] );
		}
		if ( '' !== $error ) {
			return self::refuse( self::FAILED, __( 'The email address couldn’t be saved. Please try again.', 'gather-grove-core' ) );
		}

		( $this->log )(
			array(
				'user_id'    => $user_id,
				'old_email'  => $old_email,
				'new_email'  => $new_email,
				'actor_id'   => $ctx['actor_id'],
				'actor_role' => $role,
				'source'     => $ctx['source'],
			)
		);

		$notify = $context['notify'] ?? true;
		if ( false !== $notify ) {
			( $this->notify )( $user_id, $old_email, $new_email, $ctx + array( 'notify_old' => self::NOTIFY_NEW_ONLY !== $notify ) );
		}

		do_action( self::EVENT, $user_id, $old_email, $new_email, $ctx );

		return array(
			'ok'        => true,
			'code'      => self::OK,
			'message'   => __( 'Email address updated.', 'gather-grove-core' ),
			'old_email' => $old_email,
			'new_email' => $new_email,
		);
	}

	/**
	 * The bridge: an email changed without apply() still reaches every subscriber.
	 *
	 * @param int|string $user_id
	 * @param object     $old_data The user as it was before the save.
	 */
	public static function on_profile_update( $user_id, $old_data ): void {
		$user_id = (int) $user_id;
		if ( isset( self::$applying[ $user_id ] ) ) {
			return; // apply() fires its own event, with the real actor.
		}

		$old_email = (string) ( $old_data->user_email ?? '' );
		$user      = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User || '' === $old_email || strtolower( $old_email ) === strtolower( (string) $user->user_email ) ) {
			return;
		}

		$ctx = array(
			'actor_id'   => get_current_user_id(),
			'actor_role' => self::ROLE_ADMIN,
			'source'     => self::SOURCE_WP_PROFILE,
			'changed_at' => gmdate( 'Y-m-d H:i:s' ),
		);

		EmailChangeLog::record(
			array(
				'user_id'    => $user_id,
				'old_email'  => $old_email,
				'new_email'  => (string) $user->user_email,
				'actor_id'   => $ctx['actor_id'],
				'actor_role' => $ctx['actor_role'],
				'source'     => $ctx['source'],
			)
		);

		do_action( self::EVENT, $user_id, $old_email, (string) $user->user_email, $ctx );
	}

	/**
	 * @return array{ok: false, code: string, message: string}
	 */
	private static function refuse( string $code, string $message ): array {
		return array(
			'ok'      => false,
			'code'    => $code,
			'message' => $message,
		);
	}
}
