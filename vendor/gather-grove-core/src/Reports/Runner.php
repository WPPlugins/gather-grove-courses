<?php
/**
 * Runs one section: locked check, cache, the plugin's `data` callback, and
 * the shape check on what came back.
 *
 * @package GatherGrove\Core\Reports
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Reports;

use GatherGrove\Core\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * The only place a section's `data` runs. Core never queries a plugin's
 * tables (ADR 0018 point 1): it calls the callback the plugin registered and
 * checks the answer has the shape its `kind` promises (spec §4.3), so the
 * renderer and the export never meet a surprise.
 *
 * A callback that prints is buffered (shell §4.3's lesson); one that throws
 * shows "could not load" for that section only, is logged, and is not cached.
 */
final class Runner {

	public const STATE_OK     = 'ok';
	public const STATE_LOCKED = 'locked';
	public const STATE_ERROR  = 'error';

	private function __construct() {
	}

	/**
	 * Run a section for a query.
	 *
	 * @param array<string, mixed> $section A normalised section.
	 * @param Query                $query   Its query.
	 * @return array{state: string, data: array<string, mixed>, cached: bool, generated_at: int, locked: array<string, mixed>|null}
	 */
	public static function run( array $section, Query $query ): array {
		$locked = self::locked( $section );
		if ( null !== $locked ) {
			return array(
				'state'        => self::STATE_LOCKED,
				'data'         => array(),
				'cached'       => false,
				'generated_at' => time(),
				'locked'       => $locked,
			);
		}

		try {
			$result = Cache::remember(
				$section,
				$query,
				static fn (): array => self::normalise( (string) $section['kind'], self::call( $section, $query ) )
			);
		} catch ( \Throwable $e ) {
			Logger::warning(
				'Reports: a section data() callback threw',
				array(
					'section' => $section['id'],
					'error'   => $e->getMessage(),
				)
			);

			return array(
				'state'        => self::STATE_ERROR,
				'data'         => array(),
				'cached'       => false,
				'generated_at' => time(),
				'locked'       => null,
			);
		}

		return array(
			'state'        => self::STATE_OK,
			'data'         => $result['data'],
			'cached'       => $result['cached'],
			'generated_at' => $result['generated_at'],
			'locked'       => null,
		);
	}

	/**
	 * The plugin's notice for a section this site cannot show, or null.
	 * Shape: `[ 'message' => string, 'cta' => [ 'label' => string, 'href' => string ]? ]`.
	 *
	 * @param array<string, mixed> $section A normalised section.
	 * @return array{message: string, cta: array{label: string, href: string}|null}|null
	 */
	public static function locked( array $section ): ?array {
		if ( ! is_callable( $section['locked'] ?? null ) ) {
			return null;
		}

		try {
			$notice = call_user_func( $section['locked'] );
		} catch ( \Throwable $e ) {
			unset( $e );
			return null;
		}

		if ( ! is_array( $notice ) || ! is_string( $notice['message'] ?? null ) || '' === $notice['message'] ) {
			return null;
		}

		$cta = null;
		if ( is_array( $notice['cta'] ?? null ) && is_string( $notice['cta']['label'] ?? null ) && is_string( $notice['cta']['href'] ?? null ) ) {
			$cta = array(
				'label' => $notice['cta']['label'],
				'href'  => $notice['cta']['href'],
			);
		}

		return array(
			'message' => $notice['message'],
			'cta'     => $cta,
		);
	}

	/**
	 * Call `data`, buffered; whatever it prints is discarded.
	 *
	 * @param array<string, mixed> $section A normalised section.
	 * @param Query                $query   Its query.
	 * @return mixed
	 */
	private static function call( array $section, Query $query ) {
		ob_start();
		try {
			$data = call_user_func( $section['data'], $query );
		} finally {
			$printed = (string) ob_get_clean();
		}

		if ( '' !== trim( $printed ) && function_exists( '_doing_it_wrong' ) ) {
			_doing_it_wrong(
				esc_html( 'report section data (' . $section['id'] . ')' ),
				esc_html( 'A report section data() callback must return its array, not print. The printed output was discarded. See reports-hub-spec-draft.md §4.3.' ),
				'0.76.0'
			);
		}

		return $data;
	}

	/**
	 * Coerce a callback's answer to its kind's shape (spec §4.3). Unknown
	 * keys are dropped; missing ones get empty defaults.
	 *
	 * @param string $kind A section kind.
	 * @param mixed  $data The callback's return.
	 * @return array<string, mixed>
	 */
	public static function normalise( string $kind, $data ): array {
		$data = is_array( $data ) ? $data : array();

		$day_zero = $data['day_zero'] ?? false;

		$common = array(
			// true, or the section's own welcome sentence.
			'day_zero' => is_string( $day_zero ) && '' !== trim( $day_zero ) ? $day_zero : ! empty( $day_zero ),
			'note'     => is_string( $data['note'] ?? null ) ? $data['note'] : '',
		);

		switch ( $kind ) {
			case Sections::KIND_METRICS:
				return $common + array( 'items' => self::metric_items( $data['items'] ?? array() ) );

			case Sections::KIND_SERIES:
				return $common + self::series( $data );

			default:
				return $common + self::table( $data, Sections::KIND_LIST === $kind );
		}
	}

	/**
	 * @param mixed $items Raw metric items.
	 * @return list<array<string, mixed>>
	 */
	private static function metric_items( $items ): array {
		if ( ! is_array( $items ) ) {
			return array();
		}

		$out = array();
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || ! is_string( $item['key'] ?? null ) || '' === $item['key'] ) {
				continue;
			}
			$format = in_array( $item['format'] ?? '', Format::METRIC_FORMATS, true ) ? $item['format'] : Format::COUNT;

			$out[] = array(
				'key'     => $item['key'],
				'label'   => is_scalar( $item['label'] ?? null ) ? (string) $item['label'] : $item['key'],
				'value'   => is_numeric( $item['value'] ?? null ) ? $item['value'] + 0 : null,
				'format'  => $format,
				'prior'   => is_numeric( $item['prior'] ?? null ) ? $item['prior'] + 0 : null,
				'help'    => is_string( $item['help'] ?? null ) ? $item['help'] : '',
				'better'  => 'down' === ( $item['better'] ?? 'up' ) ? 'down' : 'up',
				// The calm line shown in place of a null value (0.76.2).
				'empty'   => is_string( $item['empty'] ?? null ) ? $item['empty'] : '',
				// false: a value with no comparison period (no delta line).
				'compare' => false !== ( $item['compare'] ?? true ),
			);
		}

		return $out;
	}

	/**
	 * @param array<string, mixed> $data Raw series data.
	 * @return array<string, mixed>
	 */
	private static function series( array $data ): array {
		$buckets = array();
		foreach ( (array) ( $data['buckets'] ?? array() ) as $bucket ) {
			if ( is_scalar( $bucket ) ) {
				$buckets[] = (string) $bucket;
			}
		}
		$count = count( $buckets );

		$lines = array();
		foreach ( (array) ( $data['lines'] ?? array() ) as $line ) {
			if ( ! is_array( $line ) || ! is_string( $line['key'] ?? null ) ) {
				continue;
			}
			$entry = array(
				'key'    => $line['key'],
				'label'  => is_scalar( $line['label'] ?? null ) ? (string) $line['label'] : $line['key'],
				'format' => in_array( $line['format'] ?? '', Format::METRIC_FORMATS, true ) ? $line['format'] : Format::COUNT,
				'values' => self::numbers( $line['values'] ?? array(), $count ),
			);
			if ( isset( $line['prior'] ) && is_array( $line['prior'] ) ) {
				$entry['prior'] = self::numbers( $line['prior'], $count );
			}
			$lines[] = $entry;
		}

		return array(
			'buckets' => $buckets,
			'lines'   => $lines,
			'chart'   => 'bar' === ( $data['chart'] ?? 'line' ) ? 'bar' : 'line',
		);
	}

	/**
	 * A list of numbers (or nulls) exactly $count long.
	 *
	 * @param mixed $values Raw values.
	 * @return list<int|float|null>
	 */
	private static function numbers( $values, int $count ): array {
		$values = is_array( $values ) ? array_values( $values ) : array();
		$out    = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$out[] = isset( $values[ $i ] ) && is_numeric( $values[ $i ] ) ? $values[ $i ] + 0 : null;
		}

		return $out;
	}

	/**
	 * @param array<string, mixed> $data    Raw table/list data.
	 * @param bool                 $is_list A list (rows may carry person/href).
	 * @return array<string, mixed>
	 */
	private static function table( array $data, bool $is_list ): array {
		$columns = array();
		foreach ( (array) ( $data['columns'] ?? array() ) as $column ) {
			if ( ! is_array( $column ) || ! is_string( $column['key'] ?? null ) || '' === $column['key'] ) {
				continue;
			}
			$columns[] = array(
				'key'      => $column['key'],
				'label'    => is_scalar( $column['label'] ?? null ) ? (string) $column['label'] : $column['key'],
				'format'   => in_array( $column['format'] ?? '', Format::COLUMN_FORMATS, true ) ? $column['format'] : Format::TEXT,
				'sortable' => ! empty( $column['sortable'] ),
			);
		}

		$rows = array();
		foreach ( (array) ( $data['rows'] ?? array() ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$clean = array();
			foreach ( $columns as $column ) {
				$value                   = $row[ $column['key'] ] ?? null;
				$clean[ $column['key'] ] = is_scalar( $value ) ? $value : null;
			}
			// What the CSV says instead of the screen (0.76.2): a raw date or
			// a slug where the screen shows a label. Known columns, scalars only.
			if ( isset( $row['csv'] ) && is_array( $row['csv'] ) ) {
				$csv = array_intersect_key( array_filter( $row['csv'], 'is_scalar' ), $clean );
				if ( array() !== $csv ) {
					$clean['csv'] = $csv;
				}
			}
			if ( $is_list ) {
				if ( isset( $row['person'] ) && is_array( $row['person'] ) ) {
					$clean['person'] = array_filter( $row['person'], 'is_scalar' );
				}
				if ( is_string( $row['href'] ?? null ) && '' !== $row['href'] ) {
					$clean['href'] = $row['href'];
				}
				// Values the row's actions need, never shown or exported (0.76.2).
				if ( isset( $row['meta'] ) && is_array( $row['meta'] ) ) {
					$clean['meta'] = array_filter( $row['meta'], 'is_scalar' );
				}
			}
			$rows[] = $clean;
		}

		// The CSV's column order when it differs from the screen's (0.76.2):
		// known column keys only, and every column still exported.
		$keys  = array_column( $columns, 'key' );
		$order = array();
		foreach ( (array) ( $data['export_order'] ?? array() ) as $key ) {
			if ( is_string( $key ) && in_array( $key, $keys, true ) && ! in_array( $key, $order, true ) ) {
				$order[] = $key;
			}
		}
		if ( array() !== $order ) {
			$order = array_merge( $order, array_values( array_diff( $keys, $order ) ) );
		}

		return array(
			'columns'      => $columns,
			'rows'         => $rows,
			'total'        => is_numeric( $data['total'] ?? null ) ? max( 0, (int) $data['total'] ) : count( $rows ),
			'export_order' => $order,
		);
	}
}
