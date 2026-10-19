<?php
/**
 * Deleting a member — the check every delete button asks first, and the two events
 * every plugin listens to (member lifecycle spec §3.2, phase A4).
 *
 * WHY: a member's records live in every plugin, and until 0.82.0 each plugin
 * listened to WordPress's own `deleted_user` on its own — or not at all
 * (suite data-sync audit ID-2). Nothing could act while the account was
 * still readable, so a deleted member's Stripe subscription kept charging
 * (audit L9) and their consent refusals were lost with their user meta.
 * Now:
 *
 *   - The "before you delete" check asks every plugin what deleting this
 *     member would break or end, through {@see CHECK_FILTER} (the shape of
 *     the member-merge check: plugin, code, message — plus `severity`,
 *     `block` or `warn`). Gather
 *     Grove's own delete buttons refuse on a `block` and confirm on a
 *     `warn`. wp-admin Users cannot be stopped cleanly, so core prints the
 *     same messages on WordPress's confirmation screen ({@see render_confirmation()},
 *     spec §9 Q1 (a): warn, and let it happen).
 *   - {@see DELETING} fires on `delete_user` (and multisite's
 *     `wpmu_delete_user`), while the account and its meta can still be read.
 *     Core takes the snapshot here.
 *   - {@see DELETED} fires on `deleted_user`, with the snapshot, so a plugin
 *     that only kept a user id can still find its rows and tell an outside
 *     service.
 *
 * Both events carry the same context: actor_id, reason (admin_delete |
 * merge | erase | plugin), reassign_to, scope (account | site | network).
 * Reason `merge` means the person still exists under `reassign_to`: a
 * subscriber re-points, never anonymizes. A plugin that deletes a member
 * says why with {@see expect()} or {@see delete()}; without it the reason is
 * `admin_delete` for a signed-in person in wp-admin, `merge` when
 * `gather_grove/member/merged` named this account in the same request, and
 * `plugin` otherwise.
 *
 * Multisite: deleting a user in one site (`wp_delete_user()`) removes them
 * from that site only — the events fire with scope `site`, which is what a
 * site's own tables need. A network delete (`wpmu_delete_user()`) fires them
 * with scope `network`, once, in the site the request runs in; the plugins
 * of other sites are not loaded there, so their rows keep the member's
 * history (each site's `deleted_user` cleanup still runs where it was wired
 * network-wide). Removing a member from a site (Users → Remove) is NOT a
 * deletion: the account and every record stay, and adding them back
 * restores them, so no event fires.
 *
 * Subscribers must be idempotent and must never block the deletion: a
 * failure is logged and the deletion goes on.
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Identity;

defined( 'ABSPATH' ) || exit;

final class MemberDeletion {

	/**
	 * The "before you delete" check, a filter:
	 * ( array $entries, int $user_id, array $context ): array.
	 * Each entry: [ plugin, code, message, severity? (block|warn, default block) ].
	 */
	public const CHECK_FILTER = 'gather_grove/member/deletion_blockers';

	/**
	 * The action: do_action( DELETING, int $user_id, array $context ) — on `delete_user`;
	 * the account and its user meta are still readable.
	 */
	public const DELETING = 'gather_grove/member/deleting';

	/**
	 * The action: do_action( DELETED, int $user_id, array $snapshot, array $context ) — on
	 * `deleted_user`. $snapshot: email, display_name, first_name, last_name.
	 */
	public const DELETED = 'gather_grove/member/deleted';

	/** Who asked — the context `reason`. */
	public const REASON_ADMIN_DELETE = 'admin_delete';
	public const REASON_MERGE        = 'merge';
	public const REASON_ERASE        = 'erase';
	public const REASON_PLUGIN       = 'plugin';

	public const REASONS = array( self::REASON_ADMIN_DELETE, self::REASON_MERGE, self::REASON_ERASE, self::REASON_PLUGIN );

	/** What goes — the context `scope`. */
	public const SCOPE_ACCOUNT = 'account'; // Single site: the account is gone.
	public const SCOPE_SITE    = 'site';    // Multisite wp_delete_user(): gone from this site only.
	public const SCOPE_NETWORK = 'network'; // Multisite wpmu_delete_user(): gone from the network.

	/** An entry's severity. */
	public const BLOCK = 'block';
	public const WARN  = 'warn';

	/** @var self|null */
	private static $instance = null;

	/**
	 * Reads the snapshot: (int $user_id) => array|null.
	 *
	 * @var callable
	 */
	private $reader;

	/**
	 * Reasons a plugin declared for a coming deletion, by user id.
	 *
	 * @var array<int, array{reason: string, actor_id?: int}>
	 */
	private array $expected = array();

	/**
	 * Accounts named by `gather_grove/member/merged` this request: duplicate id => keeper id.
	 *
	 * @var array<int, int>
	 */
	private array $merged = array();

	/**
	 * Deletions in flight: user id => [ snapshot, context ].
	 *
	 * @var array<int, array{0: array, 1: array}>
	 */
	private array $pending = array();

	/** @param callable|null $reader Reads an account: (int $user_id) => array{email,display_name,first_name,last_name}|null. */
	public function __construct( ?callable $reader = null ) {
		$this->reader = $reader ?? array( self::class, 'read_account' );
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
		// Early, so a plugin's own delete_user work (priority 10) runs after
		// every subscriber has read what it needs.
		add_action( 'delete_user', array( self::class, 'on_delete_user' ), 5, 2 );
		add_action( 'wpmu_delete_user', array( self::class, 'on_wpmu_delete_user' ), 5, 1 );
		add_action( 'deleted_user', array( self::class, 'on_deleted_user' ), 5, 3 );
		add_action( 'gather_grove/member/merged', array( self::class, 'on_merged' ), 5, 2 );
		add_action( 'delete_user_form', array( self::class, 'render_confirmation' ), 10, 2 );
	}

	// ── asking ───────────────────────────────────────────────────────────────

	/**
	 * What deleting this member would break or end, from every plugin.
	 *
	 * Asking has no side effects. An entry a plugin returned malformed is
	 * dropped; one with no severity is a `block`.
	 *
	 * @param array{reason?: string, actor_id?: int, surface?: string} $context Surface: who asks, e.g. 'booking.clients', 'wp_admin.users'.
	 * @return list<array{plugin: string, code: string, message: string, severity: string}>
	 */
	public static function blockers( int $user_id, array $context = array() ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		$context += array(
			'reason'   => self::REASON_ADMIN_DELETE,
			'actor_id' => function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0,
			'surface'  => '',
		);

		/**
		 * What deleting a member would break or end. Answer about your OWN
		 * data, through your own services; never change anything here.
		 * `severity` `block` stops Gather Grove's own delete buttons; `warn`
		 * asks the person to confirm. wp-admin Users shows both and cannot
		 * stop either.
		 *
		 * @param array $entries Entries: plugin, code, message, severity (block|warn).
		 * @param int   $user_id
		 * @param array $context  reason, actor_id, surface.
		 */
		$raw = apply_filters( self::CHECK_FILTER, array(), $user_id, $context );

		return self::normalize( is_array( $raw ) ? $raw : array() );
	}

	/**
	 * Only the entries that stop a Gather Grove delete button.
	 *
	 * @param list<array{severity: string}> $entries What the check returned.
	 * @return list<array{plugin: string, code: string, message: string, severity: string}>
	 */
	public static function hard( array $entries ): array {
		return array_values( array_filter( $entries, static fn( array $b ): bool => self::BLOCK === ( $b['severity'] ?? self::BLOCK ) ) );
	}

	/**
	 * @param array $raw What the filter returned.
	 * @return list<array{plugin: string, code: string, message: string, severity: string}>
	 */
	public static function normalize( array $raw ): array {
		$out = array();
		foreach ( $raw as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$message = trim( (string) ( $entry['message'] ?? '' ) );
			if ( '' === $message ) {
				continue;
			}
			$out[] = array(
				'plugin'   => (string) ( $entry['plugin'] ?? '' ),
				'code'     => (string) ( $entry['code'] ?? '' ),
				'message'  => $message,
				'severity' => self::WARN === ( $entry['severity'] ?? '' ) ? self::WARN : self::BLOCK,
			);
		}
		return $out;
	}

	// ── deleting ─────────────────────────────────────────────────────────────

	/**
	 * Says why the next deletion of this account happens. Call it right
	 * before `wp_delete_user()` / `wpmu_delete_user()`; it lasts the request.
	 *
	 * @param string $reason One of REASONS.
	 */
	public static function expect( int $user_id, string $reason, int $actor_id = -1 ): void {
		self::instance()->declare_reason( $user_id, $reason, $actor_id );
	}

	/**
	 * Deletes a member's account with a reason, through WordPress. Asks
	 * nothing first: the caller ran the check and the person agreed.
	 *
	 * @param array{reason?: string, reassign_to?: int, actor_id?: int} $context
	 * @return bool What wp_delete_user() returned.
	 */
	public static function delete( int $user_id, array $context = array() ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		self::expect( $user_id, (string) ( $context['reason'] ?? self::REASON_ADMIN_DELETE ), (int) ( $context['actor_id'] ?? -1 ) );

		if ( ! function_exists( 'wp_delete_user' ) && defined( 'ABSPATH' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
		}
		$reassign = (int) ( $context['reassign_to'] ?? 0 );
		$deleted  = (bool) wp_delete_user( $user_id, $reassign > 0 ? $reassign : null );

		// No such account: the declared reason must not wait for a later delete.
		unset( self::instance()->expected[ $user_id ] );

		return $deleted;
	}

	public function declare_reason( int $user_id, string $reason, int $actor_id = -1 ): void {
		if ( $user_id <= 0 ) {
			return;
		}
		$row = array( 'reason' => in_array( $reason, self::REASONS, true ) ? $reason : self::REASON_PLUGIN );
		if ( $actor_id >= 0 ) {
			$row['actor_id'] = $actor_id;
		}
		$this->expected[ $user_id ] = $row;
	}

	/** `gather_grove/member/merged` ( $keeper_id, $duplicate_id ): the coming delete is a merge. */
	public static function on_merged( $keeper_id, $duplicate_id = 0 ): void {
		$self = self::instance();
		if ( (int) $duplicate_id > 0 ) {
			$self->merged[ (int) $duplicate_id ] = (int) $keeper_id;
		}
	}

	/** `delete_user` ( $id, $reassign ). */
	public static function on_delete_user( $user_id, $reassign = null ): void {
		$scope = function_exists( 'is_multisite' ) && is_multisite() ? self::SCOPE_SITE : self::SCOPE_ACCOUNT;
		self::instance()->deleting( (int) $user_id, null === $reassign ? 0 : (int) $reassign, $scope );
	}

	/** `wpmu_delete_user` ( $id ) — a network delete; no reassignment. */
	public static function on_wpmu_delete_user( $user_id ): void {
		self::instance()->deleting( (int) $user_id, 0, self::SCOPE_NETWORK );
	}

	/** `deleted_user` ( $id, $reassign, $user ). */
	public static function on_deleted_user( $user_id, $reassign = null, $user = null ): void {
		self::instance()->deleted( (int) $user_id, $user );
	}

	/**
	 * Takes the snapshot and fires DELETING once per account per request.
	 */
	public function deleting( int $user_id, int $reassign_to, string $scope ): void {
		if ( $user_id <= 0 || isset( $this->pending[ $user_id ] ) ) {
			return;
		}

		$snapshot = $this->snapshot( $user_id );
		$context  = $this->context( $user_id, $reassign_to, $scope );

		$this->pending[ $user_id ] = array( $snapshot, $context );
		unset( $this->expected[ $user_id ], $this->merged[ $user_id ] );

		/**
		 * A member is about to be deleted. Their account and user meta can
		 * still be read. Save what you need, end what must not outlive them
		 * — never stop the deletion.
		 *
		 * @param int   $user_id
		 * @param array $context actor_id, reason (admin_delete|merge|erase|plugin), reassign_to, scope (account|site|network).
		 */
		do_action( self::DELETING, $user_id, $context );
	}

	/**
	 * Fires DELETED with the snapshot taken in deleting(). A deletion core
	 * did not see begin (a direct `deleted_user`) still fires, with a
	 * snapshot from the WP_User WordPress passed.
	 *
	 * @param mixed $user The WP_User WordPress passes to `deleted_user`.
	 */
	public function deleted( int $user_id, $user = null ): void {
		if ( $user_id <= 0 ) {
			return;
		}
		if ( isset( $this->pending[ $user_id ] ) ) {
			[ $snapshot, $context ] = $this->pending[ $user_id ];
			unset( $this->pending[ $user_id ] );
		} else {
			$snapshot = self::snapshot_of( $user );
			$context  = $this->context( $user_id, 0, function_exists( 'is_multisite' ) && is_multisite() ? self::SCOPE_SITE : self::SCOPE_ACCOUNT );
			unset( $this->expected[ $user_id ], $this->merged[ $user_id ] );
		}

		/**
		 * A member was deleted. The account is gone; the snapshot is what it
		 * said a moment before.
		 *
		 * @param int   $user_id
		 * @param array $snapshot email, display_name, first_name, last_name.
		 * @param array $context  As DELETING's.
		 */
		do_action( self::DELETED, $user_id, $snapshot, $context );
	}

	/**
	 * @return array{actor_id: int, reason: string, reassign_to: int, scope: string}
	 */
	private function context( int $user_id, int $reassign_to, string $scope ): array {
		$declared = $this->expected[ $user_id ] ?? null;
		$actor    = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;

		if ( null !== $declared ) {
			$reason = $declared['reason'];
			$actor  = $declared['actor_id'] ?? $actor;
		} elseif ( isset( $this->merged[ $user_id ] ) ) {
			$reason = self::REASON_MERGE;
			if ( $reassign_to <= 0 ) {
				$reassign_to = $this->merged[ $user_id ];
			}
		} elseif ( $actor > 0 && function_exists( 'is_admin' ) && is_admin() ) {
			$reason = self::REASON_ADMIN_DELETE;
		} else {
			$reason = self::REASON_PLUGIN;
		}

		return array(
			'actor_id'    => $actor,
			'reason'      => $reason,
			'reassign_to' => max( 0, $reassign_to ),
			'scope'       => $scope,
		);
	}

	/** @return array{email: string, display_name: string, first_name: string, last_name: string} */
	private function snapshot( int $user_id ): array {
		$read = ( $this->reader )( $user_id );
		return self::shape( is_array( $read ) ? $read : array() );
	}

	/**
	 * The account as it stands — the default reader.
	 *
	 * @return array{email: string, display_name: string, first_name: string, last_name: string}|null
	 */
	public static function read_account( int $user_id ): ?array {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return null;
		}
		return array(
			'email'        => (string) $user->user_email,
			'display_name' => (string) $user->display_name,
			'first_name'   => (string) get_user_meta( $user_id, 'first_name', true ),
			'last_name'    => (string) get_user_meta( $user_id, 'last_name', true ),
		);
	}

	/**
	 * @param mixed $user A WP_User (or anything with its properties), or null.
	 * @return array{email: string, display_name: string, first_name: string, last_name: string}
	 */
	private static function snapshot_of( $user ): array {
		if ( ! is_object( $user ) ) {
			return self::shape( array() );
		}
		return self::shape(
			array(
				'email'        => $user->user_email ?? '',
				'display_name' => $user->display_name ?? '',
				'first_name'   => $user->first_name ?? '',
				'last_name'    => $user->last_name ?? '',
			)
		);
	}

	/** @return array{email: string, display_name: string, first_name: string, last_name: string} */
	private static function shape( array $raw ): array {
		return array(
			'email'        => (string) ( $raw['email'] ?? '' ),
			'display_name' => (string) ( $raw['display_name'] ?? '' ),
			'first_name'   => (string) ( $raw['first_name'] ?? '' ),
			'last_name'    => (string) ( $raw['last_name'] ?? '' ),
		);
	}

	// ── wp-admin's confirmation screen ───────────────────────────────────────

	/**
	 * `delete_user_form` ( $current_user, $user_ids ): lists what each plugin
	 * said about the accounts being deleted, above WordPress's "Confirm
	 * Deletion" button. A warning only — wp-admin offers no clean veto, and
	 * the person chose to delete (spec §9 Q1 (a)).
	 *
	 * @param mixed $current_user Unused.
	 * @param mixed $user_ids     The ids on the screen.
	 */
	public static function render_confirmation( $current_user = null, $user_ids = array() ): void {
		$rows = array();
		foreach ( (array) $user_ids as $user_id ) {
			$user_id = (int) $user_id;
			$found   = self::blockers( $user_id, array( 'surface' => 'wp_admin.users' ) );
			if ( array() !== $found ) {
				$rows[ $user_id ] = $found;
			}
		}
		if ( array() === $rows ) {
			return;
		}

		echo wp_kses_post( self::confirmation_html( $rows ) );
	}

	/**
	 * The notice, escaped. Pure apart from translation and the name lookup.
	 *
	 * @param array<int, list<array{message: string, severity: string}>> $rows User id => entries.
	 */
	public static function confirmation_html( array $rows ): string {
		$html  = '<div class="notice notice-warning inline gg-member-deletion-notice" style="margin:16px 0;padding:12px 16px;">';
		$html .= '<p><strong>' . esc_html__( 'Before you delete', 'gather-grove-core' ) . '</strong></p>';
		$html .= '<p>' . esc_html__( 'Gather Grove found things that deleting will end or lose. Deleting still goes ahead when you confirm.', 'gather-grove-core' ) . '</p>';
		$html .= '<ul style="list-style:disc;margin-left:20px;">';
		foreach ( $rows as $user_id => $entries ) {
			$name = self::label_for( (int) $user_id );
			foreach ( $entries as $b ) {
				$html .= '<li><strong>' . esc_html( $name ) . ':</strong> ' . esc_html( (string) $b['message'] ) . '</li>';
			}
		}
		$html .= '</ul></div>';

		return $html;
	}

	private static function label_for( int $user_id ): string {
		$user = function_exists( 'get_userdata' ) ? get_userdata( $user_id ) : false;
		if ( ! $user ) {
			/* translators: %d: user ID */
			return sprintf( __( 'User #%d', 'gather-grove-core' ), $user_id );
		}
		$name  = (string) ( $user->display_name ?? '' );
		$email = (string) ( $user->user_email ?? '' );
		if ( '' === $name || $name === $email ) {
			return $email;
		}
		return '' === $email ? $name : $name . ' (' . $email . ')';
	}
}
