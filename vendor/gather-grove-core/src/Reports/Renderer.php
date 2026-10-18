<?php
/**
 * Section HTML: the one renderer for first paint and for lazy REST bodies.
 *
 * @package GatherGrove\Core\Reports
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Reports;

defined( 'ABSPATH' ) || exit;

/**
 * Builds a section's card from its {@see Runner} result, applying the hub-wide
 * conventions (spec §5): tooltips, em-dash empty values, named deltas, number
 * formats, sentence-case chrome, calm empty states.
 *
 * Every value is escaped where it is placed, and the hub echoes the result
 * through `wp_kses( $html, Renderer::allowed_html() )` as well, so the REST
 * response's `html` and the first paint are the same, equally safe markup.
 *
 * The context array every method takes:
 *  - `url`      fn( array $args ): string — a hub URL with the current range;
 *  - `focus`    bool — the single-section view (filters, paging, sorting live);
 *  - `location` int|null — the location context;
 *  - `sections` Sections — to resolve drill targets.
 */
final class Renderer {

	/** Rows a list shows inside a group, before "View all". */
	public const PREVIEW_ROWS = 10;

	/**
	 * Counter for unique element ids within one response.
	 *
	 * @var int
	 */
	private static int $uid = 0;

	private function __construct() {
	}

	/**
	 * The tags and attributes the hub's markup uses.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function allowed_html(): array {
		$common = array(
			'class'            => true,
			'id'               => true,
			'role'             => true,
			'hidden'           => true,
			'title'            => true,
			'aria-label'       => true,
			'aria-labelledby'  => true,
			'aria-describedby' => true,
			'aria-controls'    => true,
			'aria-expanded'    => true,
			'aria-hidden'      => true,
			'aria-current'     => true,
			'aria-live'        => true,
			'aria-busy'        => true,
			'aria-sort'        => true,
			'tabindex'         => true,
			'data-*'           => true,
		);

		$tags = array( 'div', 'section', 'header', 'footer', 'nav', 'h1', 'h2', 'h3', 'p', 'span', 'strong', 'em', 'small', 'ul', 'ol', 'li', 'table', 'caption', 'thead', 'tbody', 'tfoot', 'tr', 'fieldset', 'legend', 'hr', 'canvas', 'dl', 'dt', 'dd' );

		$allowed = array();
		foreach ( $tags as $tag ) {
			$allowed[ $tag ] = $common;
		}

		$allowed['a']        = $common + array(
			'href'     => true,
			'download' => true,
			'rel'      => true,
		);
		$allowed['th']       = $common + array(
			'scope'   => true,
			'colspan' => true,
		);
		$allowed['td']       = $common + array( 'colspan' => true );
		$allowed['canvas']   = $common + array(
			'width'  => true,
			'height' => true,
		);
		$allowed['button']   = $common + array(
			'type'     => true,
			'name'     => true,
			'value'    => true,
			'disabled' => true,
		);
		$allowed['form']     = $common + array(
			'method' => true,
			'action' => true,
		);
		$allowed['label']    = $common + array( 'for' => true );
		$allowed['input']    = $common + array(
			'type'     => true,
			'name'     => true,
			'value'    => true,
			'checked'  => true,
			'min'      => true,
			'max'      => true,
			'disabled' => true,
		);
		$allowed['select']   = $common + array(
			'name'     => true,
			'multiple' => true,
			'disabled' => true,
			'size'     => true,
		);
		$allowed['option']   = array(
			'value'    => true,
			'selected' => true,
			'disabled' => true,
		);
		$allowed['optgroup'] = array( 'label' => true );

		return $allowed;
	}

	/**
	 * A section's whole card. With a null $run the body is a placeholder the
	 * hub script fills from REST when it scrolls into view.
	 *
	 * @param array<string, mixed>      $section A normalised section.
	 * @param Query                     $query   Its query.
	 * @param array<string, mixed>|null $run     Runner::run() output, or null to lazy-load.
	 * @param array<string, mixed>      $ctx     Render context (class docblock).
	 */
	public static function card( array $section, Query $query, ?array $run, array $ctx ): string {
		$id    = self::dom_id( (string) $section['id'] );
		$title = Sections::text( $section['title'] );

		$html  = '<section class="gg-reports-section gg-reports-section--' . esc_attr( (string) $section['kind'] ) . '" id="' . esc_attr( $id ) . '" data-gg-report-section="' . esc_attr( (string) $section['id'] ) . '" aria-labelledby="' . esc_attr( $id . '-title' ) . '">';
		$html .= '<header class="gg-reports-section__head">';
		$html .= '<h2 class="gg-reports-section__title" id="' . esc_attr( $id . '-title' ) . '">' . esc_html( $title ) . self::help( Sections::text( $section['help'] ) ) . '</h2>';
		$html .= self::tools( $section, $query, $ctx, $title );
		$html .= '</header>';

		if ( null === $run ) {
			$html .= '<div class="gg-reports-section__body is-loading" data-gg-report-body data-gg-report-lazy data-gg-report-id="' . esc_attr( (string) $section['id'] ) . '" data-gg-report-params="' . esc_attr( self::rest_params( $section, $query, $ctx ) ) . '" aria-busy="true">';
			$html .= '<p class="gg-reports-loading">' . esc_html__( 'Loading…', 'gather-grove-core' ) . '</p>';
			$html .= '</div>';
		} else {
			$html .= '<div class="gg-reports-section__body" data-gg-report-body>' . self::body( $section, $query, $run, $ctx ) . '</div>';
		}

		if ( ! empty( $ctx['location'] ) && empty( $section['location'] ) ) {
			$html .= '<p class="gg-reports-note gg-reports-note--location">' . esc_html__( 'All locations', 'gather-grove-core' ) . '</p>';
		}

		return $html . '</section>';
	}

	/**
	 * A section's body for a run result — what REST returns as `html`.
	 *
	 * @param array<string, mixed> $section A normalised section.
	 * @param Query                $query   Its query.
	 * @param array<string, mixed> $run     Runner::run() output.
	 * @param array<string, mixed> $ctx     Render context.
	 */
	public static function body( array $section, Query $query, array $run, array $ctx ): string {
		if ( Runner::STATE_LOCKED === $run['state'] ) {
			return self::locked( (array) $run['locked'] );
		}
		if ( Runner::STATE_ERROR === $run['state'] ) {
			return '<p class="gg-reports-empty gg-reports-empty--error">' . esc_html__( 'This report could not load. Try again in a moment.', 'gather-grove-core' ) . '</p>';
		}

		$data = (array) $run['data'];
		if ( ! empty( $data['day_zero'] ) ) {
			// A section may word its own welcome (`day_zero` as a string).
			$welcome = is_string( $data['day_zero'] ) ? $data['day_zero'] : __( 'Numbers appear here as soon as there is activity to count.', 'gather-grove-core' );

			return '<div class="gg-reports-welcome"><p><strong>' . esc_html__( 'Nothing to report yet.', 'gather-grove-core' ) . '</strong></p><p>' . esc_html( $welcome ) . '</p></div>';
		}

		switch ( $section['kind'] ) {
			case Sections::KIND_METRICS:
				$html = self::metrics( $section, $query, (array) ( $data['items'] ?? array() ), $ctx );
				break;
			case Sections::KIND_SERIES:
				$html = self::series( $section, $query, $data );
				break;
			default:
				$html = self::table( $section, $query, $data, $ctx );
		}

		if ( '' !== ( $data['note'] ?? '' ) ) {
			$html .= '<p class="gg-reports-note">' . esc_html( (string) $data['note'] ) . '</p>';
		}

		return $html;
	}

	/**
	 * The Overview headline row: one promoted metric per group.
	 *
	 * @param list<array{group: string, section: array<string, mixed>, item: array<string, mixed>, href: string}> $headlines Prepared headlines.
	 * @param Query                                                                                               $query     The hub query.
	 */
	public static function headline_row( array $headlines, Query $query ): string {
		if ( array() === $headlines ) {
			return '';
		}

		$html = '<section class="gg-reports-headlines" aria-label="' . esc_attr__( 'Headline numbers', 'gather-grove-core' ) . '"><ul class="gg-reports-metrics gg-reports-metrics--headline">';
		foreach ( $headlines as $headline ) {
			$html .= self::metric( $headline['item'], $query, $headline['href'], true, Groups::label( $headline['group'] ) );
		}

		return $html . '</ul></section>';
	}

	/**
	 * The calm empty line for a quiet range (catalog §9.2).
	 */
	public static function empty_line(): string {
		return '<p class="gg-reports-empty">' . esc_html__( 'No data in this range. Try expanding the date selector above.', 'gather-grove-core' ) . '</p>';
	}

	/**
	 * A "?" button and its tooltip (catalog §9.1). Empty text, no button.
	 *
	 * The pair sits in its own inline wrapper so the tooltip is positioned
	 * against the "?" and opens ABOVE it: a metric's label sits on top of its
	 * value, so a tooltip that opened downward covered the very number it
	 * explains (0.76.2). The button keeps `aria-describedby` on the tooltip,
	 * so a screen reader reads it on focus whether or not it is shown.
	 *
	 * @param string $text The tooltip.
	 */
	public static function help( string $text ): string {
		if ( '' === trim( $text ) ) {
			return '';
		}

		$tip = 'gg-reports-tip-' . ( ++self::$uid );

		return ' <span class="gg-reports-help-wrap"><button type="button" class="gg-reports-help" data-gg-reports-help aria-expanded="false" aria-controls="' . esc_attr( $tip ) . '" aria-describedby="' . esc_attr( $tip ) . '">'
			. '<span aria-hidden="true">?</span><span class="screen-reader-text">' . esc_html__( 'What this means', 'gather-grove-core' ) . '</span></button>'
			. '<span class="gg-reports-tip" id="' . esc_attr( $tip ) . '" role="tooltip" hidden>' . esc_html( $text ) . '</span></span>';
	}

	/**
	 * The element id a section's card uses.
	 *
	 * @param string $section_id A section id.
	 */
	public static function dom_id( string $section_id ): string {
		return 'gg-report-' . str_replace( '.', '--', $section_id );
	}

	// Kinds.

	/**
	 * @param array<string, mixed>       $section A normalised section.
	 * @param Query                      $query   Its query.
	 * @param list<array<string, mixed>> $items   Normalised metric items.
	 * @param array<string, mixed>       $ctx     Render context.
	 */
	private static function metrics( array $section, Query $query, array $items, array $ctx ): string {
		if ( array() === $items ) {
			return self::empty_line();
		}

		$html = '<ul class="gg-reports-metrics">';
		foreach ( $items as $item ) {
			$html .= self::metric( $item, $query, self::drill_url( $section, (string) $item['key'], $ctx ), false, '' );
		}

		return $html . '</ul>';
	}

	/**
	 * One metric: label (+ tooltip), value (a link when it drills), delta.
	 *
	 * A metric with no value (`null`) shows ONE calm line in place of the
	 * value and its delta — the item's `empty` text ("Nothing outstanding"),
	 * else "Nothing in this range" — never an em-dash value with a second
	 * em-dash delta under it (0.76.2). A metric that declares
	 * `compare => false` (a count "as of today", which has no comparison
	 * period) shows its value without a delta line.
	 *
	 * @param array<string, mixed> $item     A normalised metric item.
	 * @param Query                $query    The query (for the comparison name).
	 * @param string               $href     Drill URL, or ''.
	 * @param bool                 $headline Abbreviate large values.
	 * @param string               $eyebrow  A small line above the label (the group, on Overview).
	 */
	private static function metric( array $item, Query $query, string $href, bool $headline, string $eyebrow ): string {
		$html = '<li class="gg-reports-metric' . ( null === $item['value'] ? ' is-empty' : '' ) . '">';
		if ( '' !== $eyebrow ) {
			$html .= '<span class="gg-reports-metric__group">' . esc_html( $eyebrow ) . '</span>';
		}
		$html .= '<span class="gg-reports-metric__label">' . esc_html( (string) $item['label'] ) . self::help( (string) $item['help'] ) . '</span>';

		if ( null === $item['value'] ) {
			$empty = '' !== ( $item['empty'] ?? '' ) ? (string) $item['empty'] : __( 'Nothing in this range', 'gather-grove-core' );

			return $html . '<span class="gg-reports-metric__empty">' . esc_html( $empty ) . '</span></li>';
		}

		$value = Format::value( $item['value'], (string) $item['format'], $headline );
		if ( '' !== $href ) {
			$html .= '<a class="gg-reports-metric__value" href="' . esc_url( $href ) . '">' . esc_html( $value ) . '</a>';
		} else {
			$html .= '<span class="gg-reports-metric__value">' . esc_html( $value ) . '</span>';
		}

		if ( false === ( $item['compare'] ?? true ) ) {
			return $html . '</li>';
		}

		$delta = Format::delta( $item['value'], $item['prior'], (string) $item['format'], $query->comparison(), (string) $item['better'] );
		if ( '' === $delta['text'] ) {
			return $html . '</li>';
		}

		$html .= '<span class="gg-reports-delta gg-reports-delta--' . esc_attr( $delta['direction'] ) . ' gg-reports-delta--' . esc_attr( $delta['tone'] ) . '">' . esc_html( $delta['text'] ) . '</span>';

		return $html . '</li>';
	}

	/**
	 * A series: a canvas `gg-chart` mounts, and the same numbers as a table
	 * for screen readers.
	 *
	 * @param array<string, mixed> $section A normalised section.
	 * @param Query                $query   Its query.
	 * @param array<string, mixed> $data    Normalised series data.
	 */
	private static function series( array $section, Query $query, array $data ): string {
		$buckets = (array) ( $data['buckets'] ?? array() );
		$lines   = (array) ( $data['lines'] ?? array() );

		$has_value = false;
		foreach ( $lines as $line ) {
			foreach ( array_merge( $line['values'], $line['prior'] ?? array() ) as $v ) {
				if ( null !== $v && 0 != $v ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- 0 and 0.0 alike.
					$has_value = true;
					break 2;
				}
			}
		}
		if ( array() === $buckets || array() === $lines || ! $has_value ) {
			return self::empty_line();
		}

		$labels = array();
		foreach ( $buckets as $bucket ) {
			$labels[] = self::bucket_label( (string) $bucket, $query );
		}

		$config = array(
			'type'       => $data['chart'] ?? 'line',
			'labels'     => $labels,
			'lines'      => array_map(
				static fn ( array $line ): array => array(
					'label'  => $line['label'],
					'format' => $line['format'],
					'values' => $line['values'],
					'prior'  => $line['prior'] ?? null,
				),
				$lines
			),
			'currency'   => Format::currency_code(),
			'priorLabel' => $query->prior_label(),
		);

		$title = Sections::text( $section['title'] );
		$html  = '<div class="gg-reports-chart"><canvas data-gg-chart="' . esc_attr( (string) wp_json_encode( $config ) ) . '" role="img" aria-label="' . esc_attr( $title ) . '"></canvas></div>';

		// The same numbers, for screen readers.
		$html .= '<table class="screen-reader-text"><caption>' . esc_html( $title ) . '</caption><thead><tr><th scope="col">' . esc_html__( 'Period', 'gather-grove-core' ) . '</th>';
		foreach ( $lines as $line ) {
			$html .= '<th scope="col">' . esc_html( (string) $line['label'] ) . '</th>';
		}
		$html .= '</tr></thead><tbody>';
		foreach ( $labels as $i => $label ) {
			$html .= '<tr><th scope="row">' . esc_html( $label ) . '</th>';
			foreach ( $lines as $line ) {
				$html .= '<td>' . esc_html( Format::value( $line['values'][ $i ] ?? null, (string) $line['format'] ) ) . '</td>';
			}
			$html .= '</tr>';
		}

		return $html . '</tbody></table>';
	}

	/**
	 * A table or list. Inside a group a list shows its first rows and a
	 * "View all" link; the focus view pages, sorts and filters.
	 *
	 * @param array<string, mixed> $section A normalised section.
	 * @param Query                $query   Its query.
	 * @param array<string, mixed> $data    Normalised table data.
	 * @param array<string, mixed> $ctx     Render context.
	 */
	private static function table( array $section, Query $query, array $data, array $ctx ): string {
		$columns = (array) ( $data['columns'] ?? array() );
		$rows    = (array) ( $data['rows'] ?? array() );
		$total   = (int) ( $data['total'] ?? count( $rows ) );
		$focus   = ! empty( $ctx['focus'] );
		$is_list = Sections::KIND_LIST === $section['kind'];

		if ( array() === $columns || array() === $rows ) {
			return self::empty_line();
		}

		$actions = $is_list && is_callable( $section['row_actions'] ?? null );

		$html = '<div class="gg-reports-table-wrap"><table class="widefat striped gg-reports-table"><thead><tr>';
		foreach ( $columns as $column ) {
			$numeric  = self::numeric( (string) $column['format'] );
			$sortable = $focus && $column['sortable'] && in_array( $column['key'], (array) $section['sortable'], true );
			$sorted   = $sortable && $query->sort === $column['key'];
			$aria     = $sorted ? ' aria-sort="' . ( 'asc' === $query->order ? 'ascending' : 'descending' ) . '"' : '';

			$html .= '<th scope="col" class="' . esc_attr( $numeric ? 'gg-reports-num' : '' ) . '"' . $aria . '>';
			if ( $sortable ) {
				$next  = $sorted && 'desc' === $query->order ? 'asc' : 'desc';
				$html .= '<a href="' . esc_url(
					self::focus_url(
						$section,
						$query,
						$ctx,
						array(
							'orderby' => $column['key'],
							'order'   => $next,
						)
					)
				) . '">' . esc_html( (string) $column['label'] ) . '<span aria-hidden="true">' . esc_html( $sorted ? ( 'asc' === $query->order ? ' ↑' : ' ↓' ) : '' ) . '</span></a>';
			} else {
				$html .= esc_html( (string) $column['label'] );
			}
			$html .= '</th>';
		}
		if ( $actions ) {
			$html .= '<th scope="col" class="gg-reports-actions">' . esc_html__( 'Actions', 'gather-grove-core' ) . '</th>';
		}
		$html .= '</tr></thead><tbody>';

		foreach ( $rows as $row ) {
			$html .= '<tr>';
			foreach ( $columns as $i => $column ) {
				$cell = esc_html( Format::value( $row[ $column['key'] ] ?? null, (string) $column['format'] ) );
				if ( $is_list && 0 === $i ) {
					$href = self::row_url( $row );
					if ( '' !== $href ) {
						$cell = '<a href="' . esc_url( $href ) . '">' . $cell . '</a>';
					}
				}
				$html .= '<td class="' . esc_attr( self::numeric( (string) $column['format'] ) ? 'gg-reports-num' : '' ) . '">' . $cell . '</td>';
			}
			if ( $actions ) {
				$html .= '<td class="gg-reports-actions">' . self::row_actions( $section, $row, $ctx ) . '</td>';
			}
			$html .= '</tr>';
		}
		$html .= '</tbody></table></div>';

		if ( $focus ) {
			$html .= self::pagination( $section, $query, $total, count( $rows ), $ctx );
		} elseif ( $total > count( $rows ) ) {
			$html .= '<p class="gg-reports-more"><a href="' . esc_url( self::focus_url( $section, $query, $ctx, array() ) ) . '">'
				. esc_html(
					sprintf(
						/* translators: %s: the number of rows, e.g. "View all 132". */
						__( 'View all %s', 'gather-grove-core' ),
						Format::number( (float) $total )
					)
				) . '</a></p>';
		}

		return $html;
	}

	// Pieces.

	/**
	 * The header's tools: filters, CSV export, PNG export.
	 *
	 * @param array<string, mixed> $section A normalised section.
	 * @param Query                $query   Its query.
	 * @param array<string, mixed> $ctx     Render context.
	 * @param string               $title   The resolved title.
	 */
	private static function tools( array $section, Query $query, array $ctx, string $title ): string {
		$html = '';

		if ( array() !== $section['filters'] ) {
			$html .= self::filters_form( $section, $query, $ctx );
		}

		if ( ! empty( $section['export'] ) ) {
			$html .= '<a class="button button-small gg-reports-export" href="' . esc_url( Export::url( (string) $section['id'], $query ) ) . '">' . esc_html__( 'Export CSV', 'gather-grove-core' ) . '</a>';
		}

		if ( Sections::KIND_SERIES === $section['kind'] ) {
			$file  = sanitize_title( $title . '-' . $query->label() );
			$html .= '<button type="button" class="button button-small gg-reports-png" data-gg-chart-png="' . esc_attr( '' !== $file ? $file : 'chart' ) . '">' . esc_html__( 'Export PNG', 'gather-grove-core' ) . '</button>';
		}

		return '' === $html ? '' : '<div class="gg-reports-section__tools">' . $html . '</div>';
	}

	/**
	 * A section's own filters (spec §4.5): a GET form that opens the section's
	 * focus view with the chosen values, so the result is a shareable URL.
	 *
	 * @param array<string, mixed> $section A normalised section.
	 * @param Query                $query   Its query.
	 * @param array<string, mixed> $ctx     Render context.
	 */
	private static function filters_form( array $section, Query $query, array $ctx ): string {
		$action = (string) call_user_func( $ctx['url'], array() );
		$parts  = wp_parse_url( $action );
		$base   = ( isset( $parts['scheme'], $parts['host'] ) ? $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) : '' ) . ( $parts['path'] ?? '' );
		$hidden = array();
		parse_str( (string) ( $parts['query'] ?? '' ), $hidden );
		$hidden['group']   = $section['group'];
		$hidden['section'] = $section['id'];
		unset( $hidden['f'], $hidden['paged'] );

		$html = '<form method="get" action="' . esc_url( $base ) . '" class="gg-reports-filters">';
		foreach ( $hidden as $name => $value ) {
			if ( is_scalar( $value ) ) {
				$html .= '<input type="hidden" name="' . esc_attr( (string) $name ) . '" value="' . esc_attr( (string) $value ) . '">';
			}
		}

		foreach ( $section['filters'] as $key => $filter ) {
			$field = 'gg-reports-filter-' . ( ++self::$uid );
			$label = Sections::text( $filter['label'] );
			$value = $query->filter( (string) $key );

			if ( 'boolean' === $filter['type'] ) {
				$html .= '<label class="gg-reports-filters__check" for="' . esc_attr( $field ) . '"><input type="checkbox" id="' . esc_attr( $field ) . '" name="' . esc_attr( 'f[' . $key . ']' ) . '" value="1"' . ( $value ? ' checked' : '' ) . '> ' . esc_html( $label ) . '</label>';
				continue;
			}

			$multiple = 'multiselect' === $filter['type'];
			$chosen   = $multiple ? (array) $value : array( (string) $value );

			$html .= '<label class="gg-reports-filters__label" for="' . esc_attr( $field ) . '">' . esc_html( $label ) . '</label>';
			$html .= '<select id="' . esc_attr( $field ) . '" name="' . esc_attr( 'f[' . $key . ']' . ( $multiple ? '[]' : '' ) ) . '"' . ( $multiple ? ' multiple size="3"' : '' ) . '>';
			if ( ! $multiple ) {
				$html .= '<option value="">' . esc_html__( 'All', 'gather-grove-core' ) . '</option>';
			}
			foreach ( Filters::options( $filter ) as $option => $option_label ) {
				$html .= '<option value="' . esc_attr( (string) $option ) . '"' . ( in_array( (string) $option, $chosen, true ) ? ' selected' : '' ) . '>' . esc_html( $option_label ) . '</option>';
			}
			$html .= '</select>';
		}

		return $html . '<button type="submit" class="button button-small">' . esc_html__( 'Apply', 'gather-grove-core' ) . '</button></form>';
	}

	/**
	 * "Showing 1–25 of 132", with previous / next.
	 *
	 * @param array<string, mixed> $section A normalised section.
	 * @param Query                $query   Its query.
	 * @param int                  $total   All matching rows.
	 * @param int                  $shown   Rows on this page.
	 * @param array<string, mixed> $ctx     Render context.
	 */
	private static function pagination( array $section, Query $query, int $total, int $shown, array $ctx ): string {
		$first = ( $query->page - 1 ) * $query->per_page + 1;
		$last  = $first + $shown - 1;
		$pages = max( 1, (int) ceil( $total / max( 1, $query->per_page ) ) );

		$html  = '<nav class="gg-reports-pagination" aria-label="' . esc_attr__( 'Pages', 'gather-grove-core' ) . '">';
		$html .= '<span class="gg-reports-pagination__count">' . esc_html(
			sprintf(
				/* translators: 1: first row number, 2: last row number, 3: total rows. */
				__( 'Showing %1$s–%2$s of %3$s', 'gather-grove-core' ),
				Format::number( (float) $first ),
				Format::number( (float) $last ),
				Format::number( (float) $total )
			)
		) . '</span>';

		if ( $query->page > 1 ) {
			$html .= '<a class="button button-small" href="' . esc_url( self::focus_url( $section, $query, $ctx, array( 'paged' => $query->page - 1 ) ) ) . '">' . esc_html__( 'Previous', 'gather-grove-core' ) . '</a>';
		}
		if ( $query->page < $pages ) {
			$html .= '<a class="button button-small" href="' . esc_url( self::focus_url( $section, $query, $ctx, array( 'paged' => $query->page + 1 ) ) ) . '">' . esc_html__( 'Next', 'gather-grove-core' ) . '</a>';
		}

		return $html . '</nav>';
	}

	/**
	 * The plugin's notice for a section this site cannot show.
	 *
	 * @param array<string, mixed> $locked Runner::locked() output.
	 */
	private static function locked( array $locked ): string {
		$html = '<div class="gg-reports-locked"><p>' . esc_html( (string) ( $locked['message'] ?? '' ) ) . '</p>';
		if ( is_array( $locked['cta'] ?? null ) ) {
			$html .= '<p><a class="button" href="' . esc_url( (string) $locked['cta']['href'] ) . '">' . esc_html( (string) $locked['cta']['label'] ) . '</a></p>';
		}

		return $html . '</div>';
	}

	/**
	 * The query string a lazy card's REST request carries: the range, the
	 * location, the preview page size, and the hosting page for links.
	 *
	 * @param array<string, mixed> $section A normalised section.
	 * @param Query                $query   Its query.
	 * @param array<string, mixed> $ctx     Render context.
	 */
	private static function rest_params( array $section, Query $query, array $ctx ): string {
		$params = $query->range_args();
		if ( null !== $query->location ) {
			$params['location'] = $query->location;
		}
		if ( in_array( $section['kind'], array( Sections::KIND_TABLE, Sections::KIND_LIST ), true ) ) {
			$params['per_page'] = $query->per_page;
		}
		if ( isset( $ctx['page'] ) && is_string( $ctx['page'] ) ) {
			$params['hub_page'] = $ctx['page'];
		}

		return http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Where a metric drills to: the target section's focus view, filtered.
	 * Empty when the metric does not drill or the viewer cannot see the target.
	 *
	 * @param array<string, mixed> $section A normalised section.
	 * @param string               $key     The metric key.
	 * @param array<string, mixed> $ctx     Render context.
	 */
	private static function drill_url( array $section, string $key, array $ctx ): string {
		$drill = $section['drill'][ $key ] ?? null;
		if ( null === $drill || ! ( $ctx['sections'] ?? null ) instanceof Sections ) {
			return '';
		}

		$target = $ctx['sections']->get( $drill['section'] );
		if ( null === $target || ! Sections::can_view( $target, $ctx['can'] ?? null ) ) {
			return '';
		}

		$args = array(
			'group'   => $target['group'],
			'section' => $target['id'],
		);
		if ( array() !== $drill['filter'] ) {
			$args['f'] = $drill['filter'];
		}

		return (string) call_user_func( $ctx['url'], $args );
	}

	/**
	 * A focus-view URL for a section, carrying its filters and sort, with changes.
	 *
	 * @param array<string, mixed> $section A normalised section.
	 * @param Query                $query   Its query.
	 * @param array<string, mixed> $ctx     Render context.
	 * @param array<string, mixed> $changes Extra args (orderby, order, paged).
	 */
	private static function focus_url( array $section, Query $query, array $ctx, array $changes ): string {
		$args = array(
			'group'   => $section['group'],
			'section' => $section['id'],
		);
		if ( array() !== $query->filters ) {
			$args['f'] = $query->filters;
		}
		if ( '' !== $query->sort ) {
			$args['orderby'] = $query->sort;
			$args['order']   = $query->order;
		}

		return (string) call_user_func( $ctx['url'], array_merge( $args, $changes ) );
	}

	/**
	 * Where a list row links: its own `href`, else the person's record
	 * through `gather_grove/reports/person_url` (Pulse's member record when
	 * Pulse is active, else Booking's client page — ADR 0018 point 3).
	 *
	 * @param array<string, mixed> $row A normalised list row.
	 */
	private static function row_url( array $row ): string {
		if ( isset( $row['href'] ) ) {
			return (string) $row['href'];
		}
		if ( ! isset( $row['person'] ) ) {
			return '';
		}

		/**
		 * The admin URL of a person in a report list.
		 *
		 * @param string               $url    Default ''.
		 * @param array<string, mixed> $person The row's person reference (e.g. user_id, client_id, email).
		 */
		$url = apply_filters( 'gather_grove/reports/person_url', '', $row['person'] );

		return is_string( $url ) ? $url : '';
	}

	/**
	 * A list row's actions (0.76.2, spec §4.2 `row_actions`): the section's
	 * callable runs at render time — never cached, so a nonce in an action is
	 * always the viewer's own — and each action shows only when the viewer
	 * has its `capability`. An action is a link (`href`) or a button carrying
	 * `data-*` attributes for the plugin's own script; every value is escaped
	 * here.
	 *
	 * @param array<string, mixed> $section A normalised section.
	 * @param array<string, mixed> $row     A normalised list row (with `meta`).
	 * @param array<string, mixed> $ctx     Render context.
	 */
	private static function row_actions( array $section, array $row, array $ctx ): string {
		try {
			$actions = call_user_func( $section['row_actions'], $row );
		} catch ( \Throwable $e ) {
			unset( $e );
			return '';
		}
		if ( ! is_array( $actions ) ) {
			return '';
		}

		$can  = is_callable( $ctx['can'] ?? null ) ? $ctx['can'] : '\\current_user_can';
		$html = '';
		foreach ( $actions as $action ) {
			$label      = is_array( $action ) && is_string( $action['label'] ?? null ) ? trim( $action['label'] ) : '';
			$capability = is_array( $action ) && is_string( $action['capability'] ?? null ) ? trim( $action['capability'] ) : '';
			if ( '' === $label || '' === $capability || in_array( $capability, Sections::LOOSE_CAPABILITIES, true ) || ! $can( $capability ) ) {
				continue;
			}

			$class = 'button button-small gg-reports-action';
			foreach ( preg_split( '/\s+/', (string) ( $action['class'] ?? '' ) ) ?: array() as $token ) {
				$token = sanitize_html_class( $token );
				if ( '' !== $token ) {
					$class .= ' ' . $token;
				}
			}

			if ( is_string( $action['href'] ?? null ) && '' !== $action['href'] ) {
				$html .= '<a class="' . esc_attr( $class ) . '" href="' . esc_url( $action['href'] ) . '">' . esc_html( $label ) . '</a>';
				continue;
			}

			$data = '';
			foreach ( (array) ( $action['data'] ?? array() ) as $key => $value ) {
				$key = sanitize_key( (string) $key );
				if ( '' !== $key && is_scalar( $value ) ) {
					$data .= ' data-' . $key . '="' . esc_attr( (string) $value ) . '"';
				}
			}
			$html .= '<button type="button" class="' . esc_attr( $class ) . '"' . $data . '>' . esc_html( $label ) . '</button>';
		}

		return $html;
	}

	/**
	 * A bucket's x-axis label.
	 *
	 * @param string $bucket A `Y-m-d` bucket start.
	 * @param Query  $query  The query (bucket size, timezone).
	 */
	private static function bucket_label( string $bucket, Query $query ): string {
		$day = DateRange::parse_day( $bucket, $query->timezone() );
		if ( null === $day ) {
			return $bucket;
		}

		$format = 'month' === $query->bucket() ? 'M Y' : 'M j';
		if ( function_exists( 'wp_date' ) ) {
			$out = wp_date( $format, $day->getTimestamp(), $day->getTimezone() );
			if ( is_string( $out ) && '' !== $out ) {
				return $out;
			}
		}

		return $day->format( $format );
	}

	/**
	 * Whether a column format is numeric (right-aligned).
	 *
	 * @param string $format A column format.
	 */
	private static function numeric( string $format ): bool {
		return in_array( $format, Format::METRIC_FORMATS, true );
	}
}
