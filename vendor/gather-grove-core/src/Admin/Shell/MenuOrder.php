<?php
/**
 * Keeps every Gather Grove top-level menu together in the admin sidebar.
 *
 * @package GatherGrove\Core\Admin\Shell
 */

declare(strict_types=1);

namespace GatherGrove\Core\Admin\Shell;

defined( 'ABSPATH' ) || exit;

/**
 * Each Gather Grove plugin registers its own top-level menu with its own
 * position — Booking and Forms at 30, Courses at 31, Pulse at 58, and so on.
 * WordPress sorts the sidebar by those numbers, so on a site with other
 * plugins (WooCommerce at 55–56, Elementor at 58.5, …) theirs land between
 * ours and the suite is scattered down the sidebar. Coordinating the numbers
 * cannot fix that: any other plugin can still claim a number in between.
 *
 * So the order is settled after the fact, on the `menu_order` filter WordPress
 * runs once the sidebar is built: every Gather Grove top-level item moves into
 * one block, in a fixed order, where the first of them already sat. Everything
 * else keeps its place relative to everything else.
 *
 * Runs early (priority 5), so a menu-editor plugin that reorders the sidebar
 * still has the last word. Because the newest vendored core wins on a site,
 * one plugin release carrying this fixes the sidebar for the whole suite.
 */
final class MenuOrder {

	/**
	 * Priority on `menu_order` — early, so a later menu editor still wins.
	 */
	public const PRIORITY = 5;

	/**
	 * Known Gather Grove top-level menu slugs, in the order the block uses.
	 * Some predate the `gather-grove-` naming and keep their `gg-` slug so
	 * bookmarks survive; anything else starting `gather-grove` joins the
	 * block after these, in the order WordPress had it.
	 *
	 * @var list<string>
	 */
	public const SLUGS = array(
		Menu::PARENT_SLUG,
		'gg-booking-dashboard',
		'gather-grove-forms',
		'gather-grove-courses',
		'gg-communities',
		'gather-grove-pulse',
		'gg-companion',
		'gg-migrate',
	);

	public static function register(): void {
		// A closure rather than '__return_true': a consumer's unit-test stubs
		// type add_filter()'s callback as callable, where that WP function
		// does not exist (Booking's did — 0.64.6).
		add_filter( 'custom_menu_order', static fn (): bool => true );
		add_filter( 'menu_order', array( self::class, 'group' ), self::PRIORITY );
	}

	/**
	 * Move every Gather Grove item in the sidebar order into one block.
	 *
	 * @param mixed $order The sidebar order: a list of top-level menu slugs.
	 * @return mixed The order with the Gather Grove items together.
	 */
	public static function group( $order ) {
		if ( ! is_array( $order ) ) {
			return $order;
		}

		/**
		 * Filter the known Gather Grove top-level menu slugs, in block order.
		 *
		 * @param list<string> $slugs Top-level menu slugs.
		 */
		$known = array_values( (array) apply_filters( 'gather_grove/admin_shell/menu_slugs', self::SLUGS ) );

		$ours  = array();
		$first = null;
		foreach ( array_values( $order ) as $index => $slug ) {
			if ( self::is_ours( $slug, $known ) ) {
				$first  = $first ?? $index;
				$ours[] = $slug;
			}
		}

		// Nothing to gather with fewer than two of ours.
		if ( count( $ours ) < 2 ) {
			return $order;
		}

		// Known slugs in their fixed order, then the rest as found.
		$rank = array_flip( $known );
		$seen = array_flip( $ours );
		usort(
			$ours,
			static function ( string $a, string $b ) use ( $rank, $seen ): int {
				$ra = $rank[ $a ] ?? PHP_INT_MAX;
				$rb = $rank[ $b ] ?? PHP_INT_MAX;
				return $ra === $rb ? $seen[ $a ] <=> $seen[ $b ] : $ra <=> $rb;
			}
		);

		$rest = array_values(
			array_filter(
				$order,
				static fn ( $slug ): bool => ! self::is_ours( $slug, $known )
			)
		);

		// $first counts only items before our first one, none of them ours.
		array_splice( $rest, (int) $first, 0, $ours );

		return $rest;
	}

	/**
	 * Whether a sidebar slug is a Gather Grove top-level menu.
	 *
	 * @param mixed        $slug  A top-level menu slug.
	 * @param list<string> $known Known Gather Grove slugs.
	 */
	private static function is_ours( $slug, array $known ): bool {
		return is_string( $slug )
			&& ( in_array( $slug, $known, true ) || str_starts_with( $slug, 'gather-grove' ) );
	}
}
