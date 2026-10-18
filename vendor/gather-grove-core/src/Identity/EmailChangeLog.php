<?php
/**
 * One row per login-email change: who, from, to, when, from where.
 *
 * The audit trail behind docs/member-email-change-spec.md §5. Created lazily
 * on first write, like {@see \GatherGrove\Core\Async\DeadLetterLog} — core is
 * a vendored copy with no activation hook of its own.
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Identity;

defined( 'ABSPATH' ) || exit;

final class EmailChangeLog {

	/** Table name (without the `$wpdb->prefix`). */
	public const TABLE = 'gg_core_email_changes';

	/** Schema version, kept in an option so the table is made once, up front. */
	public const SCHEMA_VERSION = '1';

	public const VERSION_OPTION = 'gather_grove_core_email_changes_schema';

	/**
	 * Creates the table early in a request (on `init`), never in the middle of
	 * someone's save: CREATE TABLE commits any open transaction, which would
	 * make a half-finished change permanent. record() still installs as a
	 * last resort.
	 */
	public static function maybe_install(): void {
		if ( self::SCHEMA_VERSION === (string) get_option( self::VERSION_OPTION, '' ) ) {
			return;
		}
		self::install();
		update_option( self::VERSION_OPTION, self::SCHEMA_VERSION );
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * Asks the table itself rather than SHOW TABLES, which can't see a
	 * temporary table (the WordPress test suite makes every created table one).
	 */
	public static function table_exists(): bool {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$exists = false !== $wpdb->query( $wpdb->prepare( 'SELECT 1 FROM %i LIMIT 0', self::table() ) );
		$wpdb->suppress_errors( $suppress );
		return $exists;
	}

	/** Idempotent (dbDelta). */
	public static function install(): void {
		global $wpdb;
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT UNSIGNED NOT NULL,
			old_email VARCHAR(191) NOT NULL DEFAULT '',
			new_email VARCHAR(191) NOT NULL DEFAULT '',
			actor_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			actor_role VARCHAR(20) NOT NULL DEFAULT '',
			source VARCHAR(64) NOT NULL DEFAULT '',
			status VARCHAR(16) NOT NULL DEFAULT 'applied',
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY idx_user (user_id),
			KEY idx_old_email (old_email),
			KEY idx_new_email (new_email)
		) {$charset};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * @param array{user_id: int, old_email: string, new_email: string, actor_id: int, actor_role: string, source: string, status?: string} $row
	 */
	public static function record( array $row ): void {
		if ( ! self::table_exists() ) {
			self::install();
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			self::table(),
			array(
				'user_id'    => (int) $row['user_id'],
				'old_email'  => mb_substr( (string) $row['old_email'], 0, 191 ),
				'new_email'  => mb_substr( (string) $row['new_email'], 0, 191 ),
				'actor_id'   => (int) $row['actor_id'],
				'actor_role' => mb_substr( (string) $row['actor_role'], 0, 20 ),
				'source'     => mb_substr( (string) $row['source'], 0, 64 ),
				'status'     => mb_substr( (string) ( $row['status'] ?? 'applied' ), 0, 16 ),
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * The account's changes, newest first.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function for_user( int $user_id, int $limit = 20 ): array {
		if ( ! self::table_exists() ) {
			return array();
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE user_id = %d ORDER BY id DESC LIMIT %d', self::table(), $user_id, $limit ),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}
}
