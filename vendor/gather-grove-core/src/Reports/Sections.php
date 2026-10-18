<?php
/**
 * The section registry: every module's `report_sections`, validated.
 *
 * @package GatherGrove\Core\Reports
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Reports;

use GatherGrove\Core\Admin\Shell\Bootstrap;
use GatherGrove\Core\Admin\Shell\Contract;
use GatherGrove\Core\Admin\Shell\Registry;
use GatherGrove\Core\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Collects the sections modules declare through the optional
 * `report_sections` key of `gather_grove/register_module` (reports-hub spec
 * §4.1–§4.2, admin-shell-contract §3), and validates each against contract 1.
 *
 * 🔑 Lazy, like `dashboard_panel`: a module's callable runs only when the hub
 * renders, a `/reports/*` route runs, or an export streams — never on an
 * ordinary admin page. The menu entry asks {@see Hub::has_sections()}, which
 * looks for the key without calling it.
 *
 * A bad definition is logged and dropped, never fatal: a malformed section
 * from one plugin must not take the hub away from the rest. The shape only
 * grows — keys core does not know are ignored, and a breaking change would be
 * a new `contract` number supported alongside 1.
 */
final class Sections {

	/** The section contract this core understands. */
	public const CONTRACT = 1;

	public const KIND_METRICS = 'metrics';
	public const KIND_SERIES  = 'series';
	public const KIND_TABLE   = 'table';
	public const KIND_LIST    = 'list';

	/** @var list<string> */
	public const KINDS = array( self::KIND_METRICS, self::KIND_SERIES, self::KIND_TABLE, self::KIND_LIST );

	/** Default within-group order weight. */
	public const DEFAULT_ORDER = 50;

	/** Default cache lifetime, seconds (ADR 0018 point 7). */
	public const DEFAULT_TTL = 300;

	/**
	 * Capabilities looser than the hub's own. A section may require a
	 * stricter capability, never one of these (ADR 0018 point 6). Access is
	 * also always `gg_view_reports` AND the section's capability, so even a
	 * capability missing from this list can only narrow who sees a section.
	 *
	 * @var list<string>
	 */
	public const LOOSE_CAPABILITIES = array( '', 'read', 'exist', 'level_0' );

	/** `<module>.<slug>`: a module id, a dot, a kebab-case slug. */
	private const ID_PATTERN = '/^([a-z][a-z0-9-]*)\.([a-z0-9][a-z0-9-]*)$/';

	/** Filter keys are short snake_case words. */
	private const FILTER_KEY_PATTERN = '/^[a-z][a-z0-9_]{0,31}$/';

	/** @var list<string> */
	public const FILTER_TYPES = array( 'select', 'multiselect', 'boolean' );

	/**
	 * The registry built this request (see {@see current()}).
	 *
	 * @var self|null
	 */
	private static ?self $current = null;

	/**
	 * Valid sections, id => normalised definition, in display order.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $sections = array();

	/**
	 * Logger for dropped definitions: fn( string $message, array $context ).
	 *
	 * @var callable
	 */
	private $logger;

	/**
	 * Build from the shell's modules, calling each `report_sections` once.
	 *
	 * @param array<string, array<string, mixed>> $modules Normalised shell modules.
	 * @param callable|null                       $logger  fn( string, array ); defaults to Logger::warning.
	 */
	public function __construct( array $modules, ?callable $logger = null ) {
		$this->logger = $logger ?? array( Logger::class, 'warning' );

		$order = 0;
		foreach ( $modules as $module_id => $module ) {
			$callback = $module['report_sections'] ?? null;
			if ( ! is_callable( $callback ) ) {
				continue;
			}

			foreach ( $this->call( (string) $module_id, $callback ) as $definition ) {
				$section = $this->normalise( (string) $module_id, $definition );
				if ( null === $section ) {
					continue;
				}
				$section['_seq']                  = $order++;
				$this->sections[ $section['id'] ] = $section;
			}
		}

		$this->sort();
		$this->dedupe_headlines();
	}

	/**
	 * The registry for this request, built from the shell's registry on first
	 * use (which is the moment the module callables run).
	 */
	public static function current(): self {
		if ( null === self::$current ) {
			self::$current = new self( Bootstrap::registry()->all() );
		}

		return self::$current;
	}

	/**
	 * Test seam: forget the request's registry, or install one.
	 *
	 * @param self|null $sections A registry to use, or null to rebuild on next use.
	 */
	public static function reset( ?self $sections = null ): void {
		self::$current = $sections;
	}

	/**
	 * Build a registry from a shell Registry (tests and callers that hold one).
	 *
	 * @param Registry      $registry The shell registry.
	 * @param callable|null $logger   Logger override.
	 */
	public static function from_registry( Registry $registry, ?callable $logger = null ): self {
		return new self( $registry->all(), $logger );
	}

	/**
	 * Every valid section, id => definition, in display order.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function all(): array {
		return $this->sections;
	}

	/**
	 * One section by id, or null.
	 *
	 * @param string $id A section id.
	 * @return array<string, mixed>|null
	 */
	public function get( string $id ): ?array {
		return $this->sections[ $id ] ?? null;
	}

	/**
	 * Whether the viewer may see a section: the hub's capability, the
	 * section's own, and its `visible` callable (feature presence, spec §5.7).
	 *
	 * @param array<string, mixed> $section A normalised section.
	 * @param callable|null        $can     Capability checker; defaults to current_user_can.
	 */
	public static function can_view( array $section, ?callable $can = null ): bool {
		$can = $can ?? '\\current_user_can';

		if ( ! $can( Capability::NAME ) || ! $can( (string) $section['capability'] ) ) {
			return false;
		}

		$visible = $section['visible'];
		if ( null === $visible ) {
			return true;
		}

		try {
			return (bool) call_user_func( $visible );
		} catch ( \Throwable $e ) {
			Logger::warning(
				'Reports: a section visible() callback threw; hiding the section',
				array(
					'section' => $section['id'],
					'error'   => $e->getMessage(),
				)
			);
			return false;
		}
	}

	/**
	 * The sections this viewer can see, optionally only one module's.
	 *
	 * @param string        $module A module id to keep, or '' for all.
	 * @param callable|null $can    Capability checker.
	 * @return array<string, array<string, mixed>>
	 */
	public function visible( string $module = '', ?callable $can = null ): array {
		$out = array();
		foreach ( $this->sections as $id => $section ) {
			if ( '' !== $module && $section['module'] !== $module ) {
				continue;
			}
			if ( self::can_view( $section, $can ) ) {
				$out[ $id ] = $section;
			}
		}

		return $out;
	}

	/**
	 * Visible sections grouped: group id => [ id => section ], fixed group
	 * order, empty groups absent (ADR 0018 point 2).
	 *
	 * @param array<string, array<string, mixed>> $visible Output of {@see visible()}.
	 * @return array<string, array<string, array<string, mixed>>>
	 */
	public static function by_group( array $visible ): array {
		$groups = array();
		foreach ( Groups::ids() as $group ) {
			foreach ( $visible as $id => $section ) {
				if ( $section['group'] === $group ) {
					$groups[ $group ][ $id ] = $section;
				}
			}
		}

		return $groups;
	}

	/**
	 * The headline sections among the visible ones: at most one per group, in
	 * group order (spec §4.2 `headline`, ADR 0018 point 9).
	 *
	 * @param array<string, array<string, mixed>> $visible Output of {@see visible()}.
	 * @return array<string, array<string, mixed>> id => section.
	 */
	public static function headlines( array $visible ): array {
		$out  = array();
		$seen = array();
		foreach ( self::by_group( $visible ) as $group => $sections ) {
			foreach ( $sections as $id => $section ) {
				if ( '' === $section['headline'] || isset( $seen[ $group ] ) ) {
					continue;
				}
				$seen[ $group ] = true;
				$out[ $id ]     = $section;
			}
		}

		return $out;
	}

	/**
	 * Resolve a `title` or `help` that may be lazy (shell §3.1).
	 *
	 * @param mixed $value A string or a callable returning one.
	 */
	public static function text( $value ): string {
		if ( null === $value ) {
			return '';
		}

		return Contract::resolve( $value );
	}

	// Collection + validation.

	/**
	 * Call a module's `report_sections`, buffered like `dashboard_panel`
	 * (shell §4.3): whatever it prints is discarded, and a throw costs that
	 * module its sections, not the page.
	 *
	 * @param string   $module_id The module id.
	 * @param callable $callback  Its report_sections callable.
	 * @return list<mixed>
	 */
	private function call( string $module_id, callable $callback ): array {
		ob_start();
		try {
			$result = call_user_func( $callback );
		} catch ( \Throwable $e ) {
			$result = null;
			$this->log( 'report_sections threw; the module registers no sections this request', $module_id, '', $e->getMessage() );
		} finally {
			$printed = (string) ob_get_clean();
		}

		if ( '' !== trim( $printed ) ) {
			$this->log( 'report_sections printed output; it was discarded', $module_id, '', '' );
		}

		if ( ! is_array( $result ) ) {
			if ( null !== $result ) {
				$this->log( 'report_sections must return a list of section definitions', $module_id, '', gettype( $result ) );
			}
			return array();
		}

		return array_values( $result );
	}

	/**
	 * Validate one definition and apply defaults. Null (and a log line) when
	 * it breaks the contract.
	 *
	 * @param string $module_id The registering module.
	 * @param mixed  $def       The raw definition.
	 * @return array<string, mixed>|null
	 */
	private function normalise( string $module_id, $def ): ?array {
		if ( ! is_array( $def ) ) {
			return $this->drop( $module_id, '', 'a section definition must be an array' );
		}

		$id = is_string( $def['id'] ?? null ) ? $def['id'] : '';

		if ( ! array_key_exists( 'contract', $def ) ) {
			return $this->drop( $module_id, $id, 'missing contract (expected 1)' );
		}
		if ( self::CONTRACT !== $def['contract'] ) {
			return $this->drop( $module_id, $id, 'unsupported contract ' . wp_json_encode( $def['contract'] ) );
		}

		if ( 1 !== preg_match( self::ID_PATTERN, $id, $m ) ) {
			return $this->drop( $module_id, $id, 'id must be "<module>.<slug>", kebab-case' );
		}
		if ( $m[1] !== $module_id ) {
			return $this->drop( $module_id, $id, 'id must start with the registering module id "' . $module_id . '."' );
		}
		if ( isset( $this->sections[ $id ] ) ) {
			return $this->drop( $module_id, $id, 'duplicate section id; the first registration wins' );
		}

		$group = $def['group'] ?? null;
		if ( ! Groups::is_valid( $group ) ) {
			return $this->drop( $module_id, $id, 'group must be one of: ' . implode( ', ', Groups::ids() ) );
		}

		$kind = $def['kind'] ?? null;
		if ( ! is_string( $kind ) || ! in_array( $kind, self::KINDS, true ) ) {
			return $this->drop( $module_id, $id, 'kind must be one of: ' . implode( ', ', self::KINDS ) );
		}

		$title = $def['title'] ?? null;
		if ( ! ( is_string( $title ) && '' !== trim( $title ) ) && ! is_callable( $title ) ) {
			return $this->drop( $module_id, $id, 'title is required (a string, or a callable for i18n)' );
		}

		if ( ! is_callable( $def['data'] ?? null ) ) {
			return $this->drop( $module_id, $id, 'data must be callable' );
		}

		$capability = array_key_exists( 'capability', $def ) ? $def['capability'] : Capability::NAME;
		if ( ! is_string( $capability ) || in_array( trim( $capability ), self::LOOSE_CAPABILITIES, true ) ) {
			return $this->drop( $module_id, $id, 'capability may be stricter than gg_view_reports, never looser' );
		}

		foreach ( array( 'visible', 'locked', 'row_actions' ) as $key ) {
			if ( isset( $def[ $key ] ) && ! is_callable( $def[ $key ] ) ) {
				return $this->drop( $module_id, $id, $key . ' must be callable' );
			}
		}

		$help = $def['help'] ?? null;
		if ( null !== $help && ! is_string( $help ) && ! is_callable( $help ) ) {
			$help = null;
		}

		$headline = isset( $def['headline'] ) && is_string( $def['headline'] ) ? $def['headline'] : '';
		if ( '' !== $headline && self::KIND_METRICS !== $kind ) {
			$this->log( 'headline ignored: only a metrics section can promote a metric', $module_id, $id, '' );
			$headline = '';
		}

		$ttl = isset( $def['cache_ttl'] ) && is_numeric( $def['cache_ttl'] ) ? max( 0, (int) $def['cache_ttl'] ) : self::DEFAULT_TTL;

		return array(
			'contract'    => self::CONTRACT,
			'id'          => $id,
			'module'      => $module_id,
			'group'       => (string) $group,
			'kind'        => $kind,
			'title'       => $title,
			'help'        => $help,
			'order'       => isset( $def['order'] ) && is_numeric( $def['order'] ) ? (int) $def['order'] : self::DEFAULT_ORDER,
			'capability'  => trim( $capability ),
			'visible'     => $def['visible'] ?? null,
			'locked'      => $def['locked'] ?? null,
			'row_actions' => self::KIND_LIST === $kind ? ( $def['row_actions'] ?? null ) : null,
			'data'        => $def['data'],
			'headline'    => $headline,
			'drill'       => $this->drill( $module_id, $id, $def['drill'] ?? array() ),
			'filters'     => $this->filters( $module_id, $id, $def['filters'] ?? array() ),
			'sortable'    => $this->sortable( $def['sortable'] ?? array() ),
			'export'      => isset( $def['export'] ) ? (bool) $def['export'] : in_array( $kind, array( self::KIND_TABLE, self::KIND_LIST ), true ),
			'location'    => ! empty( $def['location'] ),
			'per_viewer'  => ! empty( $def['per_viewer'] ),
			'cache_ttl'   => $ttl,
		);
	}

	/**
	 * `drill`: metric key => [ 'section' => id, 'filter' => [ key => value ] ].
	 * Malformed entries are dropped; the target is resolved at render time,
	 * when every module has registered.
	 *
	 * @param mixed $drill The raw value.
	 * @return array<string, array{section: string, filter: array<string, mixed>}>
	 */
	private function drill( string $module_id, string $id, $drill ): array {
		if ( ! is_array( $drill ) ) {
			return array();
		}

		$out = array();
		foreach ( $drill as $key => $target ) {
			if ( ! is_string( $key ) || ! is_array( $target ) || 1 !== preg_match( self::ID_PATTERN, (string) ( $target['section'] ?? '' ) ) ) {
				$this->log( 'malformed drill entry dropped', $module_id, $id, (string) $key );
				continue;
			}
			$filter = isset( $target['filter'] ) && is_array( $target['filter'] ) ? $target['filter'] : array();

			$out[ $key ] = array(
				'section' => (string) $target['section'],
				'filter'  => $filter,
			);
		}

		return $out;
	}

	/**
	 * `filters`: a list of [ key, label, type, options ] (spec §4.5).
	 * A malformed filter is dropped; the section keeps the rest.
	 *
	 * @param mixed $filters The raw value.
	 * @return array<string, array{key: string, label: mixed, type: string, options: callable|null}>
	 */
	private function filters( string $module_id, string $id, $filters ): array {
		if ( ! is_array( $filters ) ) {
			return array();
		}

		$out = array();
		foreach ( $filters as $filter ) {
			$key  = is_array( $filter ) && is_string( $filter['key'] ?? null ) ? $filter['key'] : '';
			$type = is_array( $filter ) && is_string( $filter['type'] ?? null ) ? $filter['type'] : '';

			if ( 1 !== preg_match( self::FILTER_KEY_PATTERN, $key ) || ! in_array( $type, self::FILTER_TYPES, true ) ) {
				$this->log( 'malformed filter dropped', $module_id, $id, $key );
				continue;
			}
			if ( 'boolean' !== $type && ! is_callable( $filter['options'] ?? null ) ) {
				$this->log( 'a select filter needs a callable options', $module_id, $id, $key );
				continue;
			}

			$out[ $key ] = array(
				'key'     => $key,
				'label'   => $filter['label'] ?? $key,
				'type'    => $type,
				'options' => 'boolean' === $type ? null : $filter['options'],
			);
		}

		return $out;
	}

	/**
	 * `sortable`: the column keys a list may be sorted by.
	 *
	 * @param mixed $sortable The raw value.
	 * @return list<string>
	 */
	private function sortable( $sortable ): array {
		if ( ! is_array( $sortable ) ) {
			return array();
		}

		return array_values(
			array_filter(
				$sortable,
				static fn ( $key ): bool => is_string( $key ) && 1 === preg_match( '/^[a-z0-9_]{1,40}$/', $key )
			)
		);
	}

	/**
	 * Display order: group order, then `order`, then registration order.
	 */
	private function sort(): void {
		uasort(
			$this->sections,
			static function ( array $a, array $b ): int {
				return array( Groups::ORDER[ $a['group'] ], $a['order'], $a['_seq'] )
					<=> array( Groups::ORDER[ $b['group'] ], $b['order'], $b['_seq'] );
			}
		);
	}

	/**
	 * At most one headline per group: the first (in display order) keeps it.
	 */
	private function dedupe_headlines(): void {
		$seen = array();
		foreach ( $this->sections as $id => $section ) {
			if ( '' === $section['headline'] ) {
				continue;
			}
			if ( isset( $seen[ $section['group'] ] ) ) {
				$this->log( 'headline ignored: the group already promotes one', $section['module'], $id, $seen[ $section['group'] ] );
				$this->sections[ $id ]['headline'] = '';
				continue;
			}
			$seen[ $section['group'] ] = $id;
		}
	}

	/**
	 * Log a dropped definition and return null.
	 */
	private function drop( string $module_id, string $id, string $reason ): ?array {
		$this->log( 'section dropped: ' . $reason, $module_id, $id, '' );

		return null;
	}

	private function log( string $message, string $module_id, string $id, string $detail ): void {
		( $this->logger )(
			'Reports: ' . $message,
			array(
				'module'  => $module_id,
				'section' => $id,
				'detail'  => $detail,
			)
		);
	}
}
