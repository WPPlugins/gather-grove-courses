<?php
/**
 * Cohort Space provisioning write-back (data-model.md §3.4).
 *
 * @package GatherGrove\Courses\Bridge
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Bridge;

use GatherGrove\Courses\Enrollment\CohortRepository;
use GatherGrove\Courses\Support\Logger;

/**
 * Subscribes to Communities' `gather_grove/communities/space_created` domain
 * hook and records the provisioned Space on the cohort row (`space_id`, the
 * §2.6 bridge column that stays NULL until Communities exists) — closing the
 * §3.4 coordination loop that `gather_grove/cohort_created` opens.
 *
 * **No coupling to Communities code**: the hook payload carries `kind` and
 * `cohort_id`, so this never reads a Communities table or service. Inert when
 * Communities is absent (the hook simply never fires), and a non-cohort Space
 * is ignored. Never throws — a write-back hiccup must not disturb the Space
 * spawn it rides on (the MemberCreatedListener house rule, mirrored).
 */
final class CommunitiesSpaceListener {

	public function __construct(
		private readonly CohortRepository $cohorts,
		private readonly Logger $logger
	) {}

	public function register_hooks(): void {
		add_action( 'gather_grove/communities/space_created', array( $this, 'on_space_created' ), 10, 2 );
	}

	/**
	 * Untyped params: cross-plugin hook args are untrusted input — cast, never
	 * assume (ecosystem-conventions §4).
	 *
	 * @param mixed $space_id   The new Space row id.
	 * @param mixed $space_data The Space row as written (carries kind, cohort_id).
	 */
	public function on_space_created( $space_id, $space_data ): void {
		$space_id = (int) $space_id;
		if ( $space_id <= 0 || ! is_array( $space_data ) || 'cohort' !== ( $space_data['kind'] ?? '' ) ) {
			return;
		}

		$cohort_id = (int) ( $space_data['cohort_id'] ?? 0 );
		if ( $cohort_id <= 0 ) {
			return;
		}

		try {
			$this->cohorts->set_space_id( $cohort_id, $space_id );
		} catch ( \Throwable $e ) {
			$this->logger->error(
				'Failed to record cohort space_id from space_created',
				array(
					'cohort_id' => $cohort_id,
					'space_id'  => $space_id,
					'message'   => $e->getMessage(),
				)
			);
		}
	}
}
