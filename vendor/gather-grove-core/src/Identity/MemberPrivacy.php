<?php
/**
 * One "Gather Grove" exporter and eraser for WordPress's privacy tools.
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Identity;

defined( 'ABSPATH' ) || exit;

/**
 * Export and erase a member across the suite (member lifecycle spec §3.4,
 * phase A6; audit ID-5, ID-14).
 *
 * WordPress's Tools → Export / Erase Personal Data hand every exporter an
 * EMAIL. A member who changed their email, or a guest booked under an old
 * address, cannot be found that way (audit ID-2), and five plugins had no
 * exporter or eraser at all. This registers one of each and turns the email
 * into "who": {@see who()}.
 *
 * ## Who
 *
 * - `user_id`: the account whose CURRENT email is the requested one, or 0.
 *   🚨 Never an account found by an OLD address: after a typo fix the old
 *   address may be a stranger's (`EmailChange::NOTIFY_NEW_ONLY`), and that
 *   stranger must not be able to export or erase someone else's account.
 * - `emails`: the requested address plus, for an account, every address it
 *   has had (`EmailChangeLog`), lower-cased, unique. For data ON the site:
 *   a row filed under a past address was this member's.
 * - `confirmed_emails`: only the requested address, which WordPress made the
 *   person confirm (for an account that is its current email). 🚨 **Outside
 *   services keyed by address (Mailchimp, Kit, Notion) use THIS list, never
 *   `emails`:** a past address may have been a typo, and permanently
 *   deleting a stranger's Mailchimp contact is not ours to do.
 * - Anything a plugin adds through {@see FILTER_WHO} (Booking: its client
 *   row ids).
 *
 * ## Plugins
 *
 * - Export: add WordPress-shaped items (`group_id`, `group_label`,
 *   `item_id`, `data`) to `$result['data']` on {@see FILTER_EXPORT}; set
 *   `done` false while you have more pages.
 * - Erase: on {@see FILTER_ERASE} set `items_removed` / `items_retained`
 *   (true when anything was), add plain-text `messages`, set `done` false
 *   while you have more pages. **Anonymize** what the books need (bookings,
 *   payments, invoices keep amounts and dates, lose name, email, phone and
 *   notes) and **delete** the rest (spec §9 Q2). Never remove the
 *   suppression list (Q7): it is how the person stays unsubscribed.
 * - When the last page is done, {@see EVENT_ERASED} fires once.
 *
 * Plugins that already registered their own WordPress exporter may keep it
 * until they move onto this one; both run.
 *
 * @since 0.88.0
 */
final class MemberPrivacy {

	public const KEY = 'gather-grove';

	/** Filter: `( array $who, string $email )` — add ids your plugin keys on. */
	public const FILTER_WHO = 'gather_grove/member/who';

	/** Filter: `( array $result{data, done}, array $who, int $page )`. */
	public const FILTER_EXPORT = 'gather_grove/member/export';

	/** Filter: `( array $result{items_removed, items_retained, messages, done}, array $who, array $context )`. */
	public const FILTER_ERASE = 'gather_grove/member/erase';

	/** Action: `( array $who, array $context )`, once, after the last page. */
	public const EVENT_ERASED = 'gather_grove/member/erased';

	/**
	 * Test seam: `fn( int $user_id ): array` of EmailChangeLog-shaped rows.
	 *
	 * @var callable|null
	 */
	private static $history = null;

	/**
	 * Messages noted by `member/erased` subscribers, while it runs.
	 *
	 * @var string[]|null
	 */
	private static $notes = null;

	private function __construct() {}

	/**
	 * Swap where the email history comes from (tests); null restores the log.
	 *
	 * @param callable|null $history `fn( int $user_id ): array`.
	 * @return void
	 */
	public static function use_history( ?callable $history ): void {
		self::$history = $history;
	}

	/**
	 * @return void
	 */
	public static function register_hooks(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'register_exporter' ), 10, 1 );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'register_eraser' ), 10, 1 );
		add_filter( self::FILTER_EXPORT, array( self::class, 'core_export' ), 5, 2 );
		add_filter( self::FILTER_ERASE, array( self::class, 'core_erase' ), 5, 2 );
	}

	/**
	 * Core's own rows: the devices that get push notifications (audit §1.1:
	 * "PWA push subscriptions not erased"). Interactive progress has its own
	 * exporter ({@see \GatherGrove\Core\Interactive\StateStore}).
	 *
	 * @param mixed                $result The running result.
	 * @param array<string, mixed> $who    See {@see who()}.
	 * @return array<string, mixed>
	 */
	public static function core_export( $result, $who ): array {
		$result  = is_array( $result ) ? $result : array(
			'data' => array(),
			'done' => true,
		);
		$user_id = (int) ( $who['user_id'] ?? 0 );
		$devices = $user_id > 0 ? get_user_meta( $user_id, \GatherGrove\Core\Pwa\Push\Subscriptions::META_KEY, true ) : array();

		if ( is_array( $devices ) && array() !== $devices ) {
			$result['data'][] = array(
				'group_id'    => 'gather-grove-push',
				'group_label' => __( 'Push notifications', 'gather-grove-core' ),
				'item_id'     => 'gather-grove-push-' . $user_id,
				'data'        => array(
					array(
						'name'  => __( 'Devices that get notifications', 'gather-grove-core' ),
						'value' => (string) count( $devices ),
					),
				),
			);
		}

		return $result;
	}

	/**
	 * @param mixed                $result The running result.
	 * @param array<string, mixed> $who    See {@see who()}.
	 * @return array<string, mixed>
	 */
	public static function core_erase( $result, $who ): array {
		$result  = is_array( $result ) ? $result : array();
		$user_id = (int) ( $who['user_id'] ?? 0 );
		$removed = 0;

		if ( $user_id > 0 ) {
			foreach ( array( \GatherGrove\Core\Pwa\Push\Subscriptions::META_KEY, \GatherGrove\Core\Consent\Reconfirm::META ) as $key ) {
				if ( '' !== get_user_meta( $user_id, $key, true ) && delete_user_meta( $user_id, $key ) ) {
					++$removed;
				}
			}
		}

		return self::merge_erase( $result, $removed, 0 );
	}

	/**
	 * @param mixed $exporters Registered exporters.
	 * @return array<string, mixed>
	 */
	public static function register_exporter( $exporters ): array {
		$exporters              = is_array( $exporters ) ? $exporters : array();
		$exporters[ self::KEY ] = array(
			'exporter_friendly_name' => __( 'Gather Grove', 'gather-grove-core' ),
			'callback'               => array( self::class, 'export' ),
		);

		return $exporters;
	}

	/**
	 * @param mixed $erasers Registered erasers.
	 * @return array<string, mixed>
	 */
	public static function register_eraser( $erasers ): array {
		$erasers              = is_array( $erasers ) ? $erasers : array();
		$erasers[ self::KEY ] = array(
			'eraser_friendly_name' => __( 'Gather Grove', 'gather-grove-core' ),
			'callback'             => array( self::class, 'erase' ),
		);

		return $erasers;
	}

	/**
	 * The person a privacy request is about.
	 *
	 * @param string $email The address WordPress's tool was given.
	 * @return array{user_id: int, emails: string[], email: string}&array<string, mixed>
	 */
	public static function who( string $email ): array {
		$email   = strtolower( trim( $email ) );
		$user    = '' !== $email ? get_user_by( 'email', $email ) : false;
		$user_id = $user ? (int) $user->ID : 0;
		$emails  = '' !== $email ? array( $email ) : array();

		if ( $user_id > 0 ) {
			$rows = null !== self::$history ? (array) ( self::$history )( $user_id ) : EmailChangeLog::for_user( $user_id, 200 );
			foreach ( $rows as $row ) {
				foreach ( array( 'old_email', 'new_email' ) as $col ) {
					$address = strtolower( trim( (string) ( $row[ $col ] ?? '' ) ) );
					if ( '' !== $address && is_email( $address ) ) {
						$emails[] = $address;
					}
				}
			}
		}

		$who = array(
			'user_id'          => $user_id,
			'emails'           => array_values( array_unique( $emails ) ),
			'email'            => $email,
			// The requested address (WordPress made the person confirm it)
			// and, being the same account, its current one — never a past
			// address, which may have been a typo and so a stranger's.
			'confirmed_emails' => '' !== $email ? array( $email ) : array(),
		);

		/**
		 * Add the ids your plugin keys this person on (Booking: `client_ids`).
		 * Never remove or replace `user_id` / `emails`.
		 *
		 * @since 0.88.0
		 *
		 * @param array  $who   `user_id`, `emails`, `email`.
		 * @param string $email The requested address.
		 */
		$filtered = apply_filters( self::FILTER_WHO, $who, $email );

		if ( is_array( $filtered ) ) {
			$who = array_merge( $filtered, array_intersect_key( $who, array_flip( array( 'user_id', 'emails', 'email', 'confirmed_emails' ) ) ) );
		}

		return $who;
	}

	/**
	 * WordPress exporter callback.
	 *
	 * @param string $email The requested address.
	 * @param int    $page  1-based page.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public static function export( $email, $page = 1 ): array {
		$who    = self::who( (string) $email );
		$result = apply_filters(
			self::FILTER_EXPORT,
			array(
				'data' => array(),
				'done' => true,
			),
			$who,
			max( 1, (int) $page )
		);

		return array(
			'data' => is_array( $result['data'] ?? null ) ? array_values( $result['data'] ) : array(),
			'done' => ! is_array( $result ) || false !== ( $result['done'] ?? true ),
		);
	}

	/**
	 * WordPress eraser callback. Fires {@see EVENT_ERASED} after the last page.
	 *
	 * @param string $email The requested address.
	 * @param int    $page  1-based page.
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public static function erase( $email, $page = 1 ): array {
		$who     = self::who( (string) $email );
		$context = array(
			'page'   => max( 1, (int) $page ),
			'source' => 'wp_privacy',
		);

		$result = apply_filters(
			self::FILTER_ERASE,
			array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			),
			$who,
			$context
		);
		$result = is_array( $result ) ? $result : array();

		$out = array(
			'items_removed'  => ! empty( $result['items_removed'] ),
			'items_retained' => ! empty( $result['items_retained'] ),
			'messages'       => array_values( array_map( 'strval', (array) ( $result['messages'] ?? array() ) ) ),
			'done'           => false !== ( $result['done'] ?? true ),
		);

		if ( $out['done'] ) {
			self::$notes = array();

			/**
			 * A member's personal data was erased across the suite (WordPress's
			 * Erase Personal Data, after the last page). Erase any copy you
			 * hold OUTSIDE the site: Kit / Mailchimp subscribers, Notion rows,
			 * the Stripe customer's name and email (audit ID-14). Report a
			 * failure with {@see note()}, so it shows on the request screen.
			 *
			 * @since 0.88.0
			 *
			 * @param array $who     See {@see who()}.
			 * @param array $context `page`, `source`.
			 */
			do_action( self::EVENT_ERASED, $who, $context );

			$out['messages'] = array_merge( $out['messages'], self::$notes );
			self::$notes     = null;
		}

		return $out;
	}

	/**
	 * For a `member/erased` subscriber: a plain-text line for WordPress's
	 * erase-request screen ("Couldn't remove them from Mailchimp: …; remove
	 * them there by hand"). Ignored outside that event.
	 *
	 * @param string $message Plain text.
	 * @return void
	 */
	public static function note( string $message ): void {
		if ( null !== self::$notes && '' !== trim( $message ) ) {
			self::$notes[] = trim( $message );
		}
	}

	/**
	 * Helper for erasers: merge one plugin's outcome into the running result.
	 *
	 * @param array<string, mixed> $result   The result so far.
	 * @param int                  $removed  Items removed (or anonymized beyond recognition).
	 * @param int                  $retained Items kept (anonymized but kept for the books).
	 * @param string[]             $messages Plain-text notes for the request screen.
	 * @param bool                 $done     False while more pages remain.
	 * @return array<string, mixed>
	 */
	public static function merge_erase( array $result, int $removed, int $retained, array $messages = array(), bool $done = true ): array {
		$result['items_removed']  = ! empty( $result['items_removed'] ) || $removed > 0;
		$result['items_retained'] = ! empty( $result['items_retained'] ) || $retained > 0;
		$result['messages']       = array_merge( (array) ( $result['messages'] ?? array() ), $messages );
		$result['done']           = false !== ( $result['done'] ?? true ) && $done;

		return $result;
	}
}
