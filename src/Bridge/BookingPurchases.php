<?php
/**
 * Guarded reads of Booking's purchase rows.
 *
 * @package GatherGrove\Courses\Bridge
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Bridge;

use wpdb;

defined( 'ABSPATH' ) || exit;

/**
 * What Courses needs to know about Booking purchases (`gg_client_packages`)
 * to take back exactly what one purchase granted (access & money spec $-15):
 * which product and member a purchase is, and whether a member still holds
 * ANOTHER live purchase of a product.
 *
 * Table reads only, never Booking code (data-model §6.1, as
 * {@see RecordingResolver}). Booking has no public API for this. Its tables
 * are `{prefix}gg_booking_*` after its prefix rename and `{prefix}gg_*`
 * before it, so both names are probed; with neither present (Booking
 * inactive) every read answers "unknown" (`null` / `false`) and callers keep
 * their pre-B3 behaviour.
 *
 * "Live" = `active` or `exhausted`: Booking's `end_access()` writes
 * `cancelled` / `refunded` / `expired` before it fires `access_ended`, a used-up
 * pack keeps its courses until something ends it, and a `pending` row is a
 * checkout that has not paid.
 *
 * Booking's purchase hooks name the buyer by WP user id (`gg_clients.user_id`);
 * Member ids go through `MemberContext::wp_user_id_for_member()` before they
 * reach these reads.
 */
final class BookingPurchases {

	/** Statuses under which a purchase still grants what it sold (two: the queries bind `IN ( %s, %s )`). */
	public const LIVE_STATUSES = array( 'active', 'exhausted' );

	public function __construct( private readonly wpdb $wpdb ) {}

	/** Can Booking's purchase rows be read on this site? */
	public function available(): bool {
		return '' !== $this->packages_table() && '' !== $this->clients_table();
	}

	/**
	 * One purchase: its product, holder's WP user id, and status. Null when
	 * the row (or Booking) is absent.
	 *
	 * @return array{id:int, product_id:int, user_id:int, status:string}|null
	 */
	public function purchase( int $client_package_id ): ?array {
		if ( $client_package_id <= 0 || ! $this->available() ) {
			return null;
		}

		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Booking-owned table read (data-model §6.1); table names are probed internal values; id parameterized.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT cp.id, cp.package_id, cp.status, c.user_id FROM %i cp LEFT JOIN %i c ON c.id = cp.client_id WHERE cp.id = %d LIMIT 1',
				$this->packages_table(),
				$this->clients_table(),
				$client_package_id
			),
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			return null;
		}

		return array(
			'id'         => (int) $row['id'],
			'product_id' => (int) $row['package_id'],
			'user_id'    => (int) ( $row['user_id'] ?? 0 ),
			'status'     => (string) $row['status'],
		);
	}

	/**
	 * The WP user id of a Booking client (`gg_clients.id`), 0 when none.
	 */
	public function user_id_for_client( int $client_id ): int {
		if ( $client_id <= 0 || '' === $this->clients_table() ) {
			return 0;
		}

		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Booking-owned table read (data-model §6.1); table name is a probed internal value; id parameterized.
		return max( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT user_id FROM %i WHERE id = %d LIMIT 1', $this->clients_table(), $client_id ) ) );
	}

	/**
	 * A member's live purchases of any of these products, newest first,
	 * leaving one purchase out (the one whose access just ended). Null when
	 * Booking's rows cannot be read — "unknown", not "none".
	 *
	 * @param list<int> $product_ids
	 * @return list<int>|null client_package ids.
	 */
	public function live_purchase_ids( int $wp_user_id, array $product_ids, int $exclude_client_package_id = 0 ): ?array {
		if ( ! $this->available() ) {
			return null;
		}

		$product_ids = array_values( array_unique( array_filter( array_map( 'intval', $product_ids ), static fn ( int $id ): bool => $id > 0 ) ) );
		if ( $wp_user_id <= 0 || array() === $product_ids ) {
			return array();
		}

		$wpdb = $this->wpdb;

		// The IN list is built inline from array_fill() so the wp.org scanner
		// (which ignores annotations) can see it is placeholders only.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Booking-owned table read (data-model §6.1); table names are probed internal values; values parameterized.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT cp.id FROM %i cp INNER JOIN %i c ON c.id = cp.client_id WHERE c.user_id = %d AND cp.id <> %d AND cp.status IN ( %s, %s ) AND cp.package_id IN (' . implode( ', ', array_fill( 0, count( $product_ids ), '%d' ) ) . ') ORDER BY cp.id DESC',
				array_merge(
					array( $this->packages_table(), $this->clients_table(), $wp_user_id, max( 0, $exclude_client_package_id ) ),
					self::LIVE_STATUSES,
					$product_ids
				)
			)
		);

		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * Which of these purchases are still live. Null when Booking's rows
	 * cannot be read.
	 *
	 * @param list<int> $client_package_ids
	 * @return list<int>|null
	 */
	public function live_among( array $client_package_ids ): ?array {
		if ( ! $this->available() ) {
			return null;
		}

		$client_package_ids = array_values( array_unique( array_filter( array_map( 'intval', $client_package_ids ), static fn ( int $id ): bool => $id > 0 ) ) );
		if ( array() === $client_package_ids ) {
			return array();
		}

		$wpdb = $this->wpdb;

		// Inline array_fill() IN list, as above.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Booking-owned table read (data-model §6.1); table name is a probed internal value; values parameterized.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE status IN ( %s, %s ) AND id IN (' . implode( ', ', array_fill( 0, count( $client_package_ids ), '%d' ) ) . ') ORDER BY id ASC',
				array_merge( array( $this->packages_table() ), self::LIVE_STATUSES, $client_package_ids )
			)
		);

		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * Resolve a Booking table: the renamed `gg_booking_<entity>` first, then
	 * the pre-rename `gg_<entity>`; '' when neither exists. Not memoized:
	 * these reads run only on a purchase or an ended access, and a cached
	 * "absent" would outlive Booking installing its tables.
	 */
	private function packages_table(): string {
		return $this->resolve( 'client_packages' );
	}

	private function clients_table(): string {
		return $this->resolve( 'clients' );
	}

	private function resolve( string $entity ): string {
		$wpdb  = $this->wpdb;
		$found = '';
		foreach ( array( $wpdb->prefix . 'gg_booking_' . $entity, $wpdb->prefix . 'gg_' . $entity ) as $candidate ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- cross-plugin table existence probe; LIKE value parameterized.
			if ( $candidate === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $candidate ) ) ) {
				$found = $candidate;
				break;
			}
		}

		return $found;
	}
}
