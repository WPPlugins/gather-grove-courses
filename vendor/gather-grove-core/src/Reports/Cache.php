<?php
/**
 * Per-section result caching, and the flush hook plugins call on writes.
 *
 * @package GatherGrove\Core\Reports
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Reports;

defined( 'ABSPATH' ) || exit;

/**
 * Reports-hub spec §4.8, ADR 0018 point 7.
 *
 *  - The key is the section id plus a hash of the normalised {@see Query}
 *    (range, comparison, location, filters, page, sort, demo) and the
 *    viewer's locale, because a section's labels are translated.
 *  - Lifetime is the section's `cache_ttl` (default 300 seconds; 0 = never).
 *  - 🚨 A `per_viewer` section is NEVER cached — the Communities 1.3.1 lesson:
 *    a memoised per-viewer read serves one member's answer to the next.
 *
 * Flushing cannot enumerate transients, so each key carries generation
 * counters (all sections, the module, the section). A flush bumps a counter
 * and every key under it is simply never read again; the orphans expire on
 * their own TTL.
 */
final class Cache {

	/** `do_action( 'gather_grove/reports/flush', array $ids )`. */
	public const FLUSH_HOOK = 'gather_grove/reports/flush';

	/** The generation counters: '*' (everything), module ids, section ids. */
	public const OPTION_GENERATIONS = 'gather_grove_reports_cache_gen';

	/** Transient name prefix. */
	public const PREFIX = 'gather_grove_reports_';

	/**
	 * Whether hooks were registered this request.
	 *
	 * @var bool
	 */
	private static bool $hooked = false;

	private function __construct() {
	}

	/**
	 * Listen for flushes. Idempotent.
	 */
	public static function register_hooks(): void {
		if ( self::$hooked ) {
			return;
		}
		self::$hooked = true;

		add_action( self::FLUSH_HOOK, array( self::class, 'flush' ), 10, 1 );
	}

	/**
	 * A section's data for a query: from the cache when allowed and present,
	 * else computed (and stored when allowed).
	 *
	 * @param array<string, mixed> $section A normalised section.
	 * @param Query                $query   The section's query.
	 * @param callable             $compute fn(): array — runs the section.
	 * @return array{data: array<string, mixed>, cached: bool, generated_at: int}
	 */
	public static function remember( array $section, Query $query, callable $compute ): array {
		if ( ! self::cacheable( $section ) ) {
			return array(
				'data'         => (array) $compute(),
				'cached'       => false,
				'generated_at' => time(),
			);
		}

		$key    = self::key( (string) $section['id'], $query );
		$stored = get_transient( $key );
		if ( is_array( $stored ) && isset( $stored['data'], $stored['generated_at'] ) && is_array( $stored['data'] ) ) {
			return array(
				'data'         => $stored['data'],
				'cached'       => true,
				'generated_at' => (int) $stored['generated_at'],
			);
		}

		$entry = array(
			'data'         => (array) $compute(),
			'generated_at' => time(),
		);
		set_transient( $key, $entry, (int) $section['cache_ttl'] );

		return $entry + array( 'cached' => false );
	}

	/**
	 * Whether a section's results may be cached at all.
	 *
	 * @param array<string, mixed> $section A normalised section.
	 */
	public static function cacheable( array $section ): bool {
		return empty( $section['per_viewer'] ) && (int) ( $section['cache_ttl'] ?? 0 ) > 0;
	}

	/**
	 * The transient key for a section and query.
	 *
	 * @param string $section_id A section id.
	 * @param Query  $query      The query.
	 */
	public static function key( string $section_id, Query $query ): string {
		$generations = self::generations();
		$module      = strstr( $section_id, '.', true );
		$module      = false === $module ? $section_id : $module;
		$locale      = function_exists( 'determine_locale' ) ? determine_locale() : '';

		return self::PREFIX . md5(
			implode(
				'|',
				array(
					$section_id,
					(int) ( $generations['*'] ?? 0 ),
					(int) ( $generations[ $module ] ?? 0 ),
					(int) ( $generations[ $section_id ] ?? 0 ),
					$query->hash(),
					$locale,
				)
			)
		);
	}

	/**
	 * Flush cached results.
	 *
	 * Each id is a section id (`booking.revenue-trend`) or a module id
	 * (`booking`, every section of that module). An empty list flushes every
	 * section: an action cannot tell core which module fired it, so a plugin
	 * that wants only its own should pass its module id.
	 *
	 * @param mixed $ids Section and/or module ids.
	 */
	public static function flush( $ids = array() ): void {
		$ids         = is_array( $ids ) ? $ids : ( is_string( $ids ) && '' !== $ids ? array( $ids ) : array() );
		$generations = self::generations();

		$targets = array();
		foreach ( $ids as $id ) {
			if ( is_string( $id ) && 1 === preg_match( '/^[a-z][a-z0-9-]*(\.[a-z0-9][a-z0-9-]*)?$/', $id ) ) {
				$targets[] = $id;
			}
		}
		if ( array() === $targets ) {
			$targets = array( '*' );
		}

		foreach ( array_unique( $targets ) as $target ) {
			$generations[ $target ] = (int) ( $generations[ $target ] ?? 0 ) + 1;
		}

		update_option( self::OPTION_GENERATIONS, $generations, false );
	}

	/**
	 * The stored generation counters.
	 *
	 * @return array<string, int>
	 */
	private static function generations(): array {
		$stored = get_option( self::OPTION_GENERATIONS, array() );

		return is_array( $stored ) ? $stored : array();
	}
}
