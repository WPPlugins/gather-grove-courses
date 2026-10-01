<?php
/**
 * Personal-data export + erase for watch state.
 *
 * @package GatherGrove\Courses\Privacy
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Privacy;

use GatherGrove\Courses\Progress\WatchStateRepository;
use GatherGrove\Courses\Support\MemberContext;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress's personal-data exporter and eraser (Tools → Export / Erase
 * Personal Data) for `wp_gg_courses_watch_state` — the privacy boundary D13
 * promised when it started storing, per member, which gated media they
 * satisfied and where they stopped: **it goes when the member's data is
 * erased**, and it is handed over when they ask for it.
 *
 * ⚠ Scoped to watch state only. Courses registered no exporter or eraser
 * before this, so enrollments, progress, quiz attempts, reflections and
 * certificates are still not covered by these tools; that is a separate,
 * larger decision (a completion ledger and issued certificates are records a
 * studio may need to retain) and deliberately not folded in here.
 *
 * WordPress hands exporters an email address. The member is resolved through
 * {@see MemberContext::member_id_for_user()} — the same seam every other
 * member-scoped read uses — so this keeps working when the core Member
 * resolver replaces today's identity mapping.
 */
final class WatchStatePersonalData {

	/** Key under which both the exporter and the eraser register. */
	public const KEY = 'gather-grove-courses-watch-state';

	public function __construct(
		private readonly WatchStateRepository $state,
		private readonly MemberContext $member_context
	) {}

	public function register_hooks(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ) );
	}

	/**
	 * @param mixed $exporters
	 * @return array<string, mixed>
	 */
	public function register_exporter( $exporters ): array {
		$exporters = is_array( $exporters ) ? $exporters : array();

		$exporters[ self::KEY ] = array(
			'exporter_friendly_name' => __( 'Gather Grove Courses — watch progress', 'gather-grove-courses' ),
			'callback'               => array( $this, 'export' ),
		);

		return $exporters;
	}

	/**
	 * @param mixed $erasers
	 * @return array<string, mixed>
	 */
	public function register_eraser( $erasers ): array {
		$erasers = is_array( $erasers ) ? $erasers : array();

		$erasers[ self::KEY ] = array(
			'eraser_friendly_name' => __( 'Gather Grove Courses — watch progress', 'gather-grove-courses' ),
			'callback'             => array( $this, 'erase' ),
		);

		return $erasers;
	}

	/**
	 * Everything stored for the member behind this address, in one page — a
	 * member has at most one row per media block they have played.
	 *
	 * @param mixed $email_address
	 * @param mixed $page
	 * @return array{data: list<array<string, mixed>>, done: bool}
	 */
	public function export( $email_address, $page = 1 ): array {
		unset( $page );

		$member_id = $this->member_for( (string) $email_address );
		$data      = array();

		foreach ( $this->state->for_member( $member_id ) as $row ) {
			$data[] = array(
				'group_id'    => 'gg-courses-watch-state',
				'group_label' => __( 'Course watch progress', 'gather-grove-courses' ),
				'item_id'     => 'gg-courses-watch-' . $row['lesson_id'] . '-' . $row['block_id'],
				'data'        => array(
					array(
						'name'  => __( 'Lesson ID', 'gather-grove-courses' ),
						'value' => (string) $row['lesson_id'],
					),
					array(
						'name'  => __( 'Media block', 'gather-grove-courses' ),
						'value' => $row['block_id'],
					),
					array(
						'name'  => __( 'Watched enough to complete', 'gather-grove-courses' ),
						'value' => $row['satisfied'] ? __( 'Yes', 'gather-grove-courses' ) : __( 'No', 'gather-grove-courses' ),
					),
					array(
						'name'  => __( 'Last position (seconds)', 'gather-grove-courses' ),
						'value' => (string) $row['position'],
					),
					array(
						'name'  => __( 'Last updated (UTC)', 'gather-grove-courses' ),
						'value' => $row['updated_at'],
					),
				),
			);
		}

		return array(
			'data' => $data,
			'done' => true,
		);
	}

	/**
	 * Remove every watch-state row for the member behind this address.
	 *
	 * @param mixed $email_address
	 * @param mixed $page
	 * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
	 */
	public function erase( $email_address, $page = 1 ): array {
		unset( $page );

		$removed = $this->state->delete_for_member( $this->member_for( (string) $email_address ) );

		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}

	/**
	 * The member behind an email address, or 0 when there is no such account —
	 * an unknown address is an empty, finished export rather than an error.
	 */
	private function member_for( string $email ): int {
		$user = get_user_by( 'email', trim( $email ) );
		if ( ! $user instanceof \WP_User ) {
			return 0;
		}

		return $this->member_context->member_id_for_user( (int) $user->ID );
	}
}
