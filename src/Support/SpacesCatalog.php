<?php
/**
 * Communities Spaces listing for the course-settings "Discussion space" select.
 *
 * @package GatherGrove\Courses\Support
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Support;

use wpdb;

/**
 * The sanctioned read of `wp_gg_communities_spaces` (ecosystem-conventions:
 * cross-plugin table reads only, never a foreign class) — the structural
 * twin of {@see FormsCatalog}. Lists ACTIVE spaces a course can adopt as
 * its members' discussion room: `open` and `membership` kinds only. Cohort,
 * pre-class and campfire spaces have their own lifecycles and are bound to
 * a cohort / session already; a course must never point at one.
 *
 * Guarded on table existence so a Courses-only install renders an empty
 * select rather than an error.
 */
final class SpacesCatalog {

	public function __construct( private readonly wpdb $wpdb ) {}

	/**
	 * @return array<int, string> space id => label ("Name (kind)").
	 */
	public function options(): array {
		$wpdb  = $this->wpdb;
		$table = $wpdb->prefix . 'gg_communities_spaces';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cross-plugin table presence probe (conventions: table reads only).
		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read-only listing off the Communities-owned table; table from prefix; values parameterized.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, name, kind FROM %i WHERE status = %s AND kind IN (%s, %s) ORDER BY name ASC', $table, 'active', 'open', 'membership' ), ARRAY_A );

		$options = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$kind = 'membership' === (string) $row['kind']
				? __( 'members-only', 'gather-grove-courses' )
				: __( 'open', 'gather-grove-courses' );

			$options[ (int) $row['id'] ] = sprintf( '%s (%s)', (string) $row['name'], $kind );
		}

		return $options;
	}
}
