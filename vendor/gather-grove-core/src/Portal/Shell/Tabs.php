<?php
/**
 * Portal Shell — the member-facing tab registry.
 *
 * @package GatherGrove\Core\Portal\Shell
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Portal\Shell;

defined( 'ABSPATH' ) || exit;

/**
 * Collects the panels siblings contribute to a member-facing dashboard.
 *
 * ## 🔑 A tab is not a section, and that is the whole point
 *
 * | | a **section** ({@see Sections}) | a **tab** (here) |
 * |---|---|---|
 * | is | a **link** | an **embed** |
 * | carries | `url` | a `render` callable |
 * | answers | *which part of the studio am I in?* | *what is on this screen?* |
 *
 * The temptation, once the shell existed, was to turn dashboard tabs into bar
 * sections and be done. That would have been wrong twice over: it deletes
 * panels a studio deliberately placed, and it contradicts the frame the shell
 * itself is built on — *a section is a LINK, not an embed*. The two contracts
 * are siblings, not stages of one migration. Dashboard widgets stay.
 *
 * ## What this fixes (spec §2.5.1, slice P4)
 *
 * A member-facing tab contract already existed and worked — Booking's
 * `client_dashboard_tabs` / `instructor_dashboard_tabs`, which Communities has
 * registered into since its first release. One thing was wrong with it:
 *
 * > **It was Booking-namespaced.** Communities hard-coded a
 * > `gather_grove/booking/…` filter name, which sits badly against
 * > "Communities must work Booking-absent" — a load-bearing promise.
 *
 * So the contract moves, the name loses the vendor, and Booking **aliases** its
 * two filters into this one rather than replacing them. Nothing registered on
 * the old names stops working; §2.5.1 called this *"mostly renaming and
 * re-homing a contract that works, not inventing one"*, and that is what it is.
 *
 * ## One filter, role in the context
 *
 * The old pair was two filters, one per audience. This is one filter with
 * `role` in the context — the same call {@see Contract} made for surfaces:
 * *two values, not a surface each*. A second filter would double every
 * registration and re-create the tier conflation the shell exists to remove.
 *
 * **It resolves nothing.** No repository, no post type, no query — the host
 * asks, siblings answer, and whoever owns the screen decides what to do with
 * the result. In particular the host, not core, owns which ids are reserved:
 * core has no idea that `bookings` means something to Booking.
 */
final class Tabs {

	/**
	 * The tab registry filter. Consumers append their own panels.
	 *
	 * Named `portal`, not `booking` — that rename IS the slice.
	 */
	public const FILTER = 'gather_grove/portal/tabs';

	/**
	 * Required keys on every tab. A row missing any of them is dropped rather
	 * than rendered broken: a tab button fronting a panel that cannot render
	 * is worse than an absent tab, because it looks like a bug in the studio's
	 * site rather than a missing feature.
	 *
	 * @var list<string>
	 */
	public const REQUIRED_FIELDS = [ 'id', 'label', 'render' ];

	/**
	 * Where an unordered tab lands. 50 is the middle of the band scheme ADR
	 * 0008 hands out, so a sibling that forgets to say sorts predictably
	 * instead of jumping to the front.
	 */
	public const DEFAULT_ORDER = 50;

	/**
	 * Static registry — never instantiated.
	 */
	private function __construct() {
	}

	/**
	 * Resolve the tab list for one audience.
	 *
	 * 🔑 **The role is stamped here**, exactly as `surface` is in
	 * {@see Sections::for_surface()}, and for the same reason: a host that
	 * forgets to pass it, or misspells it, does not get a loud error — it gets
	 * every role-checking tab silently declining, which reads as "the sibling
	 * plugin is broken" rather than "the host dropped a key". Stamping it in
	 * one place is the fix.
	 *
	 * @param string                     $role    One of {@see Contract::VALID_ROLES}.
	 * @param list<array<string, mixed>> $own     The host's own tabs, if any.
	 * @param array<string, mixed>       $context Merged under the stamped role.
	 * @return list<array{id: string, label: string, order: int, render: callable}>
	 */
	public static function for_role( string $role, array $own = [], array $context = [] ): array {
		$context['role'] = in_array( $role, Contract::VALID_ROLES, true ) ? $role : Contract::ROLE_MEMBER;

		/**
		 * The member-facing dashboard's tab list.
		 *
		 * @param list<array<string, mixed>> $tabs    The accumulating panels.
		 * @param array<string, mixed>       $context Carries `role`, and whatever
		 *                                            the host adds.
		 */
		$tabs = apply_filters( self::FILTER, $own, $context );

		return self::normalize( is_array( $tabs ) ? $tabs : [] );
	}

	/**
	 * Validate, de-duplicate and order.
	 *
	 * First registration of an id wins, matching {@see Sections::normalize()}
	 * — a sibling cannot quietly displace a panel that is already there by
	 * registering later with the same slug.
	 *
	 * The sort is **stable on `order`**: two tabs claiming the same slot keep
	 * their registration order rather than swapping about between requests,
	 * which is the kind of thing that reads as a rendering bug.
	 *
	 * @param list<array<string, mixed>> $tabs
	 * @return list<array{id: string, label: string, order: int, render: callable}>
	 */
	public static function normalize( array $tabs ): array {
		$out  = [];
		$seen = [];

		foreach ( array_values( $tabs ) as $position => $tab ) {
			if ( ! is_array( $tab ) ) {
				continue;
			}

			$id = isset( $tab['id'] ) ? (string) $tab['id'] : '';
			if ( '' === $id || isset( $seen[ $id ] ) ) {
				continue;
			}

			$label  = isset( $tab['label'] ) ? (string) $tab['label'] : '';
			$render = $tab['render'] ?? null;
			if ( '' === $label || ! is_callable( $render ) ) {
				continue;
			}

			$seen[ $id ] = true;
			$out[]       = [
				'id'        => $id,
				'label'     => $label,
				'order'     => isset( $tab['order'] ) ? (int) $tab['order'] : self::DEFAULT_ORDER,
				'render'    => $render,
				'_position' => $position,
			];
		}

		usort(
			$out,
			static fn( array $a, array $b ): int => $a['order'] <=> $b['order'] ?: $a['_position'] <=> $b['_position']
		);

		return array_map(
			static function ( array $tab ): array {
				unset( $tab['_position'] );

				return $tab;
			},
			$out
		);
	}
}
