<?php
/**
 * All-access library-grant persistence.
 *
 * @package GatherGrove\Courses\Enrollment
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Enrollment;

use wpdb;

/**
 * CRUD for `wp_gg_courses_library_grants` — the projection of a Member's
 * `library_full` all-access entitlement (Appendix A.3; Migration_002).
 *
 * A grant is keyed by `(member_id, product_id)`: the all-access Product that
 * granted it. A Member "has library access" when **any** of their grants is
 * active, so refunding one all-access Product doesn't revoke access another
 * still provides. `member_id` FKs by convention to `wp_gg_members.id`.
 */
final class LibraryGrantRepository {

	/**
	 * Fully-qualified table name (`{$wpdb->prefix}gg_courses_library_grants`).
	 *
	 * @var string
	 */
	private string $table;

	public function __construct( private readonly wpdb $wpdb ) {
		$this->table = $wpdb->prefix . 'gg_courses_library_grants';
	}

	/**
	 * Does the Member hold any active all-access grant? The read-time resolver
	 * behind `gather_grove/courses/member_has_library_access`. Hits the
	 * `(member_id, status)` index.
	 */
	public function has_active( int $member_id ): bool {
		$wpdb = $this->wpdb;
		if ( $member_id <= 0 ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; values parameterized.
		$found = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE member_id = %d AND status = %s LIMIT 1', $this->table, $member_id, 'active' ) );

		return null !== $found;
	}

	/**
	 * Record (or re-activate) an all-access grant for a Member from a Product.
	 * Idempotent: a repeated purchase / membership renewal re-affirms the same
	 * `(member_id, product_id)` grant rather than duplicating it. Returns true on
	 * a successful write.
	 */
	public function grant( int $member_id, int $product_id ): bool {
		$wpdb = $this->wpdb;
		if ( $member_id <= 0 || $product_id <= 0 ) {
			return false;
		}

		$now = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repository read; table from a constructor-set property; values parameterized.
		$existing = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE member_id = %d AND product_id = %d LIMIT 1', $this->table, $member_id, $product_id ) );

		if ( null !== $existing ) {
			$updated = $wpdb->update(
				$this->table,
				array(
					'status'     => 'active',
					'updated_at' => $now,
				),
				array( 'id' => (int) $existing ),
				array( '%s', '%s' ),
				array( '%d' )
			);

			return false !== $updated;
		}

		$inserted = $wpdb->insert(
			$this->table,
			array(
				'member_id'  => $member_id,
				'product_id' => $product_id,
				'status'     => 'active',
				'created_at' => $now,
				'updated_at' => $now,
			),
			array( '%d', '%d', '%s', '%s', '%s' )
		);

		return (bool) $inserted;
	}

	/**
	 * Revoke a Member's grant from a specific Product (on refund). Returns true
	 * when an active grant was transitioned — false if there was none, keeping
	 * refund handling idempotent.
	 */
	public function revoke( int $member_id, int $product_id ): bool {
		$wpdb = $this->wpdb;
		$now  = gmdate( 'Y-m-d H:i:s' );

		$updated = $wpdb->update(
			$this->table,
			array(
				'status'     => 'revoked',
				'updated_at' => $now,
			),
			array(
				'member_id'  => $member_id,
				'product_id' => $product_id,
				'status'     => 'active',
			),
			array( '%s', '%s' ),
			array( '%d', '%d', '%s' )
		);

		return is_int( $updated ) && $updated > 0;
	}
}
