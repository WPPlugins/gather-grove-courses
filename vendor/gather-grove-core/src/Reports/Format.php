<?php
/**
 * Number, delta and empty-value formatting for every section on the hub.
 *
 * @package GatherGrove\Core\Reports
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Reports;

defined( 'ABSPATH' ) || exit;

/**
 * Reports-hub spec §5.3 and §5.5 (catalog §9.3, §9.5), in one place so a
 * number reads the same whichever plugin computed it:
 *
 *  - currency: the studio's currency; cents only under 100;
 *  - counts: thousands separators;
 *  - percentages: one decimal only under 10% (values are 0–100, not 0–1);
 *  - abbreviation ($184K, 12.4K) above 10,000 in headline cards only;
 *  - a null value is an em-dash, and zero is zero;
 *  - a delta is "↑ 18% vs April"; with no baseline, or no change, it is an
 *    em-dash, never "0%".
 *
 * The server formats; the REST response carries the formatted HTML, so the
 * browser never re-implements these rules (the chart's axis ticks are the
 * one exception, mirrored in gg-chart.js).
 */
final class Format {

	public const CURRENCY = 'currency';
	public const COUNT    = 'count';
	public const PERCENT  = 'percent';
	public const DURATION = 'duration';
	public const TEXT     = 'text';
	public const DATE     = 'date';

	/** Formats a metric or a chart line may declare (spec §4.3). */
	public const METRIC_FORMATS = array( self::CURRENCY, self::COUNT, self::PERCENT, self::DURATION );

	/** Formats a table or list column may declare. */
	public const COLUMN_FORMATS = array( self::CURRENCY, self::COUNT, self::PERCENT, self::DURATION, self::TEXT, self::DATE );

	/** The empty value (catalog §9.2). */
	public const DASH = '—';

	/** Filter: the studio's ISO 4217 currency code. Booking supplies its setting. */
	public const FILTER_CURRENCY = 'gather_grove/reports/currency';

	/** Filter: the symbol a currency code renders with. */
	public const FILTER_SYMBOL = 'gather_grove/reports/currency_symbol';

	private const SYMBOLS = array(
		'USD' => '$',
		'CAD' => '$',
		'AUD' => '$',
		'NZD' => '$',
		'MXN' => '$',
		'EUR' => '€',
		'GBP' => '£',
		'JPY' => '¥',
		'INR' => '₹',
		'BRL' => 'R$',
		'ZAR' => 'R',
	);

	private function __construct() {
	}

	/**
	 * The studio's currency code, upper-case, defaulting to USD.
	 */
	public static function currency_code(): string {
		$code = strtoupper( (string) apply_filters( self::FILTER_CURRENCY, 'USD' ) );

		return 1 === preg_match( '/^[A-Z]{3}$/', $code ) ? $code : 'USD';
	}

	/**
	 * The symbol prefix for the studio's currency ("$", "€", or "CHF ").
	 */
	public static function currency_symbol(): string {
		$code = self::currency_code();

		return (string) apply_filters( self::FILTER_SYMBOL, self::SYMBOLS[ $code ] ?? $code . ' ', $code );
	}

	/**
	 * Format one value.
	 *
	 * @param mixed  $value    A number, or null for "no value".
	 * @param string $format   One of {@see COLUMN_FORMATS}.
	 * @param bool   $headline Abbreviate above 10,000 (headline cards only).
	 */
	public static function value( $value, string $format, bool $headline = false ): string {
		if ( null === $value || '' === $value ) {
			return self::DASH;
		}

		if ( self::TEXT === $format ) {
			return is_scalar( $value ) ? (string) $value : '';
		}
		if ( self::DATE === $format ) {
			return self::date( $value );
		}
		if ( ! is_numeric( $value ) ) {
			return is_scalar( $value ) ? (string) $value : self::DASH;
		}

		$number = (float) $value;
		$abs    = abs( $number );

		switch ( $format ) {
			case self::CURRENCY:
				$sign   = $number < 0 ? '-' : '';
				$symbol = self::currency_symbol();
				if ( $headline && $abs >= 10000 ) {
					return $sign . $symbol . self::compact( $abs );
				}
				return $sign . $symbol . self::number( $abs, $abs < 100 ? 2 : 0 );

			case self::PERCENT:
				return self::number( $number, self::percent_decimals( $abs ) ) . '%';

			case self::DURATION:
				return self::duration( $number );

			case self::COUNT:
			default:
				if ( $headline && $abs >= 10000 ) {
					return ( $number < 0 ? '-' : '' ) . self::compact( $abs );
				}
				return self::number( $number, 0 );
		}
	}

	/**
	 * The delta line under a metric: "↑ 18% vs April".
	 *
	 * Percent-format metrics move in percentage points ("↑ 4 pts vs April"),
	 * because "fill rate up 20%" for 50% → 60% reads as 70%.
	 *
	 * @param mixed  $current    This range's value.
	 * @param mixed  $prior      The comparison period's value.
	 * @param string $format     The metric's format.
	 * @param string $comparison The comparison period's name, without "vs".
	 * @param string $better     'up' (default) or 'down': which way is good news.
	 * @return array{text: string, direction: string, tone: string}
	 */
	public static function delta( $current, $prior, string $format, string $comparison, string $better = 'up' ): array {
		// Nothing to compare with: no delta line at all (0.76.2 — a lone
		// em-dash under a number read as a second, broken value).
		$none = array(
			'text'      => '',
			'direction' => 'none',
			'tone'      => 'neutral',
		);
		$same = array(
			'text'      => sprintf(
				/* translators: %s: the comparison period, e.g. "April". */
				__( 'Same as %s', 'gather-grove-core' ),
				$comparison
			),
			'direction' => 'none',
			'tone'      => 'neutral',
		);

		if ( ! is_numeric( $current ) || ! is_numeric( $prior ) ) {
			return $none;
		}

		$current = (float) $current;
		$prior   = (float) $prior;

		if ( self::PERCENT === $format ) {
			$change = round( $current - $prior, 1 );
			if ( 0.0 === $change ) {
				return $same;
			}
			$magnitude = sprintf(
				/* translators: %s: a number of percentage points, e.g. "4" in "4 pts". */
				__( '%s pts', 'gather-grove-core' ),
				self::number( abs( $change ), self::percent_decimals( abs( $change ) ) )
			);
		} else {
			if ( 0.0 === $prior ) {
				if ( 0.0 === $current ) {
					return $same;
				}
				// No baseline to take a percentage of — never "+∞%".
				return array(
					'text'      => __( 'No earlier data', 'gather-grove-core' ),
					'direction' => 'none',
					'tone'      => 'neutral',
				);
			}
			$change = ( $current - $prior ) / abs( $prior ) * 100;
			$abs    = abs( $change );
			$change = round( $change, $abs < 10 ? 1 : 0 );
			if ( 0.0 === $change ) {
				return $same;
			}
			$magnitude = self::value( abs( $change ), self::PERCENT );
		}

		$direction = $change > 0 ? 'up' : 'down';

		return array(
			'text'      => sprintf(
				/* translators: 1: an arrow, ↑ or ↓, 2: the size of the change, e.g. "18%", 3: the comparison period, e.g. "April". */
				__( '%1$s %2$s vs %3$s', 'gather-grove-core' ),
				'up' === $direction ? '↑' : '↓',
				$magnitude,
				$comparison
			),
			'direction' => $direction,
			'tone'      => ( 'down' === $better ) === ( 'down' === $direction ) ? 'good' : 'bad',
		);
	}

	/**
	 * A plain number for a CSV cell: no symbol, no grouping, no abbreviation.
	 *
	 * @param mixed  $value  The value.
	 * @param string $format The column format.
	 * @return string|int|float
	 */
	public static function raw( $value, string $format ) {
		if ( null === $value ) {
			return '';
		}
		if ( self::DATE === $format ) {
			return self::date( $value );
		}

		return is_scalar( $value ) ? $value : '';
	}

	/**
	 * A locale-aware number with fixed decimals.
	 *
	 * @param float $number   The number.
	 * @param int   $decimals Decimal places.
	 */
	public static function number( float $number, int $decimals = 0 ): string {
		if ( function_exists( 'number_format_i18n' ) ) {
			return (string) number_format_i18n( $number, $decimals );
		}

		return number_format( $number, $decimals );
	}

	/**
	 * One decimal only under 10, and only when it says something: 2.4%, 5%, 48%.
	 */
	private static function percent_decimals( float $abs ): int {
		return $abs < 10 && round( $abs, 1 ) !== round( $abs ) ? 1 : 0;
	}

	/**
	 * "12.4K", "184K", "1.2M".
	 */
	private static function compact( float $abs ): string {
		if ( $abs >= 1000000 ) {
			$n = $abs / 1000000;
			/* translators: %s: a number of millions, e.g. "1.2" in "1.2M". */
			return sprintf( __( '%sM', 'gather-grove-core' ), self::number( $n, $n < 10 ? 1 : 0 ) );
		}
		$n = $abs / 1000;

		/* translators: %s: a number of thousands, e.g. "12.4" in "12.4K". */
		return sprintf( __( '%sK', 'gather-grove-core' ), self::number( $n, $n < 100 ? 1 : 0 ) );
	}

	/**
	 * A duration given in seconds: "45 min", "3 h 20 min", "6 days".
	 */
	private static function duration( float $seconds ): string {
		$seconds = max( 0, (int) round( $seconds ) );
		$minutes = (int) round( $seconds / 60 );

		if ( $minutes < 60 ) {
			/* translators: %s: a number of minutes. */
			return sprintf( __( '%s min', 'gather-grove-core' ), self::number( (float) $minutes ) );
		}
		if ( $minutes < 48 * 60 ) {
			$hours = intdiv( $minutes, 60 );
			$rest  = $minutes % 60;
			if ( 0 === $rest ) {
				/* translators: %s: a number of hours. */
				return sprintf( __( '%s h', 'gather-grove-core' ), self::number( (float) $hours ) );
			}
			/* translators: 1: a number of hours, 2: a number of minutes. */
			return sprintf( __( '%1$s h %2$s min', 'gather-grove-core' ), self::number( (float) $hours ), self::number( (float) $rest ) );
		}

		/* translators: %s: a number of days. */
		return sprintf( __( '%s days', 'gather-grove-core' ), self::number( round( $minutes / 1440 ) ) );
	}

	/**
	 * A date cell: a `Y-m-d` (or datetime) string shown as the site formats
	 * dates; anything else passes through.
	 *
	 * @param mixed $value The cell value.
	 */
	private static function date( $value ): string {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}/', $value ) ) {
			return is_scalar( $value ) ? (string) $value : '';
		}
		$day = \DateTimeImmutable::createFromFormat( '!Y-m-d', substr( $value, 0, 10 ), DateRange::timezone() );
		if ( false === $day ) {
			return $value;
		}
		if ( function_exists( 'wp_date' ) ) {
			$out = wp_date( (string) get_option( 'date_format', 'M j, Y' ), $day->getTimestamp(), $day->getTimezone() );
			if ( is_string( $out ) && '' !== $out ) {
				return $out;
			}
		}

		return $day->format( 'M j, Y' );
	}
}
