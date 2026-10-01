<?php
/**
 * Dead-letter log — where {@see JobRunner} parks a job that has exhausted its
 * retry attempts.
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Async;

defined( 'ABSPATH' ) || exit;

/**
 * A bounded, queryable record of jobs the retry layer gave up on.
 *
 * This is the "DLQ" half of ADR 0001's Async payload (longevity gap #3): when a
 * {@see JobRunner}-registered handler keeps throwing past its `max_attempts`,
 * the job lands here instead of churning forever or vanishing. A studio (or a
 * consumer's admin screen) can then SEE what was lost and why.
 *
 * The table is created lazily on first write ({@see tableExists()} || install)
 * — core is a vendored file-copy with no activation hook of its own, so there is
 * nowhere to run a migration up front. This mirrors notion-sync's hand-rolled
 * `RetryQueue` (the local reinvention this payload converges).
 *
 * PII note: `args` is whatever the consumer enqueued. Consumers should keep job
 * args free of secrets/PII for the same reason the rest of core's logging is.
 */
final class DeadLetterLog {

	/**
	 * Table name (without the `$wpdb->prefix`).
	 */
	public const TABLE = 'gg_core_dead_letters';

	/**
	 * The most rows the table keeps. "Bounded" was in the docblock from the
	 * start, but nothing enforced it: a job failing every minute grew the
	 * table forever. After each insert the oldest rows past this count go.
	 */
	public const MAX_ROWS = 1000;

	/**
	 * Fully-qualified, prefixed table name for the current site.
	 *
	 * @return string
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * Whether the dead-letter table exists yet.
	 *
	 * @return bool
	 */
	public static function table_exists(): bool {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
	}

	/**
	 * Create the dead-letter table. Idempotent (dbDelta).
	 *
	 * @return void
	 */
	public static function install(): void {
		global $wpdb;
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			created_at DATETIME NOT NULL,
			hook VARCHAR(191) NOT NULL DEFAULT '',
			job_group VARCHAR(191) NOT NULL DEFAULT '',
			attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			status VARCHAR(16) NOT NULL DEFAULT 'dead',
			args LONGTEXT NOT NULL,
			last_error TEXT NULL,
			PRIMARY KEY  (id),
			KEY idx_hook (hook),
			KEY idx_status (status)
		) {$charset};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Record a dead-lettered job. Creates the table on first use.
	 *
	 * @param string                   $hook     The action hook the job ran on.
	 * @param string                   $group    The Action Scheduler group (may be '').
	 * @param array<int|string, mixed> $args  The job's handler arguments.
	 * @param int                      $attempts How many attempts were made before giving up.
	 * @param string                   $error    The last failure message.
	 * @return void
	 */
	public static function record( string $hook, string $group, array $args, int $attempts, string $error ): void {
		if ( ! self::table_exists() ) {
			self::install();
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			self::table(),
			array(
				'created_at' => current_time( 'mysql', true ),
				'hook'       => mb_substr( $hook, 0, 191 ),
				'job_group'  => mb_substr( $group, 0, 191 ),
				'attempts'   => $attempts,
				'status'     => 'dead',
				'args'       => (string) wp_json_encode( array_values( $args ) ),
				'last_error' => mb_substr( $error, 0, 1000 ),
			),
			array( '%s', '%s', '%s', '%d', '%s', '%s', '%s' )
		);

		self::trim();
	}

	/**
	 * Drop the oldest rows beyond {@see MAX_ROWS}. Called after every insert
	 * so the table can never grow past the bound by more than one row.
	 *
	 * @return int Rows removed.
	 */
	public static function trim(): int {
		global $wpdb;
		$table = self::table();

		// The id of the oldest row we KEEP; everything below it goes. A
		// derived-table subquery would do it in one statement, but two plain
		// indexed queries are clearer and are what every MySQL flavour runs.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$cutoff = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i ORDER BY id DESC LIMIT 1 OFFSET %d", $table, self::MAX_ROWS ) );
		if ( null === $cutoff || '' === $cutoff ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE id <= %d", $table, (int) $cutoff ) );

		return is_numeric( $deleted ) ? (int) $deleted : 0;
	}

	/**
	 * The most recent dead-lettered jobs, newest first.
	 *
	 * Pass `$hook` to scope to a single consumer's jobs — essential when more
	 * than one GG plugin shares this table and a consumer's admin screen should
	 * only show its own dead-letters.
	 *
	 * @param int         $limit Max rows to return.
	 * @param string|null $hook  Restrict to this hook (null = every hook).
	 * @return array<int, object>
	 */
	public static function recent( int $limit = 25, ?string $hook = null ): array {
		if ( ! self::table_exists() ) {
			return array();
		}

		global $wpdb;
		$table = self::table();
		$limit = max( 1, $limit );

		// $table is `$wpdb->prefix . self::TABLE` — a compile-time constant, never
		// user input; the LIMIT (and hook, when scoped) are bound via prepare().
		if ( null !== $hook ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE hook = %s ORDER BY id DESC LIMIT %d", $table, $hook, $limit ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i ORDER BY id DESC LIMIT %d", $table, $limit ) );
		}

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Counts by status (always includes a `dead` key).
	 *
	 * @param string|null $hook Restrict to this hook (null = every hook).
	 * @return array<string, int>
	 */
	public static function counts( ?string $hook = null ): array {
		$out = array( 'dead' => 0 );

		if ( ! self::table_exists() ) {
			return $out;
		}

		global $wpdb;
		$table = self::table();

		if ( null !== $hook ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT status, COUNT(*) AS c FROM %i WHERE hook = %s GROUP BY status", $table, $hook ), ARRAY_A );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT status, COUNT(*) AS c FROM %i GROUP BY status", $table ), ARRAY_A );
		}

		foreach ( (array) $rows as $row ) {
			$out[ (string) $row['status'] ] = (int) $row['c'];
		}

		return $out;
	}

	/**
	 * Empty the dead-letter table, or just one hook's rows when `$hook` is given.
	 *
	 * A scoped clear is what lets a single consumer's "clear" button leave the
	 * other GG plugins' dead-letters untouched on a co-installed site.
	 *
	 * @param string|null $hook Restrict to this hook (null = truncate all).
	 * @return void
	 */
	public static function clear( ?string $hook = null ): void {
		if ( ! self::table_exists() ) {
			return;
		}

		global $wpdb;
		$table = self::table();

		if ( null !== $hook ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE hook = %s", $table, $hook ) );
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $table ) );
	}
}
