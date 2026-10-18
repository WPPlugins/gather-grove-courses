<?php
/**
 * The hub's one date-range model: twelve presets and the comparison period.
 *
 * @package GatherGrove\Core\Reports
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Reports;

use DateTimeImmutable;
use DateTimeZone;

defined( 'ABSPATH' ) || exit;

/**
 * Booking's twelve presets (reports-kpi-catalog §9.4), moved to core so every
 * section on the hub reads the same range (reports-hub spec §4.4).
 *
 * Everything is computed on CALENDAR DAYS in the studio's timezone, then
 * converted to UTC by {@see Query}. Day arithmetic rather than second
 * arithmetic is what keeps a window honest across a DST change: "the previous
 * 30 days" is thirty local days, whether one of them had 23 hours or 25.
 *
 * The comparison period (catalog §9.3, "vs April"):
 *
 *  - "This week / month / quarter / year" compare with the same number of days
 *    at the start of the previous week / month / quarter / year, clamped to its
 *    end ("This month" on 31 March compares with all of February). Equal
 *    length, and nameable: "vs September".
 *  - "Last month / quarter / year" compare with the whole period before it:
 *    "Last September" vs August.
 *  - "Today", the rolling presets and a custom range compare with the window
 *    of the same length immediately before.
 */
final class DateRange {

	public const TODAY         = 'today';
	public const WEEK          = 'week';
	public const MONTH         = 'month';
	public const QUARTER       = 'quarter';
	public const YEAR          = 'year';
	public const LAST_30_DAYS  = 'last_30_days';
	public const LAST_90_DAYS  = 'last_90_days';
	public const LAST_365_DAYS = 'last_365_days';
	public const LAST_MONTH    = 'last_month';
	public const LAST_QUARTER  = 'last_quarter';
	public const LAST_YEAR     = 'last_year';
	public const CUSTOM        = 'custom';

	/** The landing preset (catalog §9.4). */
	public const DEFAULT_PRESET = self::MONTH;

	/**
	 * The twelve presets, in selector order.
	 *
	 * @var list<string>
	 */
	public const PRESETS = array(
		self::TODAY,
		self::WEEK,
		self::MONTH,
		self::QUARTER,
		self::YEAR,
		self::LAST_30_DAYS,
		self::LAST_90_DAYS,
		self::LAST_365_DAYS,
		self::LAST_MONTH,
		self::LAST_QUARTER,
		self::LAST_YEAR,
		self::CUSTOM,
	);

	/** A custom range is clamped to ten years, so one bad URL cannot ask for a century of buckets. */
	public const MAX_CUSTOM_DAYS = 3660;

	private const ROLLING = array(
		self::LAST_30_DAYS  => 30,
		self::LAST_90_DAYS  => 90,
		self::LAST_365_DAYS => 365,
	);

	private function __construct() {
	}

	/**
	 * The studio's timezone: WordPress's own answer when it is loaded (which
	 * honours a UTC offset as well as a named zone), else the stored name.
	 */
	public static function timezone(): DateTimeZone {
		if ( function_exists( 'wp_timezone' ) ) {
			return wp_timezone();
		}

		$name = (string) get_option( 'timezone_string', '' );
		if ( '' !== $name ) {
			try {
				return new DateTimeZone( $name );
			} catch ( \Exception $e ) {
				unset( $e );
			}
		}

		return new DateTimeZone( 'UTC' );
	}

	/**
	 * Whether a value is one of the twelve presets.
	 *
	 * @param mixed $preset A candidate preset.
	 */
	public static function is_preset( $preset ): bool {
		return is_string( $preset ) && in_array( $preset, self::PRESETS, true );
	}

	/**
	 * Resolve a preset into local start/end days and the comparison window.
	 *
	 * Every returned bound is a local DateTimeImmutable: starts at 00:00:00,
	 * ends at 23:59:59. An unknown preset resolves as the default; a custom
	 * range with a missing or malformed date falls back to the default too.
	 *
	 * @param string                 $preset One of {@see PRESETS}.
	 * @param string                 $from   Custom start, `Y-m-d`.
	 * @param string                 $to     Custom end, `Y-m-d`.
	 * @param DateTimeImmutable|null $now    Test seam: "now".
	 * @param DateTimeZone|null      $tz     Test seam: the studio timezone.
	 * @return array{preset: string, from: DateTimeImmutable, to: DateTimeImmutable, prior_from: DateTimeImmutable, prior_to: DateTimeImmutable, prior_kind: string}
	 */
	public static function resolve( string $preset, string $from = '', string $to = '', ?DateTimeImmutable $now = null, ?DateTimeZone $tz = null ): array {
		$tz    = $tz ?? self::timezone();
		$now   = ( $now ?? new DateTimeImmutable( 'now', $tz ) )->setTimezone( $tz );
		$today = $now->setTime( 0, 0, 0 );

		if ( ! self::is_preset( $preset ) ) {
			$preset = self::DEFAULT_PRESET;
		}

		if ( self::CUSTOM === $preset ) {
			$custom = self::custom_days( $from, $to, $tz );
			if ( null === $custom ) {
				$preset = self::DEFAULT_PRESET;
			} else {
				[ $start, $end ]             = $custom;
				[ $prior_start, $prior_end ] = self::preceding( $start, $end );
				return self::result( $preset, $start, $end, $prior_start, $prior_end, 'preceding' );
			}
		}

		switch ( $preset ) {
			case self::TODAY:
				return self::result( $preset, $today, $today, $today->modify( '-1 day' ), $today->modify( '-1 day' ), 'preceding' );

			case self::WEEK:
				$start = self::week_start( $today );
				$prior = $start->modify( '-7 days' );
				return self::to_date( $preset, $start, $today, $prior, $prior->modify( '+6 days' ) );

			case self::QUARTER:
				$start = self::quarter_start( $today );
				$prior = $start->modify( '-3 months' );
				return self::to_date( $preset, $start, $today, $prior, $start->modify( '-1 day' ) );

			case self::YEAR:
				$start = $today->setDate( (int) $today->format( 'Y' ), 1, 1 );
				$prior = $start->modify( '-1 year' );
				return self::to_date( $preset, $start, $today, $prior, $start->modify( '-1 day' ) );

			case self::LAST_30_DAYS:
			case self::LAST_90_DAYS:
			case self::LAST_365_DAYS:
				$end                         = $today->modify( '-1 day' );
				$start                       = $end->modify( '-' . ( self::ROLLING[ $preset ] - 1 ) . ' days' );
				[ $prior_start, $prior_end ] = self::preceding( $start, $end );
				return self::result( $preset, $start, $end, $prior_start, $prior_end, 'preceding' );

			case self::LAST_MONTH:
				$start = self::month_start( $today )->modify( '-1 month' );
				$prior = $start->modify( '-1 month' );
				return self::result( $preset, $start, $start->modify( 'last day of this month' ), $prior, $prior->modify( 'last day of this month' ), 'named' );

			case self::LAST_QUARTER:
				$start = self::quarter_start( $today )->modify( '-3 months' );
				$prior = $start->modify( '-3 months' );
				return self::result( $preset, $start, $start->modify( '+3 months' )->modify( '-1 day' ), $prior, $start->modify( '-1 day' ), 'named' );

			case self::LAST_YEAR:
				$start = $today->setDate( (int) $today->format( 'Y' ) - 1, 1, 1 );
				$prior = $start->modify( '-1 year' );
				return self::result( $preset, $start, $start->modify( '+1 year' )->modify( '-1 day' ), $prior, $start->modify( '-1 day' ), 'named' );

			case self::MONTH:
			default:
				$start = self::month_start( $today );
				$prior = $start->modify( '-1 month' );
				return self::to_date( self::MONTH, $start, $today, $prior, $start->modify( '-1 day' ) );
		}
	}

	/**
	 * Selector labels for every preset against "now", with the "last X"
	 * presets relabelled to the period they name (catalog §9.4's critical
	 * rule): "Last September", "Q3 2026", "2025".
	 *
	 * @param DateTimeImmutable|null $now Test seam: "now".
	 * @param DateTimeZone|null      $tz  Test seam: the studio timezone.
	 * @return array<string, string> preset => label.
	 */
	public static function labels( ?DateTimeImmutable $now = null, ?DateTimeZone $tz = null ): array {
		$tz    = $tz ?? self::timezone();
		$now   = ( $now ?? new DateTimeImmutable( 'now', $tz ) )->setTimezone( $tz );
		$today = $now->setTime( 0, 0, 0 );

		$last_month   = self::month_start( $today )->modify( '-1 month' );
		$last_quarter = self::quarter_start( $today )->modify( '-3 months' );

		return array(
			self::TODAY         => __( 'Today', 'gather-grove-core' ),
			self::WEEK          => __( 'This week', 'gather-grove-core' ),
			self::MONTH         => __( 'This month', 'gather-grove-core' ),
			self::QUARTER       => __( 'This quarter', 'gather-grove-core' ),
			self::YEAR          => __( 'This year', 'gather-grove-core' ),
			self::LAST_30_DAYS  => __( 'Last 30 days', 'gather-grove-core' ),
			self::LAST_90_DAYS  => __( 'Last 90 days', 'gather-grove-core' ),
			self::LAST_365_DAYS => __( 'Last 365 days', 'gather-grove-core' ),
			/* translators: %s: a full month name, e.g. "Last September". */
			self::LAST_MONTH    => sprintf( __( 'Last %s', 'gather-grove-core' ), self::month_name( $last_month ) ),
			self::LAST_QUARTER  => self::quarter_name( $last_quarter ),
			self::LAST_YEAR     => (string) ( (int) $today->format( 'Y' ) - 1 ),
			self::CUSTOM        => __( 'Custom range', 'gather-grove-core' ),
		);
	}

	/**
	 * The comparison period's name, without "vs": "September", "Q3 2026",
	 * "2025", "last week", "yesterday", "the previous 30 days" — or "the
	 * previous period" when nothing more specific fits.
	 *
	 * @param string            $preset      The resolved preset.
	 * @param DateTimeImmutable $prior_from  Local start day.
	 * @param DateTimeImmutable $prior_to    Local end day.
	 */
	public static function comparison_name( string $preset, DateTimeImmutable $prior_from, DateTimeImmutable $prior_to ): string {
		switch ( $preset ) {
			case self::TODAY:
				return __( 'yesterday', 'gather-grove-core' );
			case self::WEEK:
				return __( 'last week', 'gather-grove-core' );
			case self::MONTH:
			case self::LAST_MONTH:
				return self::month_name( $prior_from );
			case self::QUARTER:
			case self::LAST_QUARTER:
				return self::quarter_name( $prior_from );
			case self::YEAR:
			case self::LAST_YEAR:
				return $prior_from->format( 'Y' );
			case self::LAST_30_DAYS:
			case self::LAST_90_DAYS:
			case self::LAST_365_DAYS:
				return sprintf(
					/* translators: %d: a number of days, e.g. "the previous 30 days". */
					__( 'the previous %d days', 'gather-grove-core' ),
					self::ROLLING[ $preset ]
				);
		}

		// Custom: name the window when it is exactly a calendar period.
		$from = $prior_from->setTime( 0, 0, 0 );
		$to   = $prior_to->setTime( 0, 0, 0 );
		if ( '1-1' === $from->format( 'n-j' ) && '12-31' === $to->format( 'n-j' ) && $from->format( 'Y' ) === $to->format( 'Y' ) ) {
			return $from->format( 'Y' );
		}
		if ( 1 === (int) $from->format( 'j' ) && $to->format( 'Y-m-d' ) === $from->modify( 'last day of this month' )->format( 'Y-m-d' ) ) {
			return self::month_name( $from );
		}
		if ( 1 === (int) $from->format( 'j' ) && 1 === (int) $from->format( 'n' ) % 3 && $to->format( 'Y-m-d' ) === $from->modify( '+3 months' )->modify( '-1 day' )->format( 'Y-m-d' ) ) {
			return self::quarter_name( $from );
		}
		if ( $from->format( 'Y-m-d' ) === $to->format( 'Y-m-d' ) ) {
			return self::day_name( $from );
		}

		return __( 'the previous period', 'gather-grove-core' );
	}

	/**
	 * The label a custom range reads as: "Oct 1, 2026 – Oct 6, 2026".
	 *
	 * @param DateTimeImmutable $from Local start day.
	 * @param DateTimeImmutable $to   Local end day.
	 */
	public static function span_label( DateTimeImmutable $from, DateTimeImmutable $to ): string {
		if ( $from->format( 'Y-m-d' ) === $to->format( 'Y-m-d' ) ) {
			return self::day_name( $from );
		}

		return sprintf(
			/* translators: 1: start date, 2: end date. */
			__( '%1$s – %2$s', 'gather-grove-core' ),
			self::day_name( $from ),
			self::day_name( $to )
		);
	}

	// Internals.

	/**
	 * A "this X" preset: its days so far, compared with the same count of days
	 * from the start of the previous X, clamped to that period's last day.
	 */
	private static function to_date( string $preset, DateTimeImmutable $start, DateTimeImmutable $today, DateTimeImmutable $prior_start, DateTimeImmutable $prior_last ): array {
		$days      = self::days( $start, $today );
		$prior_end = $prior_start->modify( '+' . ( $days - 1 ) . ' days' );
		if ( $prior_end > $prior_last ) {
			$prior_end = $prior_last;
		}

		return self::result( $preset, $start, $today, $prior_start, $prior_end, 'to_date' );
	}

	/**
	 * The window of the same number of days immediately before $start.
	 *
	 * @return array{0: DateTimeImmutable, 1: DateTimeImmutable}
	 */
	private static function preceding( DateTimeImmutable $start, DateTimeImmutable $end ): array {
		$days      = self::days( $start, $end );
		$prior_end = $start->modify( '-1 day' );

		return array( $prior_end->modify( '-' . ( $days - 1 ) . ' days' ), $prior_end );
	}

	/**
	 * Inclusive count of calendar days between two local days.
	 */
	public static function days( DateTimeImmutable $start, DateTimeImmutable $end ): int {
		$a = new DateTimeImmutable( $start->format( 'Y-m-d' ), new DateTimeZone( 'UTC' ) );
		$b = new DateTimeImmutable( $end->format( 'Y-m-d' ), new DateTimeZone( 'UTC' ) );

		return (int) $a->diff( $b )->days + 1;
	}

	/**
	 * Parse a custom range, or null when either day is missing or malformed.
	 * Swapped when given backwards; clamped to {@see MAX_CUSTOM_DAYS}.
	 *
	 * @return array{0: DateTimeImmutable, 1: DateTimeImmutable}|null
	 */
	private static function custom_days( string $from, string $to, DateTimeZone $tz ): ?array {
		$start = self::parse_day( $from, $tz );
		$end   = self::parse_day( $to, $tz );
		if ( null === $start || null === $end ) {
			return null;
		}
		if ( $start > $end ) {
			[ $start, $end ] = array( $end, $start );
		}
		if ( self::days( $start, $end ) > self::MAX_CUSTOM_DAYS ) {
			$start = $end->modify( '-' . ( self::MAX_CUSTOM_DAYS - 1 ) . ' days' );
		}

		return array( $start, $end );
	}

	/**
	 * A strict `Y-m-d` day at local midnight, or null.
	 */
	public static function parse_day( string $value, DateTimeZone $tz ): ?DateTimeImmutable {
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			return null;
		}
		$day = DateTimeImmutable::createFromFormat( '!Y-m-d', $value, $tz );
		if ( false === $day || $day->format( 'Y-m-d' ) !== $value ) {
			return null;
		}

		return $day;
	}

	private static function result( string $preset, DateTimeImmutable $from, DateTimeImmutable $to, DateTimeImmutable $prior_from, DateTimeImmutable $prior_to, string $kind ): array {
		return array(
			'preset'     => $preset,
			'from'       => $from->setTime( 0, 0, 0 ),
			'to'         => $to->setTime( 23, 59, 59 ),
			'prior_from' => $prior_from->setTime( 0, 0, 0 ),
			'prior_to'   => $prior_to->setTime( 23, 59, 59 ),
			'prior_kind' => $kind,
		);
	}

	private static function week_start( DateTimeImmutable $day ): DateTimeImmutable {
		$offset = ( (int) $day->format( 'N' ) ) - 1;

		return $day->modify( '-' . $offset . ' days' );
	}

	private static function month_start( DateTimeImmutable $day ): DateTimeImmutable {
		return $day->setDate( (int) $day->format( 'Y' ), (int) $day->format( 'n' ), 1 );
	}

	private static function quarter_start( DateTimeImmutable $day ): DateTimeImmutable {
		$month = ( (int) floor( ( (int) $day->format( 'n' ) - 1 ) / 3 ) * 3 ) + 1;

		return $day->setDate( (int) $day->format( 'Y' ), $month, 1 );
	}

	private static function month_name( DateTimeImmutable $day ): string {
		if ( function_exists( 'wp_date' ) ) {
			$name = wp_date( 'F', $day->getTimestamp(), $day->getTimezone() );
			if ( is_string( $name ) && '' !== $name ) {
				return $name;
			}
		}

		return $day->format( 'F' );
	}

	private static function quarter_name( DateTimeImmutable $day ): string {
		return sprintf(
			/* translators: 1: a quarter number 1-4, 2: a year. */
			__( 'Q%1$d %2$d', 'gather-grove-core' ),
			(int) floor( ( (int) $day->format( 'n' ) - 1 ) / 3 ) + 1,
			(int) $day->format( 'Y' )
		);
	}

	private static function day_name( DateTimeImmutable $day ): string {
		if ( function_exists( 'wp_date' ) ) {
			$name = wp_date( 'M j, Y', $day->getTimestamp(), $day->getTimezone() );
			if ( is_string( $name ) && '' !== $name ) {
				return $name;
			}
		}

		return $day->format( 'M j, Y' );
	}
}
