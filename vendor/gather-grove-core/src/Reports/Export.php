<?php
/**
 * CSV export of any section, through admin-post.
 *
 * @package GatherGrove\Core\Reports
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Reports;

defined( 'ABSPATH' ) || exit;

/**
 * "Every list leaves" (spec §2.3, §4.7): any section with `export` streams a
 * CSV built with the range and filters it was showing. A GET to
 * `admin-post.php?action=gather_grove_reports_export&section=…` with a nonce;
 * the hub's capability and the section's own are both required.
 *
 * A list is read page by page through its own `data` callback (100 rows at a
 * time, the contract's cap), so an export is exactly the rows the list pages
 * through, and core still never queries a plugin's tables.
 */
final class Export {

	/** The admin-post action. */
	public const ACTION = 'gather_grove_reports_export';

	/** The nonce action (one per section). */
	public const NONCE_ACTION = 'gather_grove_reports_export';

	/** A ceiling on pages read, so a callback that ignores `page` cannot loop forever. */
	public const MAX_PAGES = 500;

	/**
	 * Whether hooks were registered this request.
	 *
	 * @var bool
	 */
	private static bool $hooked = false;

	private function __construct() {
	}

	/**
	 * Wire the admin-post handler. Idempotent.
	 */
	public static function register_hooks(): void {
		if ( self::$hooked ) {
			return;
		}
		self::$hooked = true;

		// Zero accepted args: WordPress hands a lone callback '' when the hook
		// fires with none (the 0.63.1 WordingPage lesson).
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ), 10, 0 );
	}

	/**
	 * The export URL for a section and query.
	 *
	 * @param string $section_id A section id.
	 * @param Query  $query      The query the section is showing.
	 */
	public static function url( string $section_id, Query $query ): string {
		$args = array(
			'action'  => self::ACTION,
			'section' => $section_id,
		) + $query->range_args();

		if ( null !== $query->location ) {
			$args['location'] = $query->location;
		}
		if ( array() !== $query->filters ) {
			$args['f'] = $query->filters;
		}
		if ( '' !== $query->sort ) {
			$args['orderby'] = $query->sort;
			$args['order']   = $query->order;
		}
		$args['_wpnonce'] = wp_create_nonce( self::NONCE_ACTION . '|' . $section_id );

		return admin_url( 'admin-post.php' ) . '?' . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * The admin-post handler: capability, nonce, section, then the stream.
	 *
	 * @param mixed $finish Test seam: a callable receiving ( $filename, $header, $rows )
	 *                      instead of streaming. Anything else streams and exits.
	 */
	public static function handle( $finish = null ): void {
		if ( ! current_user_can( Capability::NAME ) ) {
			wp_die( esc_html__( 'You are not allowed to export reports.', 'gather-grove-core' ), '', array( 'response' => 403 ) );
		}

		$section_id = isset( $_GET['section'] ) && is_string( $_GET['section'] ) ? sanitize_text_field( wp_unslash( $_GET['section'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the nonce names the section; it is checked next.
		check_admin_referer( self::NONCE_ACTION . '|' . $section_id );

		$section = Sections::current()->get( $section_id );
		if ( null === $section || empty( $section['export'] ) || ! Sections::can_view( $section ) ) {
			wp_die( esc_html__( 'That report cannot be exported.', 'gather-grove-core' ), '', array( 'response' => 404 ) );
		}

		$request  = wp_unslash( $_GET );
		$location = LocationContext::current( is_array( $request ) ? array( LocationContext::QUERY_ARG => $request['location'] ?? 'all' ) : null );

		[ $query ] = Query::build(
			array(
				'range'   => $request['range'] ?? null,
				'from'    => $request['from'] ?? null,
				'to'      => $request['to'] ?? null,
				'filters' => $request['f'] ?? array(),
				'sort'    => $request['orderby'] ?? '',
				'order'   => $request['order'] ?? 'desc',
			),
			$section,
			$location
		);

		[ $header, $rows ] = self::collect( $section, $query );
		$filename          = self::filename( $section, $query );

		if ( is_callable( $finish ) ) {
			$finish( $filename, $header, $rows );
			return;
		}

		Csv::stream( $filename, $header, $rows );
	}

	/**
	 * The header row and data rows for a section, as plain values.
	 *
	 * @param array<string, mixed> $section A normalised section.
	 * @param Query                $query   The query.
	 * @return array{0: list<string>, 1: list<list<mixed>>}
	 */
	public static function collect( array $section, Query $query ): array {
		switch ( $section['kind'] ) {
			case Sections::KIND_METRICS:
				$data = Runner::run( $section, $query )['data'];
				$rows = array();
				foreach ( (array) ( $data['items'] ?? array() ) as $item ) {
					$rows[] = array( $item['label'], Format::raw( $item['value'], $item['format'] ), Format::raw( $item['prior'], $item['format'] ) );
				}
				return array(
					array(
						__( 'Metric', 'gather-grove-core' ),
						$query->label(),
						$query->prior_label(),
					),
					$rows,
				);

			case Sections::KIND_SERIES:
				$data   = Runner::run( $section, $query )['data'];
				$lines  = (array) ( $data['lines'] ?? array() );
				$header = array( __( 'Period', 'gather-grove-core' ) );
				foreach ( $lines as $line ) {
					$header[] = (string) $line['label'];
				}
				$rows = array();
				foreach ( (array) ( $data['buckets'] ?? array() ) as $i => $bucket ) {
					$row = array( $bucket );
					foreach ( $lines as $line ) {
						$row[] = Format::raw( $line['values'][ $i ] ?? null, (string) $line['format'] );
					}
					$rows[] = $row;
				}
				return array( $header, $rows );
		}

		// Table / list: every page.
		$header  = array();
		$rows    = array();
		$columns = array();
		for ( $page = 1; $page <= self::MAX_PAGES; $page++ ) {
			$run = Runner::run(
				$section,
				$query->with(
					array(
						'page'     => $page,
						'per_page' => Query::MAX_PER_PAGE,
					)
				)
			);
			if ( Runner::STATE_OK !== $run['state'] ) {
				break;
			}

			$data = $run['data'];
			if ( array() === $columns ) {
				$columns = (array) ( $data['columns'] ?? array() );
				// A section may export its columns in another order (0.76.2).
				$order = (array) ( $data['export_order'] ?? array() );
				if ( array() !== $order ) {
					$by_key  = array_column( $columns, null, 'key' );
					$columns = array_values( array_filter( array_map( static fn ( $key ) => $by_key[ $key ] ?? null, $order ) ) );
				}
				foreach ( $columns as $column ) {
					$header[] = (string) $column['label'];
				}
			}

			$page_rows = (array) ( $data['rows'] ?? array() );
			foreach ( $page_rows as $row ) {
				$line = array();
				foreach ( $columns as $column ) {
					$key    = $column['key'];
					$line[] = isset( $row['csv'] ) && array_key_exists( $key, (array) $row['csv'] )
						? $row['csv'][ $key ]
						: Format::raw( $row[ $key ] ?? null, (string) $column['format'] );
				}
				$rows[] = $line;
			}

			$total = (int) ( $data['total'] ?? 0 );
			if ( array() === $page_rows || count( $rows ) >= $total ) {
				break;
			}
		}

		return array( $header, $rows );
	}

	/**
	 * "booking-transactions-this-month.csv": the section and the range label.
	 *
	 * @param array<string, mixed> $section A normalised section.
	 * @param Query                $query   The query.
	 */
	public static function filename( array $section, Query $query ): string {
		$slug = sanitize_title( str_replace( '.', '-', (string) $section['id'] ) . '-' . $query->label() );

		return ( '' !== $slug ? $slug : 'report' ) . '.csv';
	}
}
