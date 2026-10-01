<?php
/**
 * A list of row ids in the one shape the wp.org SQL scanner accepts.
 *
 * @package GatherGrove\Courses\Support
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Binds an id list as `col BETWEEN %d AND %d AND col REGEXP %s`.
 *
 * The wp.org scanner rejects an `IN ( … )` placeholder list built at runtime
 * (`array_fill( …, '%d' )` concatenated into the query), so the set rides as
 * ONE bound value instead: an anchored alternation of the ids, `^(3|7|12)$`.
 * A REGEXP alone cannot use an index; the BETWEEN on the set's own min/max
 * keeps the lookup an index range scan, and the REGEXP then picks the exact
 * members out of that range.
 *
 * ⚠ REGEXP, not Forms' FIND_IN_SET: the Courses integration suite runs on the
 * SQLite drop-in, which implements REGEXP as a user-defined function and has
 * no FIND_IN_SET at all.
 */
final class IdSet {

	/**
	 * Non-positive ids and duplicates are dropped, so the pattern only ever
	 * holds digits and `|`. An empty set comes back with `pattern` = ''
	 * (callers return early on an empty list before querying).
	 *
	 * @param array<int|string> $ids
	 * @return array{min: int, max: int, pattern: string}
	 */
	public static function of( array $ids ): array {
		$ids = array_values(
			array_unique(
				array_filter(
					array_map( 'intval', $ids ),
					static fn ( int $id ): bool => $id > 0
				)
			)
		);
		if ( array() === $ids ) {
			return array(
				'min'     => 0,
				'max'     => 0,
				'pattern' => '',
			);
		}

		return array(
			'min'     => min( $ids ),
			'max'     => max( $ids ),
			'pattern' => '^(' . implode( '|', $ids ) . ')$',
		);
	}
}
