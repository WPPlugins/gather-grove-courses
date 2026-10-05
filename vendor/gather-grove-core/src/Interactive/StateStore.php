<?php
/**
 * Where a member's progress inside a widget is saved.
 *
 * @package GatherGrove\Core\Interactive
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Interactive;

defined( 'ABSPATH' ) || exit;

/**
 * Spec §6.1 — `{prefix}gg_core_widget_state`, one row per member per context.
 *
 * Saved to the account, not the browser (Rob, 2026-10-05, decision 6), so a
 * student who flips half a deck on their phone finds the same cards waiting on
 * their laptop. This only remembers where someone is *inside* a widget;
 * lesson completion stays with the plugin that owns the lesson.
 *
 * ## 🚨 Installed lazily
 *
 * Core is vendored and has no activation hook, and WordPress never re-fires
 * activation on update anyway. So the store keeps its schema version in
 * `gg_core_widget_state_db` and runs `dbDelta` the first time it is written
 * while that option is behind — the same create-on-first-use posture as
 * `Async\DeadLetterLog`. Reads, exports and erasures on a site that never
 * saved anything answer "nothing" without creating the table.
 *
 * ## Bounded
 *
 * A state is ≤ 8 KB and a member keeps at most {@see self::MAX_ROWS} rows;
 * past that the least recently updated go. Personal data: registered with
 * WordPress's exporter and eraser, and deleted with the user.
 */
final class StateStore {

	public const TABLE        = 'gg_core_widget_state';
	public const SCHEMA       = '1';
	public const SCHEMA_OPT   = 'gg_core_widget_state_db';
	public const MAX_BYTES    = 8192;
	public const MAX_ROWS     = 500;
	public const EXPORTER_KEY = 'gather-grove-widget-state';

	private function __construct() {
	}

	public static function register_hooks(): void {
		add_action( 'deleted_user', array( __CLASS__, 'delete_for_user' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * Whether the table has been created at the current schema.
	 */
	public static function installed(): bool {
		return self::SCHEMA === (string) get_option( self::SCHEMA_OPT, '' );
	}

	/**
	 * Create or upgrade the table when the stored schema version is behind.
	 * Idempotent (dbDelta).
	 */
	public static function maybe_install(): void {
		if ( self::installed() ) {
			return;
		}

		global $wpdb;
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT UNSIGNED NOT NULL,
			context VARCHAR(120) NOT NULL,
			widget VARCHAR(130) NOT NULL DEFAULT '',
			state_json TEXT NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY user_context (user_id,context),
			KEY user_updated (user_id,updated_at)
		) {$charset};";

		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		dbDelta( $sql );

		update_option( self::SCHEMA_OPT, self::SCHEMA, false );
	}

	/**
	 * A member's saved state for a context, or null.
	 *
	 * @return array<mixed>|null
	 */
	public static function get( int $user_id, string $context ): ?array {
		if ( $user_id <= 0 || ! self::installed() ) {
			return null;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$json = $wpdb->get_var(
			$wpdb->prepare( 'SELECT state_json FROM %i WHERE user_id = %d AND context = %s', self::table(), $user_id, $context )
		);
		if ( ! is_string( $json ) ) {
			return null;
		}

		$state = json_decode( $json, true );
		return is_array( $state ) ? $state : null;
	}

	/**
	 * Save a member's state for a context. False when it is over the size cap
	 * or the write failed.
	 *
	 * @param array<mixed> $state
	 */
	public static function put( int $user_id, string $context, string $widget, array $state ): bool {
		if ( $user_id <= 0 || ! StateContext::valid( $context ) ) {
			return false;
		}

		$json = wp_json_encode( $state );
		if ( ! is_string( $json ) || strlen( $json ) > self::MAX_BYTES ) {
			return false;
		}

		self::maybe_install();

		global $wpdb;
		$now = current_time( 'mysql', true );

		// One statement, so two tabs saving at once can't race a
		// read-then-insert into a duplicate-key error.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ok = $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (user_id, context, widget, state_json, updated_at) VALUES (%d, %s, %s, %s, %s)
				ON DUPLICATE KEY UPDATE widget = VALUES(widget), state_json = VALUES(state_json), updated_at = VALUES(updated_at)',
				self::table(),
				$user_id,
				$context,
				$widget,
				$json,
				$now
			)
		);

		if ( false === $ok ) {
			return false;
		}

		self::trim( $user_id );
		return true;
	}

	/**
	 * Keep a member to {@see self::MAX_ROWS}, dropping the least recently
	 * updated.
	 */
	private static function trim( int $user_id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$cutoff = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT updated_at FROM %i WHERE user_id = %d ORDER BY updated_at DESC, id DESC LIMIT 1 OFFSET %d',
				self::table(),
				$user_id,
				self::MAX_ROWS
			)
		);
		if ( null === $cutoff ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			$wpdb->prepare( 'DELETE FROM %i WHERE user_id = %d AND updated_at <= %s', self::table(), $user_id, $cutoff )
		);
	}

	/**
	 * Every row for a member (on `deleted_user`, and for the eraser).
	 *
	 * @return int Rows removed.
	 */
	public static function delete_for_user( $user_id ): int {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || ! self::installed() ) {
			return 0;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$n = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE user_id = %d', self::table(), $user_id ) );
		return (int) $n;
	}

	/**
	 * @param array<string, mixed> $exporters
	 * @return array<string, mixed>
	 */
	public static function register_exporter( $exporters ): array {
		$exporters                       = is_array( $exporters ) ? $exporters : array();
		$exporters[ self::EXPORTER_KEY ] = array(
			'exporter_friendly_name' => __( 'Gather Grove interactive progress', 'gather-grove-core' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	/**
	 * @param array<string, mixed> $erasers
	 * @return array<string, mixed>
	 */
	public static function register_eraser( $erasers ): array {
		$erasers                       = is_array( $erasers ) ? $erasers : array();
		$erasers[ self::EXPORTER_KEY ] = array(
			'eraser_friendly_name' => __( 'Gather Grove interactive progress', 'gather-grove-core' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * WordPress personal-data exporter.
	 *
	 * @return array{data: list<array<string, mixed>>, done: bool}
	 */
	public static function export( $email, $page = 1 ): array {
		$user = get_user_by( 'email', (string) $email );
		if ( ! $user || ! self::installed() ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		$per    = 100;
		$offset = max( 0, ( (int) $page - 1 ) * $per );

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, context, widget, state_json, updated_at FROM %i WHERE user_id = %d ORDER BY id ASC LIMIT %d OFFSET %d',
				self::table(),
				(int) $user->ID,
				$per,
				$offset
			),
			ARRAY_A
		);

		$data = array();
		foreach ( $rows as $row ) {
			$data[] = array(
				'group_id'    => 'gather-grove-widget-state',
				'group_label' => __( 'Interactive progress', 'gather-grove-core' ),
				'item_id'     => 'gg-widget-state-' . (int) $row['id'],
				'data'        => array(
					array(
						'name'  => __( 'Where', 'gather-grove-core' ),
						'value' => (string) $row['context'],
					),
					array(
						'name'  => __( 'Widget', 'gather-grove-core' ),
						'value' => (string) $row['widget'],
					),
					array(
						'name'  => __( 'Progress', 'gather-grove-core' ),
						'value' => (string) $row['state_json'],
					),
					array(
						'name'  => __( 'Updated', 'gather-grove-core' ),
						'value' => (string) $row['updated_at'],
					),
				),
			);
		}

		return array(
			'data' => $data,
			'done' => count( $rows ) < $per,
		);
	}

	/**
	 * WordPress personal-data eraser.
	 *
	 * @return array{items_removed: bool, items_retained: bool, messages: array<string>, done: bool}
	 */
	public static function erase( $email, $page = 1 ): array {
		$user    = get_user_by( 'email', (string) $email );
		$removed = $user ? self::delete_for_user( (int) $user->ID ) : 0;

		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}
}
