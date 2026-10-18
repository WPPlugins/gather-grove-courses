<?php
/**
 * The Reports hub page: `admin.php?page=gg-reports`, or hosted in a plugin's menu.
 *
 * @package GatherGrove\Core\Reports
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Reports;

use GatherGrove\Core\Admin\Shell\Bootstrap;
use GatherGrove\Core\Admin\Shell\Menu;
use GatherGrove\Core\Admin\Shell\Registry;

defined( 'ABSPATH' ) || exit;

/**
 * One URL, two ways in (ADR 0018 point 5, spec §4.1):
 *
 *  - When the Gather Grove parent menu renders (shell R1), the hub is
 *    **Gather Grove → Reports**, right after Dashboard. {@see add_to_parent()}
 *    is called from `Menu::build()`.
 *  - When it does not, a plugin with its own top-level menu hosts the same
 *    renderer: `add_submenu_page( …, fn() => Hub::render( [ 'module' => 'booking' ] ) )`,
 *    after `Hub::register_host( 'booking', 'gg-booking-reports' )` so links
 *    and assets find the page.
 *
 * The menu entry appears only when a module declares `report_sections`, so a
 * new core beside an old plugin that declares none adds nothing (the ADR 0016
 * §6 stand-down, by construction). That check reads the key without calling
 * it; the callables run only when the hub itself renders.
 *
 * The page is free and identical in every build: no plan check, no plugin
 * check, no placeholder for anything not installed (ADR 0018 point 8).
 */
final class Hub {

	/** The hub's page slug under the Gather Grove parent. */
	public const SLUG = 'gg-reports';

	/** User meta: the group the viewer last opened (spec §3, "Landing"). */
	public const META_LAST_GROUP = 'gg_reports_last_group';

	/** Filter: 'light' (default), 'dark', or 'auto' (follow the OS). */
	public const FILTER_COLOR_SCHEME = 'gather_grove/reports/color_scheme';

	/** Sections rendered on first paint per group; the rest load as they scroll in. */
	public const EAGER_SECTIONS = 2;

	/**
	 * Pages that host the hub outside the parent menu: module id => page slug.
	 *
	 * @var array<string, string>
	 */
	private static array $hosts = array();

	/**
	 * Whether hooks were registered this request.
	 *
	 * @var bool
	 */
	private static bool $hooked = false;

	private function __construct() {
	}

	/**
	 * Wire the asset loader. The menu entry is added by Menu::build().
	 */
	public static function register_hooks(): void {
		if ( self::$hooked ) {
			return;
		}
		self::$hooked = true;

		add_action( 'admin_enqueue_scripts', array( self::class, 'maybe_enqueue' ) );
	}

	/**
	 * Test seam: forget hosts and hooks.
	 */
	public static function reset(): void {
		self::$hosts  = array();
		self::$hooked = false;
	}

	/**
	 * Whether any registered module declares report sections. Reads the key;
	 * never calls it.
	 *
	 * @param Registry $registry The shell registry.
	 */
	public static function has_sections( Registry $registry ): bool {
		foreach ( $registry->all() as $module ) {
			if ( is_callable( $module['report_sections'] ?? null ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Add **Reports** under the Gather Grove parent. Called by Menu::build()
	 * right after Dashboard, so it sits where ADR 0018 point 5 puts it.
	 *
	 * @param Registry $registry    The shell registry.
	 * @param callable $add_submenu The `add_submenu_page` registrar.
	 * @param callable $can         Capability checker.
	 * @return bool Whether the entry was added.
	 */
	public static function add_to_parent( Registry $registry, callable $add_submenu, callable $can ): bool {
		if ( ! self::has_sections( $registry ) || ! $can( Capability::NAME ) ) {
			return false;
		}

		$add_submenu(
			Menu::PARENT_SLUG,
			__( 'Reports', 'gather-grove-core' ),
			__( 'Reports', 'gather-grove-core' ),
			Capability::NAME,
			self::SLUG,
			array( self::class, 'render' )
		);

		return true;
	}

	/**
	 * Declare that a plugin hosts the hub on its own page (no parent menu).
	 *
	 * @param string $module The module id whose sections the page shows.
	 * @param string $page   The plugin's page slug.
	 */
	public static function register_host( string $module, string $page ): void {
		$module = sanitize_key( $module );
		$page   = sanitize_key( $page );
		if ( '' !== $module && '' !== $page ) {
			self::$hosts[ $module ] = $page;
		}
	}

	/**
	 * The hub's URL, wherever it lives on this site. Siblings link with this
	 * and never hard-code a menu path (spec §4.1).
	 *
	 * @param string               $group A group id, or '' for the landing group.
	 * @param array<string, mixed> $args  Extra query args (section, range, f, …).
	 */
	public static function url( string $group = '', array $args = array() ): string {
		if ( Groups::is_valid( $group ) ) {
			$args = array( 'group' => $group ) + $args;
		}

		return self::page_url( self::page_slug(), $args );
	}

	/**
	 * The slug the hub answers on: the parent page when the parent renders,
	 * else the first registered host, else the parent page's slug.
	 *
	 * @param callable|null $can Capability checker.
	 */
	public static function page_slug( ?callable $can = null ): string {
		if ( Menu::renders_parent( Bootstrap::registry(), $can ) ) {
			return self::SLUG;
		}

		return array() !== self::$hosts ? (string) reset( self::$hosts ) : self::SLUG;
	}

	/**
	 * An admin.php URL for a page with args. Nested args (filters) are kept.
	 *
	 * @param string               $page A page slug.
	 * @param array<string, mixed> $args Query args.
	 */
	public static function page_url( string $page, array $args = array() ): string {
		$args = array( 'page' => $page ) + array_filter(
			$args,
			static fn ( $value ): bool => null !== $value && '' !== $value && array() !== $value
		);

		return admin_url( 'admin.php' ) . '?' . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * `admin_enqueue_scripts`: load the hub's assets on the hub's page,
	 * under the parent or on a registered host page.
	 *
	 * @param mixed $hook The admin page hook suffix.
	 */
	public static function maybe_enqueue( $hook ): void {
		if ( self::is_hub_hook( (string) $hook ) ) {
			Assets::enqueue_hub();
		}
	}

	/**
	 * Whether a hook suffix or screen id is a hub page.
	 *
	 * @param string $hook Hook suffix or screen id.
	 */
	public static function is_hub_hook( string $hook ): bool {
		foreach ( array_merge( array( self::SLUG ), array_values( self::$hosts ) ) as $slug ) {
			$suffix = '_page_' . $slug;
			if ( '' !== $hook && substr( $hook, -strlen( $suffix ) ) === $suffix ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Render the hub. The menu callback under the parent, and what a host
	 * page calls with `[ 'module' => 'booking' ]` to show only its sections.
	 *
	 * Untyped on purpose (0.76.2): as a menu callback WordPress calls it
	 * through `do_action( $page_hook, '' )`, so it receives an empty STRING,
	 * which a typed `array $args` turned into a fatal TypeError on Gather
	 * Grove → Reports.
	 *
	 * @param mixed $args { module?: string }, or '' from the admin menu.
	 */
	public static function render( $args = array() ): void {
		$args = is_array( $args ) ? $args : array();

		// Late enqueue covers a host page that did not register itself; the
		// footer still prints scripts queued during render.
		Assets::enqueue_hub();

		// Read-only navigation state (group, range, section, page); nothing
		// is changed by a GET, so there is no nonce to check. Every value is
		// validated in build().
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$request = wp_unslash( $_GET );

		echo wp_kses( self::build( is_array( $request ) ? $request : array(), $args ), Renderer::allowed_html() );
	}

	/**
	 * Build the hub's HTML for a request.
	 *
	 * @param array<string, mixed> $request The request's query args.
	 * @param array<string, mixed> $args    { module?: string }.
	 * @param callable|null        $can     Capability checker; defaults to current_user_can.
	 * @param Sections|null        $sections Test seam: the section registry.
	 */
	public static function build( array $request, array $args = array(), ?callable $can = null, ?Sections $sections = null ): string {
		$can      = $can ?? '\\current_user_can';
		$module   = sanitize_key( (string) ( $args['module'] ?? '' ) );
		$page     = sanitize_key( (string) ( $request['page'] ?? self::SLUG ) );
		$page     = '' !== $page ? $page : self::SLUG;
		$scheme   = (string) apply_filters( self::FILTER_COLOR_SCHEME, 'light' );
		$scheme   = in_array( $scheme, array( 'light', 'dark', 'auto' ), true ) ? $scheme : 'light';
		$sections = $sections ?? Sections::current();

		$html  = '<div class="wrap gg-reports" data-theme="' . esc_attr( $scheme ) . '">';
		$html .= '<h1>' . esc_html__( 'Reports', 'gather-grove-core' ) . '</h1>';
		$html .= '<hr class="wp-header-end">';

		if ( ! $can( Capability::NAME ) ) {
			return $html . '<p class="gg-reports-empty">' . esc_html__( 'You are not allowed to view reports.', 'gather-grove-core' ) . '</p></div>';
		}

		$visible = $sections->visible( $module, $can );
		if ( array() === $visible ) {
			return $html . '<div class="gg-reports-welcome"><p><strong>' . esc_html__( 'No reports yet.', 'gather-grove-core' ) . '</strong></p><p>' . esc_html__( 'Reports appear here as your Gather Grove plugins record activity.', 'gather-grove-core' ) . '</p></div></div>';
		}

		$user_id   = (int) get_current_user_id();
		$location  = LocationContext::current( $request, $user_id, true );
		$grouped   = Sections::by_group( $visible );
		$headlines = Sections::headlines( $visible );
		$groups    = array_keys( $grouped );
		if ( array() !== $headlines && ! in_array( Groups::OVERVIEW, $groups, true ) ) {
			array_unshift( $groups, Groups::OVERVIEW );
		}

		$group = self::landing_group( $request, $groups, $user_id );

		// The hub-level query: range only. Each section's own query adds its
		// filters and paging on top (Query::build()).
		[ $base ] = Query::build( self::preview_params( $request, array( 'kind' => '' ) ), array(), $location );

		$range_args = $base->range_args();
		$url        = static fn ( array $extra = array() ): string => self::page_url( $page, $range_args + $extra );
		$ctx        = array(
			'page'     => $page,
			'url'      => $url,
			'focus'    => false,
			'location' => $location,
			'sections' => $sections,
			'can'      => $can,
		);

		$html .= self::location_bar( $page, $group, $range_args, $location );
		$html .= self::range_bar( $page, $group, $base, (string) ( $request['section'] ?? '' ) );
		$html .= self::group_nav( $groups, $group, $url );

		$focus = is_string( $request['section'] ?? null ) ? $request['section'] : '';
		if ( '' !== $focus && isset( $visible[ $focus ] ) ) {
			$html .= self::focus_view( $visible[ $focus ], $request, $location, $ctx );
			return $html . '</div>';
		}

		$html .= '<p class="gg-reports-question">' . esc_html( Groups::question( $group ) ) . '</p>';

		if ( Groups::OVERVIEW === $group ) {
			$html .= Renderer::headline_row( self::prepare_headlines( $headlines, $request, $location, $url ), $base );
		}

		$html .= '<div class="gg-reports-sections">';
		$index = 0;
		foreach ( $grouped[ $group ] ?? array() as $section ) {
			[ $query ] = Query::build( self::preview_params( $request, $section ), $section, $location );
			$run       = $index < self::EAGER_SECTIONS ? Runner::run( $section, $query ) : null;
			$html     .= Renderer::card( $section, $query, $run, $ctx );
			++$index;
		}
		$html .= '</div>';

		return $html . '</div>';
	}

	/**
	 * The group to open: the URL's, else the viewer's last, else Overview
	 * (or the first group when there is nothing to put on Overview). A URL
	 * choice is remembered.
	 *
	 * @param array<string, mixed> $request The request args.
	 * @param list<string>         $groups  Visible group ids, in order.
	 * @param int                  $user_id The viewer.
	 */
	private static function landing_group( array $request, array $groups, int $user_id ): string {
		$asked = is_string( $request['group'] ?? null ) ? $request['group'] : '';
		if ( in_array( $asked, $groups, true ) ) {
			if ( $user_id > 0 ) {
				update_user_meta( $user_id, self::META_LAST_GROUP, $asked );
			}
			return $asked;
		}

		if ( $user_id > 0 ) {
			$last = get_user_meta( $user_id, self::META_LAST_GROUP, true );
			if ( is_string( $last ) && in_array( $last, $groups, true ) ) {
				return $last;
			}
		}

		return in_array( Groups::OVERVIEW, $groups, true ) ? Groups::OVERVIEW : (string) reset( $groups );
	}

	/**
	 * Request params for a section's card inside a group: the range, and the
	 * section's first rows only.
	 *
	 * @param array<string, mixed> $request The request args.
	 * @param array<string, mixed> $section A normalised section.
	 * @return array<string, mixed>
	 */
	private static function preview_params( array $request, array $section ): array {
		$params = array(
			'range' => $request['range'] ?? null,
			'from'  => $request['from'] ?? null,
			'to'    => $request['to'] ?? null,
		);
		if ( in_array( $section['kind'], array( Sections::KIND_TABLE, Sections::KIND_LIST ), true ) ) {
			$params['per_page'] = Renderer::PREVIEW_ROWS;
		}

		return $params;
	}

	/**
	 * One section on its own, with its filters, sorting and pages live.
	 *
	 * @param array<string, mixed> $section  A normalised section.
	 * @param array<string, mixed> $request  The request args.
	 * @param int|null             $location The location context.
	 * @param array<string, mixed> $ctx      Render context.
	 */
	private static function focus_view( array $section, array $request, ?int $location, array $ctx ): string {
		$params    = array(
			'range'   => $request['range'] ?? null,
			'from'    => $request['from'] ?? null,
			'to'      => $request['to'] ?? null,
			'filters' => $request['f'] ?? array(),
			'page'    => $request['paged'] ?? 1,
			'sort'    => $request['orderby'] ?? '',
			'order'   => $request['order'] ?? 'desc',
		);
		[ $query ] = Query::build( $params, $section, $location );

		$ctx['focus'] = true;

		$back = '<p class="gg-reports-back"><a href="' . esc_url( call_user_func( $ctx['url'], array( 'group' => $section['group'] ) ) ) . '">'
			. esc_html(
				sprintf(
					/* translators: %s: a report group, e.g. "Money". */
					__( '← Back to %s', 'gather-grove-core' ),
					Groups::label( (string) $section['group'] )
				)
			) . '</a></p>';

		return $back . '<div class="gg-reports-sections gg-reports-sections--focus">' . Renderer::card( $section, $query, Runner::run( $section, $query ), $ctx ) . '</div>';
	}

	/**
	 * Run each headline section and pick its promoted metric.
	 *
	 * @param array<string, array<string, mixed>> $headlines Headline sections.
	 * @param array<string, mixed>                $request   The request args.
	 * @param int|null                            $location  The location context.
	 * @param callable                            $url       URL builder.
	 * @return list<array{group: string, section: array<string, mixed>, item: array<string, mixed>, href: string}>
	 */
	private static function prepare_headlines( array $headlines, array $request, ?int $location, callable $url ): array {
		$out = array();
		foreach ( $headlines as $section ) {
			[ $query ] = Query::build( self::preview_params( $request, $section ), $section, $location );
			$run       = Runner::run( $section, $query );
			if ( Runner::STATE_OK !== $run['state'] ) {
				continue;
			}
			foreach ( (array) ( $run['data']['items'] ?? array() ) as $item ) {
				if ( $item['key'] === $section['headline'] ) {
					$out[] = array(
						'group'   => (string) $section['group'],
						'section' => $section,
						'item'    => $item,
						'href'    => Groups::OVERVIEW === $section['group'] ? '' : (string) $url( array( 'group' => $section['group'] ) ),
					);
					break;
				}
			}
		}

		return $out;
	}

	/**
	 * The location switcher: two or more locations only, above the date bar
	 * (location is a context; the range is a filter).
	 *
	 * @param string                $page       The page slug.
	 * @param string                $group      The open group.
	 * @param array<string, string> $range_args The range's URL args.
	 * @param int|null              $location   The location context.
	 */
	private static function location_bar( string $page, string $group, array $range_args, ?int $location ): string {
		$locations = LocationContext::locations();
		if ( ! LocationContext::switcher_visible( $locations ) ) {
			return '';
		}

		$html  = '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="gg-reports-location" data-gg-reports-autosubmit>';
		$html .= self::hidden(
			array(
				'page'  => $page,
				'group' => $group,
			) + $range_args
		);
		$html .= '<label for="gg-reports-location">' . esc_html__( 'Location', 'gather-grove-core' ) . '</label>';
		$html .= '<select id="gg-reports-location" name="' . esc_attr( LocationContext::QUERY_ARG ) . '">';
		$html .= '<option value="all"' . ( null === $location ? ' selected' : '' ) . '>' . esc_html__( 'All locations', 'gather-grove-core' ) . '</option>';
		foreach ( $locations as $id => $name ) {
			$html .= '<option value="' . esc_attr( (string) $id ) . '"' . ( $location === $id ? ' selected' : '' ) . '>' . esc_html( $name ) . '</option>';
		}
		$html .= '</select><button type="submit" class="button" data-gg-reports-js-hide>' . esc_html__( 'Show', 'gather-grove-core' ) . '</button></form>';

		return $html;
	}

	/**
	 * The date bar: the twelve presets (relabelled), a custom range, and the
	 * comparison it reads against.
	 *
	 * @param string $page    The page slug.
	 * @param string $group   The open group.
	 * @param Query  $base    The hub-level query.
	 * @param string $section The focused section, if any.
	 */
	private static function range_bar( string $page, string $group, Query $base, string $section ): string {
		$labels = DateRange::labels();
		$custom = DateRange::CUSTOM === $base->preset;

		$html  = '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="gg-reports-range" data-gg-reports-range>';
		$html .= self::hidden(
			array_filter(
				array(
					'page'    => $page,
					'group'   => $group,
					'section' => $section,
				)
			)
		);
		$html .= '<label for="gg-reports-preset" class="screen-reader-text">' . esc_html__( 'Date range', 'gather-grove-core' ) . '</label>';
		$html .= '<select id="gg-reports-preset" name="range">';
		foreach ( DateRange::PRESETS as $preset ) {
			$html .= '<option value="' . esc_attr( $preset ) . '"' . ( $preset === $base->preset ? ' selected' : '' ) . '>' . esc_html( $labels[ $preset ] ?? $preset ) . '</option>';
		}
		$html .= '</select>';

		$html .= '<span class="gg-reports-range__custom" data-gg-reports-custom' . ( $custom ? '' : ' hidden' ) . '>';
		$html .= '<label for="gg-reports-from">' . esc_html__( 'From', 'gather-grove-core' ) . '</label><input type="date" id="gg-reports-from" name="from" value="' . esc_attr( $base->local_from()->format( 'Y-m-d' ) ) . '">';
		$html .= '<label for="gg-reports-to">' . esc_html__( 'To', 'gather-grove-core' ) . '</label><input type="date" id="gg-reports-to" name="to" value="' . esc_attr( $base->local_to()->format( 'Y-m-d' ) ) . '">';
		$html .= '</span>';

		$html .= '<button type="submit" class="button" data-gg-reports-apply>' . esc_html__( 'Apply', 'gather-grove-core' ) . '</button>';
		$html .= '<span class="gg-reports-range__label">' . esc_html( $base->label() ) . ' <span class="gg-reports-range__prior">' . esc_html( $base->prior_label() ) . '</span></span>';

		return $html . '</form>';
	}

	/**
	 * The group tabs.
	 *
	 * @param list<string> $groups Visible group ids.
	 * @param string       $group  The open group.
	 * @param callable     $url    URL builder.
	 */
	private static function group_nav( array $groups, string $group, callable $url ): string {
		$html = '<nav class="nav-tab-wrapper gg-reports-groups" aria-label="' . esc_attr__( 'Report groups', 'gather-grove-core' ) . '">';
		foreach ( $groups as $id ) {
			$active = $id === $group;
			$html  .= '<a class="nav-tab' . ( $active ? ' nav-tab-active' : '' ) . '" href="' . esc_url( (string) $url( array( 'group' => $id ) ) ) . '"' . ( $active ? ' aria-current="page"' : '' ) . '>' . esc_html( Groups::label( $id ) ) . '</a>';
		}

		return $html . '</nav>';
	}

	/**
	 * Hidden inputs for a GET form.
	 *
	 * @param array<string, string> $fields Name => value.
	 */
	private static function hidden( array $fields ): string {
		$html = '';
		foreach ( $fields as $name => $value ) {
			$html .= '<input type="hidden" name="' . esc_attr( (string) $name ) . '" value="' . esc_attr( (string) $value ) . '">';
		}

		return $html;
	}
}
