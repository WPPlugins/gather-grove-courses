<?php
/**
 * A short edit history for managed messages.
 *
 * @package GatherGrove\Core\Messages
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Messages;

defined( 'ABSPATH' ) || exit;

/**
 * Who changed a message, when, and what it said before — "Rob · Sep 28 3:02pm
 * · Message [Restore]". Stored by core so every writer (the owner's own
 * settings screen, Pulse, Studio Voice) lands in ONE history; written by the
 * OWNER after each successful write. core 0.69.0; bundle-handshakes §2.18.
 *
 * **Storage.** One NON-autoloaded option per plugin,
 * `gather_grove_message_edits_{plugin}` (the plugin is the key's prefix:
 * `booking.reminder` → `booking`), shaped
 * `key => list<{at, user_id, source, what, before}>`, oldest first on disk.
 * The last {@see KEEP} entries per key are kept; every `before` value is cut
 * at {@see MAX_FIELD} characters.
 *
 * - `at`: UTC, `Y-m-d H:i:s`.
 * - `source`: 'pulse' | 'voice' | 'owner'.
 * - `what`: 'wording' | 'enabled' | 'reset'.
 * - `before`: field id → the value BEFORE this change (for 'enabled',
 *   `{enabled: '1'|'0'}`), so "Restore" is a save of this snapshot.
 */
final class EditLog {

	/** Option prefix; the plugin slug follows. */
	public const OPTION_PREFIX = 'gather_grove_message_edits_';

	/** Entries kept per message key. */
	public const KEEP = 10;

	/** Characters kept per `before` field. */
	public const MAX_FIELD = 5000;

	/** @var list<string> */
	private const SOURCES = array( 'pulse', 'voice', 'owner' );

	/** @var list<string> */
	private const WHATS = array( 'wording', 'enabled', 'reset' );

	private function __construct() {
	}

	/**
	 * Append one entry for `$key`. False (nothing written) for a malformed
	 * key or an unknown `$what`. An unknown `source` is stored as 'owner'.
	 *
	 * @param string                              $key    Message key.
	 * @param string                              $what   'wording' | 'enabled' | 'reset'.
	 * @param array<string, mixed>                $before Field id → the value before the change.
	 * @param array{user_id?:int, source?:string} $by     Who, from where.
	 */
	public static function record( string $key, string $what, array $before, array $by ): bool {
		$plugin = self::plugin_of( $key );
		if ( null === $plugin || ! in_array( $what, self::WHATS, true ) ) {
			return false;
		}

		$source = is_string( $by['source'] ?? null ) && in_array( $by['source'], self::SOURCES, true ) ? $by['source'] : 'owner';
		$clean  = array();
		foreach ( $before as $field => $value ) {
			if ( ! is_string( $field ) && ! is_int( $field ) ) {
				continue;
			}
			if ( is_bool( $value ) ) {
				$value = $value ? '1' : '0';
			}
			if ( ! is_scalar( $value ) && null !== $value ) {
				continue;
			}
			$clean[ (string) $field ] = self::cut( (string) $value );
		}

		$log         = self::read( $plugin );
		$entries     = $log[ $key ] ?? array();
		$entries[]   = array(
			'at'      => gmdate( 'Y-m-d H:i:s' ),
			'user_id' => is_numeric( $by['user_id'] ?? null ) ? max( 0, (int) $by['user_id'] ) : 0,
			'source'  => $source,
			'what'    => $what,
			'before'  => $clean,
		);
		$log[ $key ] = array_slice( $entries, -self::KEEP );

		return (bool) update_option( self::OPTION_PREFIX . $plugin, $log, false );
	}

	/**
	 * `$key`'s history, NEWEST FIRST, at most {@see KEEP} entries. Empty for
	 * a key with no history or a malformed key.
	 *
	 * @param string $key Message key.
	 * @return list<array{at:string, user_id:int, source:string, what:string, before:array<string,string>}>
	 */
	public static function for( string $key ): array {
		$plugin = self::plugin_of( $key );
		if ( null === $plugin ) {
			return array();
		}
		$entries = self::read( $plugin )[ $key ] ?? array();
		return array_reverse( array_values( $entries ) );
	}

	/**
	 * The stored log for a plugin, keeping only well-shaped entries.
	 *
	 * @param string $plugin Plugin slug.
	 * @return array<string, list<array{at:string, user_id:int, source:string, what:string, before:array<string,string>}>>
	 */
	private static function read( string $plugin ): array {
		$raw = get_option( self::OPTION_PREFIX . $plugin, array() );
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $key => $entries ) {
			if ( ! is_string( $key ) || ! is_array( $entries ) ) {
				continue;
			}
			$list = array();
			foreach ( $entries as $entry ) {
				if ( ! is_array( $entry ) || ! is_string( $entry['at'] ?? null ) || ! is_array( $entry['before'] ?? null ) ) {
					continue;
				}
				$list[] = array(
					'at'      => $entry['at'],
					'user_id' => (int) ( $entry['user_id'] ?? 0 ),
					'source'  => (string) ( $entry['source'] ?? 'owner' ),
					'what'    => (string) ( $entry['what'] ?? '' ),
					'before'  => array_map( 'strval', array_filter( $entry['before'], 'is_scalar' ) ),
				);
			}
			if ( $list ) {
				$out[ $key ] = array_slice( $list, -self::KEEP );
			}
		}
		return $out;
	}

	/**
	 * The plugin slug a key's history is stored under, or null for a
	 * malformed key.
	 *
	 * @param string $key Message key.
	 */
	private static function plugin_of( string $key ): ?string {
		if ( 1 !== preg_match( MessageRegistry::KEY_PATTERN, $key ) ) {
			return null;
		}
		return strstr( $key, '.', true );
	}

	/**
	 * A value cut at {@see MAX_FIELD} characters (multibyte-safe).
	 *
	 * @param string $value Raw value.
	 */
	private static function cut( string $value ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, self::MAX_FIELD ) : substr( $value, 0, self::MAX_FIELD );
	}
}
