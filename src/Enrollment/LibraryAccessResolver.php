<?php
/**
 * Resolves the `library_full` all-access tier at read time.
 *
 * @package GatherGrove\Courses\Enrollment
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Enrollment;

/**
 * Answers `gather_grove/courses/member_has_library_access` — the seam
 * {@see AccessPolicy} and {@see \GatherGrove\Courses\Library\LibraryService} read
 * to grant the whole library on the all-access tier (Appendix A.3) with no
 * per-course enrollment rows.
 *
 * Reads the {@see LibraryGrantRepository} projection (materialized from
 * `product_purchased`, cleared on `product/access_ended` / `product_refunded`), so the answer is a single
 * indexed lookup and never touches Booking's product storage.
 *
 * Filter-friendly: if an earlier resolver already granted access, this respects
 * that and returns true without a query — so a site can layer its own all-access
 * logic (comps, staff, time-boxed passes) on top.
 */
final class LibraryAccessResolver {

	public function __construct( private readonly LibraryGrantRepository $grants ) {}

	public function register_hooks(): void {
		add_filter( AccessPolicy::LIBRARY_ACCESS_FILTER, array( $this, 'resolve' ), 10, 2 );
	}

	/**
	 * @param bool $has       Whether access was already granted upstream.
	 * @param int  $member_id The Member (wp_gg_members.id).
	 */
	public function resolve( bool $has, int $member_id ): bool {
		if ( $has ) {
			return true;
		}

		return $this->grants->has_active( $member_id );
	}
}
