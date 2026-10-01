<?php
/**
 * Where a member's devices are recorded.
 *
 * @package GatherGrove\Core\Pwa\Push
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Pwa\Push;

defined( 'ABSPATH' ) || exit;

/**
 * `pwa-tier-spec.md` §7.2 — **user meta, no new table.** The precedent is
 * `Core\Activity\LastActivity`: per-member state that core owns, in the store
 * WordPress already maintains and already indexes.
 *
 * ## 🚨 An endpoint is a CAPABILITY, not an identifier
 *
 * Anyone holding a subscription's endpoint URL can wake that member's device.
 * So it is never in a REST response, never in an admin screen, never in an
 * export, and nothing here answers "who is subscribed?" for anybody but the
 * viewer themselves.
 *
 * ⚠ **Many devices per member is the normal case**, not an edge one: a phone,
 * a tablet, a laptop, and the same phone again after they cleared their
 * browser data. Keyed by a hash of the endpoint so re-subscribing the same
 * device replaces rather than accumulates.
 */
final class Subscriptions {

	public const META_KEY = 'gg_push_subscriptions';

	/** A ceiling on devices per member, so a bug cannot grow meta forever. */
	private const MAX_PER_MEMBER = 12;

	/**
	 * Filter: the push-service hosts an endpoint may point at.
	 *
	 * @param string[] $hosts Exact hostnames, or `*.example.com` for a whole
	 *                        domain and its subdomains.
	 */
	public const FILTER_ENDPOINT_HOSTS = 'gather_grove/pwa/push_endpoint_hosts';

	/**
	 * The browser vendors' push services. 🚨 An endpoint is somewhere THIS
	 * SITE will POST to with a JWT minted for that origin, so a member must
	 * not be able to point it at anything else — `https://10.0.0.5/admin/…`
	 * would make every DM push a blind request into the studio's own network.
	 *
	 * @var string[]
	 */
	private const ENDPOINT_HOSTS = array(
		'fcm.googleapis.com',
		'*.push.services.mozilla.com',
		'push.services.mozilla.com',
		'web.push.apple.com',
		'*.notify.windows.com',
	);

	/**
	 * Static payload — never instantiated.
	 */
	private function __construct() {
	}

	/**
	 * @return array<string, array{endpoint: string, p256dh: string, auth: string, created_at: string}>
	 */
	public static function for_member( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array();
		}

		$stored = get_user_meta( $user_id, self::META_KEY, true );

		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Record a device. Replaces on re-subscribe rather than duplicating.
	 */
	public static function save( int $user_id, string $endpoint, string $p256dh, string $auth ): bool {
		$endpoint = esc_url_raw( trim( $endpoint ) );

		if ( $user_id <= 0 || '' === $endpoint || '' === $p256dh || '' === $auth ) {
			return false;
		}

		// ⚠ Only ever an https endpoint from a push service. A subscription
		// posted with an http endpoint is either a broken client or somebody
		// trying to make this site an HTTP client for their own server.
		if ( 0 !== strpos( $endpoint, 'https://' ) || ! self::endpoint_allowed( $endpoint ) ) {
			return false;
		}

		$subscriptions = self::for_member( $user_id );

		$subscriptions[ self::key( $endpoint ) ] = array(
			'endpoint'   => $endpoint,
			'p256dh'     => sanitize_text_field( $p256dh ),
			'auth'       => sanitize_text_field( $auth ),
			'created_at' => gmdate( 'Y-m-d H:i:s' ),
		);

		if ( count( $subscriptions ) > self::MAX_PER_MEMBER ) {
			// Oldest first out. A member with thirteen devices has really got
			// one device that keeps forgetting.
			uasort(
				$subscriptions,
				static fn ( array $a, array $b ): int => strcmp( (string) $a['created_at'], (string) $b['created_at'] )
			);
			$subscriptions = array_slice( $subscriptions, -self::MAX_PER_MEMBER, null, true );
		}

		return (bool) update_user_meta( $user_id, self::META_KEY, $subscriptions );
	}

	/**
	 * Forget one device.
	 *
	 * Called when a member turns notifications off, and by {@see Sender} when a
	 * push service answers 404 or 410 — 🔑 **the only way a dead subscription
	 * is ever discovered.** Browsers do not tell a site when somebody clears
	 * their data; the delivery failure is the notification.
	 */
	public static function forget( int $user_id, string $endpoint ): bool {
		$subscriptions = self::for_member( $user_id );
		$key           = self::key( $endpoint );

		if ( ! isset( $subscriptions[ $key ] ) ) {
			return false;
		}

		unset( $subscriptions[ $key ] );

		if ( array() === $subscriptions ) {
			return (bool) delete_user_meta( $user_id, self::META_KEY );
		}

		return (bool) update_user_meta( $user_id, self::META_KEY, $subscriptions );
	}

	/** Does this member have anywhere to push to? */
	public static function has_any( int $user_id ): bool {
		return array() !== self::for_member( $user_id );
	}

	/**
	 * Is this endpoint at a known push service?
	 *
	 * Kept separate from the scheme check so {@see Sender} can re-ask at
	 * delivery time: an endpoint stored before this allowlist existed, or by
	 * a filter that has since narrowed, is refused at the last moment too.
	 */
	public static function endpoint_allowed( string $endpoint ): bool {
		$host = wp_parse_url( $endpoint, PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host ) {
			return false;
		}
		$host = strtolower( $host );

		/**
		 * Filters the push-service hosts a subscription endpoint may point at.
		 *
		 * @param string[] $hosts Hostnames; a `*.` prefix matches the domain
		 *                        and every subdomain.
		 */
		$allowed = apply_filters( self::FILTER_ENDPOINT_HOSTS, self::ENDPOINT_HOSTS );

		foreach ( (array) $allowed as $pattern ) {
			$pattern = strtolower( trim( (string) $pattern ) );
			if ( '' === $pattern ) {
				continue;
			}
			if ( 0 === strpos( $pattern, '*.' ) ) {
				$domain = substr( $pattern, 2 );
				if ( $host === $domain || str_ends_with( $host, '.' . $domain ) ) {
					return true;
				}
				continue;
			}
			if ( $host === $pattern ) {
				return true;
			}
		}

		return false;
	}

	private static function key( string $endpoint ): string {
		return substr( hash( 'sha256', $endpoint ), 0, 32 );
	}
}
