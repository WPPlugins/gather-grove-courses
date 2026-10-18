<?php
/**
 * The immutable query every section's `data` callback receives.
 *
 * @package GatherGrove\Core\Reports
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Reports;

use DateTimeImmutable;
use DateTimeZone;

defined( 'ABSPATH' ) || exit;

/**
 * Reports-hub spec §4.4. Built once per section per request by
 * {@see Query::build()}, which validates every value against the section's
 * declarations, and handed to `data( Query $q )` read-only.
 *
 * `from`/`to` and `prior_from`/`prior_to` are UTC, ready for a `WHERE`
 * against a UTC column; {@see local_from()} and friends give the studio-time
 * days when a section buckets by calendar day.
 */
final class Query {

	/** Lists page server-side, never more than this many rows (spec §4.3). */
	public const MAX_PER_PAGE = 100;

	/** Rows per page when nothing asks otherwise. */
	public const DEFAULT_PER_PAGE = 25;

	/** Filter: whether demo rows count. Booking's Demo Mode answers it. */
	public const FILTER_INCLUDE_DEMO = 'gather_grove/reports/include_demo';

	/**
	 * Range start, UTC.
	 *
	 * @var DateTimeImmutable
	 */
	public readonly DateTimeImmutable $from;

	/**
	 * Range end (inclusive, 23:59:59 local), UTC.
	 *
	 * @var DateTimeImmutable
	 */
	public readonly DateTimeImmutable $to;

	/**
	 * Comparison start, UTC.
	 *
	 * @var DateTimeImmutable
	 */
	public readonly DateTimeImmutable $prior_from;

	/**
	 * Comparison end, UTC.
	 *
	 * @var DateTimeImmutable
	 */
	public readonly DateTimeImmutable $prior_to;

	/**
	 * One of DateRange::PRESETS.
	 *
	 * @var string
	 */
	public readonly string $preset;

	/**
	 * The location id, or null for all locations (or a section that ignores location).
	 *
	 * @var int|null
	 */
	public readonly ?int $location;

	/**
	 * The validated values of the section's declared filters.
	 *
	 * @var array<string, mixed>
	 */
	public readonly array $filters;

	/**
	 * The list page, from 1.
	 *
	 * @var int
	 */
	public readonly int $page;

	/**
	 * Rows per page, at most MAX_PER_PAGE.
	 *
	 * @var int
	 */
	public readonly int $per_page;

	/**
	 * A sortable column key, or ''.
	 *
	 * @var string
	 */
	public readonly string $sort;

	/**
	 * 'asc' or 'desc'.
	 *
	 * @var string
	 */
	public readonly string $order;

	/**
	 * True only in Demo Mode with its toggle on.
	 *
	 * @var bool
	 */
	public readonly bool $include_demo;

	/**
	 * The range and comparison in studio time.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $local_from;

	/** @var DateTimeImmutable */
	private DateTimeImmutable $local_to;

	/** @var DateTimeImmutable */
	private DateTimeImmutable $local_prior_from;

	/** @var DateTimeImmutable */
	private DateTimeImmutable $local_prior_to;

	/**
	 * Use {@see build()} or {@see create()}.
	 *
	 * @param array<string, mixed> $range   DateRange::resolve() output.
	 * @param array<string, mixed> $filters Validated filters.
	 */
	private function __construct( array $range, ?int $location, array $filters, int $page, int $per_page, string $sort, string $order, bool $include_demo ) {
		$utc = new DateTimeZone( 'UTC' );

		$this->local_from       = $range['from'];
		$this->local_to         = $range['to'];
		$this->local_prior_from = $range['prior_from'];
		$this->local_prior_to   = $range['prior_to'];

		$this->from         = $range['from']->setTimezone( $utc );
		$this->to           = $range['to']->setTimezone( $utc );
		$this->prior_from   = $range['prior_from']->setTimezone( $utc );
		$this->prior_to     = $range['prior_to']->setTimezone( $utc );
		$this->preset       = (string) $range['preset'];
		$this->location     = $location;
		$this->filters      = $filters;
		$this->page         = $page;
		$this->per_page     = $per_page;
		$this->sort         = $sort;
		$this->order        = $order;
		$this->include_demo = $include_demo;
	}

	/**
	 * Build a query from already-clean values (no section validation).
	 * Mainly for tests and for a section that composes another's data.
	 *
	 * @param array<string, mixed>   $args { range, from, to, location, filters, page, per_page, sort, order, include_demo }.
	 * @param DateTimeImmutable|null $now  Test seam.
	 * @param DateTimeZone|null      $tz   Test seam.
	 */
	public static function create( array $args = array(), ?DateTimeImmutable $now = null, ?DateTimeZone $tz = null ): self {
		$range = DateRange::resolve(
			(string) ( $args['range'] ?? DateRange::DEFAULT_PRESET ),
			(string) ( $args['from'] ?? '' ),
			(string) ( $args['to'] ?? '' ),
			$now,
			$tz
		);

		return new self(
			$range,
			isset( $args['location'] ) ? (int) $args['location'] : null,
			isset( $args['filters'] ) && is_array( $args['filters'] ) ? $args['filters'] : array(),
			max( 1, (int) ( $args['page'] ?? 1 ) ),
			min( self::MAX_PER_PAGE, max( 1, (int) ( $args['per_page'] ?? self::DEFAULT_PER_PAGE ) ) ),
			(string) ( $args['sort'] ?? '' ),
			'asc' === ( $args['order'] ?? '' ) ? 'asc' : 'desc',
			! empty( $args['include_demo'] )
		);
	}

	/**
	 * Build a section's query from request parameters, validating each value
	 * against what the section declares.
	 *
	 * Returns the query and a list of problems. The hub page drops a bad value
	 * and carries on (a stale bookmark should still open); the REST route
	 * answers 400 when the list is not empty.
	 *
	 * @param array<string, mixed>   $params   { range, from, to, filters, page, per_page, sort, order }.
	 * @param array<string, mixed>   $section  A normalised section.
	 * @param int|null               $location The resolved location context.
	 * @param DateTimeImmutable|null $now      Test seam.
	 * @param DateTimeZone|null      $tz       Test seam.
	 * @return array{0: self, 1: list<string>}
	 */
	public static function build( array $params, array $section, ?int $location, ?DateTimeImmutable $now = null, ?DateTimeZone $tz = null ): array {
		$errors = array();

		$range = is_string( $params['range'] ?? null ) ? $params['range'] : DateRange::DEFAULT_PRESET;
		if ( ! DateRange::is_preset( $range ) ) {
			$errors[] = 'range';
			$range    = DateRange::DEFAULT_PRESET;
		}

		$from = is_string( $params['from'] ?? null ) ? $params['from'] : '';
		$to   = is_string( $params['to'] ?? null ) ? $params['to'] : '';
		if ( DateRange::CUSTOM === $range ) {
			$zone = $tz ?? DateRange::timezone();
			if ( null === DateRange::parse_day( $from, $zone ) || null === DateRange::parse_day( $to, $zone ) ) {
				$errors[] = 'from';
			}
		}

		[ $filters, $filter_errors ] = Filters::validate( $section['filters'] ?? array(), $params['filters'] ?? array() );
		$errors                      = array_merge( $errors, $filter_errors );

		$page = self::positive_int( $params['page'] ?? 1, 1 );
		if ( null === $page ) {
			$errors[] = 'page';
			$page     = 1;
		}

		$per_page = self::positive_int( $params['per_page'] ?? self::DEFAULT_PER_PAGE, self::DEFAULT_PER_PAGE );
		if ( null === $per_page || $per_page > self::MAX_PER_PAGE ) {
			$errors[] = 'per_page';
			$per_page = null === $per_page ? self::DEFAULT_PER_PAGE : self::MAX_PER_PAGE;
		}

		$sort = is_string( $params['sort'] ?? null ) ? $params['sort'] : '';
		if ( '' !== $sort && ! in_array( $sort, $section['sortable'] ?? array(), true ) ) {
			$errors[] = 'sort';
			$sort     = '';
		}

		$order = is_string( $params['order'] ?? null ) ? strtolower( $params['order'] ) : 'desc';
		if ( ! in_array( $order, array( 'asc', 'desc' ), true ) ) {
			$errors[] = 'order';
			$order    = 'desc';
		}

		$query = new self(
			DateRange::resolve( $range, $from, $to, $now, $tz ),
			! empty( $section['location'] ) ? $location : null,
			$filters,
			$page,
			$per_page,
			$sort,
			$order,
			(bool) apply_filters( self::FILTER_INCLUDE_DEMO, false )
		);

		return array( $query, $errors );
	}

	/**
	 * A copy with some values changed (validation is the caller's job).
	 *
	 * @param array<string, mixed> $changes Any of: filters, page, per_page, sort, order, location.
	 */
	public function with( array $changes ): self {
		$range = array(
			'preset'     => $this->preset,
			'from'       => $this->local_from,
			'to'         => $this->local_to,
			'prior_from' => $this->local_prior_from,
			'prior_to'   => $this->local_prior_to,
		);

		return new self(
			$range,
			array_key_exists( 'location', $changes ) ? ( null === $changes['location'] ? null : (int) $changes['location'] ) : $this->location,
			array_key_exists( 'filters', $changes ) && is_array( $changes['filters'] ) ? $changes['filters'] : $this->filters,
			isset( $changes['page'] ) ? max( 1, (int) $changes['page'] ) : $this->page,
			isset( $changes['per_page'] ) ? min( self::MAX_PER_PAGE, max( 1, (int) $changes['per_page'] ) ) : $this->per_page,
			isset( $changes['sort'] ) ? (string) $changes['sort'] : $this->sort,
			isset( $changes['order'] ) ? ( 'asc' === $changes['order'] ? 'asc' : 'desc' ) : $this->order,
			$this->include_demo
		);
	}

	/**
	 * The range's label: "This month", "Last September", "Q3 2026", or the
	 * dates of a custom range.
	 */
	public function label(): string {
		if ( DateRange::CUSTOM === $this->preset ) {
			return DateRange::span_label( $this->local_from, $this->local_to );
		}

		// A "last X" label names the period before "now"; anchoring on the day
		// after the range makes it name THIS range, whenever it is asked.
		$named  = in_array( $this->preset, array( DateRange::LAST_MONTH, DateRange::LAST_QUARTER, DateRange::LAST_YEAR ), true );
		$anchor = $named ? $this->local_to->modify( '+1 day' ) : $this->local_to;

		return DateRange::labels( $anchor, $this->timezone() )[ $this->preset ] ?? '';
	}

	/**
	 * The comparison label, with "vs": "vs September" (catalog §9.3).
	 */
	public function prior_label(): string {
		return sprintf(
			/* translators: %s: the comparison period, e.g. "September" or "the previous 30 days". */
			__( 'vs %s', 'gather-grove-core' ),
			$this->comparison()
		);
	}

	/**
	 * The comparison period's bare name, for the delta line: "September".
	 */
	public function comparison(): string {
		return DateRange::comparison_name( $this->preset, $this->local_prior_from, $this->local_prior_to );
	}

	/** Range start, studio time. */
	public function local_from(): DateTimeImmutable {
		return $this->local_from;
	}

	/** Range end, studio time. */
	public function local_to(): DateTimeImmutable {
		return $this->local_to;
	}

	/** Comparison start, studio time. */
	public function local_prior_from(): DateTimeImmutable {
		return $this->local_prior_from;
	}

	/** Comparison end, studio time. */
	public function local_prior_to(): DateTimeImmutable {
		return $this->local_prior_to;
	}

	/** The studio timezone the range was resolved in. */
	public function timezone(): DateTimeZone {
		return $this->local_from->getTimezone();
	}

	/**
	 * One declared filter's value, or a default.
	 *
	 * @param string $key           The filter key.
	 * @param mixed  $default_value Returned when the filter is not set.
	 * @return mixed
	 */
	public function filter( string $key, $default_value = null ) {
		return $this->filters[ $key ] ?? $default_value;
	}

	/** Inclusive calendar days in the range. */
	public function days(): int {
		return DateRange::days( $this->local_from, $this->local_to );
	}

	/**
	 * The bucket size a series uses for this range (spec §4.3): days up to a
	 * month, weeks up to half a year, months beyond.
	 */
	public function bucket(): string {
		$days = $this->days();
		if ( $days <= 31 ) {
			return 'day';
		}

		return $days <= 183 ? 'week' : 'month';
	}

	/**
	 * Every bucket's first day (`Y-m-d`, studio time) for this range — the
	 * x-axis a series section fills. Weeks start on Monday; the first bucket
	 * may begin before the range does.
	 *
	 * @param bool $prior The comparison window's buckets instead.
	 * @return list<string>
	 */
	public function buckets( bool $prior = false ): array {
		$from   = $prior ? $this->local_prior_from : $this->local_from;
		$to     = $prior ? $this->local_prior_to : $this->local_to;
		$bucket = $this->bucket();

		if ( 'week' === $bucket ) {
			$cursor = $from->modify( '-' . ( (int) $from->format( 'N' ) - 1 ) . ' days' );
			$step   = '+7 days';
		} elseif ( 'month' === $bucket ) {
			$cursor = $from->setDate( (int) $from->format( 'Y' ), (int) $from->format( 'n' ), 1 );
			$step   = '+1 month';
		} else {
			$cursor = $from;
			$step   = '+1 day';
		}

		$out = array();
		for ( $n = 0; $cursor <= $to && $n < 4000; $n++ ) {
			$out[]  = $cursor->format( 'Y-m-d' );
			$cursor = $cursor->modify( $step );
		}

		return $out;
	}

	/**
	 * The query as plain data: the REST response's `query`, and the cache key.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		$filters = $this->filters;
		ksort( $filters );

		return array(
			'preset'       => $this->preset,
			'label'        => $this->label(),
			'prior_label'  => $this->prior_label(),
			'from'         => $this->from->format( 'Y-m-d\TH:i:s\Z' ),
			'to'           => $this->to->format( 'Y-m-d\TH:i:s\Z' ),
			'prior_from'   => $this->prior_from->format( 'Y-m-d\TH:i:s\Z' ),
			'prior_to'     => $this->prior_to->format( 'Y-m-d\TH:i:s\Z' ),
			'bucket'       => $this->bucket(),
			'location'     => $this->location,
			'filters'      => $filters,
			'page'         => $this->page,
			'per_page'     => $this->per_page,
			'sort'         => $this->sort,
			'order'        => $this->order,
			'include_demo' => $this->include_demo,
		);
	}

	/**
	 * A stable hash of everything that changes a section's answer.
	 * Labels are left out on purpose; the locale is added by the cache key.
	 */
	public function hash(): string {
		$data = $this->to_array();
		unset( $data['label'], $data['prior_label'] );

		return md5( (string) wp_json_encode( $data ) );
	}

	/**
	 * The URL parameters that reproduce this query's range (for links).
	 *
	 * @return array<string, string>
	 */
	public function range_args(): array {
		$args = array( 'range' => $this->preset );
		if ( DateRange::CUSTOM === $this->preset ) {
			$args['from'] = $this->local_from->format( 'Y-m-d' );
			$args['to']   = $this->local_to->format( 'Y-m-d' );
		}

		return $args;
	}

	/**
	 * A positive integer from a request value, or null when it is not one.
	 *
	 * @param mixed $value         The raw value.
	 * @param int   $default_value Returned for an empty value.
	 */
	private static function positive_int( $value, int $default_value ): ?int {
		if ( null === $value || '' === $value ) {
			return $default_value;
		}
		if ( is_int( $value ) ) {
			return $value >= 1 ? $value : null;
		}
		if ( is_string( $value ) && 1 === preg_match( '/^[1-9]\d{0,6}$/', $value ) ) {
			return (int) $value;
		}

		return null;
	}
}
