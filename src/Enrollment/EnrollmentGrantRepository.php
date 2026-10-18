<?php
/**
 * Enrollment ← purchase links.
 *
 * @package GatherGrove\Courses\Enrollment
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Enrollment;

use wpdb;

defined( 'ABSPATH' ) || exit;

/**
 * CRUD for `wp_gg_courses_enrollment_grants` (Migration_013): which Booking
 * purchase (`client_package_id`) granted which enrollment. Written by
 * {@see PurchaseListener}, read and ended by {@see RefundListener} when
 * `gather_grove/product/access_ended` names a purchase.
 */
final class EnrollmentGrantRepository {

	public const ACTIVE = 'active';
	public const ENDED  = 'ended';

	private string $table;

	public function __construct( private readonly wpdb $wpdb ) {
		$this->table = $wpdb->prefix . 'gg_courses_enrollment_grants';
	}

	/**
	 * Record that a purchase grants an enrollment. Idempotent: a webhook replay
	 * or membership renewal re-affirms the same row (and re-opens one an
	 * earlier end closed, when the same purchase grants again).
	 */
	public function grant( int $enrollment_id, int $client_package_id, int $product_id ): bool {
		if ( $enrollment_id <= 0 || $client_package_id <= 0 ) {
			return false;
		}

		$wpdb = $this->wpdb;
		$now  = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; values parameterized.
		$existing = $wpdb->get_row( $wpdb->prepare( 'SELECT id, status FROM %i WHERE enrollment_id = %d AND client_package_id = %d LIMIT 1', $this->table, $enrollment_id, $client_package_id ), ARRAY_A );

		if ( is_array( $existing ) ) {
			if ( self::ACTIVE === (string) $existing['status'] ) {
				return true;
			}
			$updated = $wpdb->update(
				$this->table,
				array(
					'status'     => self::ACTIVE,
					'updated_at' => $now,
				),
				array( 'id' => (int) $existing['id'] ),
				array( '%s', '%s' ),
				array( '%d' )
			);

			return false !== $updated;
		}

		$inserted = $wpdb->insert(
			$this->table,
			array(
				'enrollment_id'     => $enrollment_id,
				'client_package_id' => $client_package_id,
				'product_id'        => max( 0, $product_id ),
				'status'            => self::ACTIVE,
				'created_at'        => $now,
				'updated_at'        => $now,
			),
			array( '%d', '%d', '%d', '%s', '%s', '%s' )
		);

		return (bool) $inserted;
	}

	/**
	 * The enrollments a purchase actively grants.
	 *
	 * @return list<int>
	 */
	public function active_enrollment_ids_for_purchase( int $client_package_id ): array {
		if ( $client_package_id <= 0 ) {
			return array();
		}

		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; values parameterized.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT enrollment_id FROM %i WHERE client_package_id = %d AND status = %s ORDER BY enrollment_id ASC', $this->table, $client_package_id, self::ACTIVE ) );

		return array_values( array_unique( array_map( 'intval', is_array( $ids ) ? $ids : array() ) ) );
	}

	/**
	 * Close every grant a purchase holds. Returns how many rows moved — 0 on a
	 * replay, which keeps the end idempotent.
	 */
	public function end_for_purchase( int $client_package_id ): int {
		if ( $client_package_id <= 0 ) {
			return 0;
		}

		$updated = $this->wpdb->update(
			$this->table,
			array(
				'status'     => self::ENDED,
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array(
				'client_package_id' => $client_package_id,
				'status'            => self::ACTIVE,
			),
			array( '%s', '%s' ),
			array( '%d', '%s' )
		);

		return is_int( $updated ) ? $updated : 0;
	}

	/**
	 * The purchases still actively granting an enrollment.
	 *
	 * @return list<int> client_package ids.
	 */
	public function active_purchase_ids_for_enrollment( int $enrollment_id ): array {
		if ( $enrollment_id <= 0 ) {
			return array();
		}

		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; values parameterized.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT client_package_id FROM %i WHERE enrollment_id = %d AND status = %s ORDER BY client_package_id ASC', $this->table, $enrollment_id, self::ACTIVE ) );

		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}
}
