<?php
/**
 * The location context: which of the studio's locations the hub is looking at.
 *
 * @package GatherGrove\Core\Reports
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Reports;

defined( 'ABSPATH' ) || exit;

/**
 * Reports-hub spec §4.6 (catalog §12, now hub-level). Location is a CONTEXT,
 * not a filter: it persists for the viewer across visits and sits above the
 * date bar. A single-location studio never sees a switcher and every section
 * gets `null` ("all locations").
 *
 * Core stores no locations. Plugins supply them through
 * `gather_grove/reports/locations` (id => name); Booking supplies its own.
 */
final class LocationContext {

	/** The URL override. `0` or `all` means all locations. */
	public const QUERY_ARG = 'gg_location';

	/** Where the viewer's choice persists (catalog §12, unchanged). */
	public const USER_META = 'gg_reports_location_context';

	/** Filter: the studio's locations, id => name. */
	public const FILTER = 'gather_grove/reports/locations';

	/** The switcher renders from this many locations up. */
	public const MIN_FOR_SWITCHER = 2;

	private function __construct() {
	}

	/**
	 * The studio's locations, id => name, with ids positive and names text.
	 *
	 * @return array<int, string>
	 */
	public static function locations(): array {
		$raw = apply_filters( self::FILTER, array() );
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$out = array();
		foreach ( $raw as $id => $name ) {
			if ( is_numeric( $id ) && (int) $id > 0 && is_scalar( $name ) && '' !== trim( (string) $name ) ) {
				$out[ (int) $id ] = (string) $name;
			}
		}

		return $out;
	}

	/**
	 * Whether the switcher renders: two or more locations.
	 *
	 * @param array<int, string>|null $locations Pre-fetched locations.
	 */
	public static function switcher_visible( ?array $locations = null ): bool {
		return count( $locations ?? self::locations() ) >= self::MIN_FOR_SWITCHER;
	}

	/**
	 * The current location id, or null for all locations.
	 *
	 * Reads `?gg_location=N`, then the viewer's user meta; either is checked
	 * against {@see locations()}, so a deleted location falls back to "all".
	 * With $persist, a valid URL choice is saved for the next visit.
	 *
	 * @param array<string, mixed>|null $request The request parameters ($_GET).
	 * @param int|null                  $user_id The viewer; defaults to the current user.
	 * @param bool                      $persist Save a URL choice to user meta.
	 */
	public static function current( ?array $request = null, ?int $user_id = null, bool $persist = false ): ?int {
		$locations = self::locations();
		if ( ! self::switcher_visible( $locations ) ) {
			return null;
		}

		$user_id = $user_id ?? (int) get_current_user_id();

		if ( null !== $request && array_key_exists( self::QUERY_ARG, $request ) ) {
			$raw    = $request[ self::QUERY_ARG ];
			$chosen = self::parse( $raw, $locations );
			if ( false !== $chosen ) {
				if ( $persist && $user_id > 0 ) {
					update_user_meta( $user_id, self::USER_META, null === $chosen ? 'all' : (string) $chosen );
				}
				return $chosen;
			}
		}

		if ( $user_id > 0 ) {
			$stored = self::parse( get_user_meta( $user_id, self::USER_META, true ), $locations );
			if ( false !== $stored ) {
				return $stored;
			}
		}

		return null;
	}

	/**
	 * The name of a location id, or ''.
	 *
	 * @param int|null $id A location id.
	 */
	public static function name( ?int $id ): string {
		if ( null === $id ) {
			return '';
		}

		return self::locations()[ $id ] ?? '';
	}

	/**
	 * A raw value as a location id: an int for a known location, null for
	 * "all", or false when the value means nothing.
	 *
	 * @param mixed              $raw       The raw value.
	 * @param array<int, string> $locations Known locations.
	 * @return int|null|false
	 */
	private static function parse( $raw, array $locations ) {
		if ( 'all' === $raw || '0' === $raw || 0 === $raw ) {
			return null;
		}
		if ( ( is_int( $raw ) || ( is_string( $raw ) && 1 === preg_match( '/^[1-9]\d*$/', $raw ) ) ) && isset( $locations[ (int) $raw ] ) ) {
			return (int) $raw;
		}

		return false;
	}
}
