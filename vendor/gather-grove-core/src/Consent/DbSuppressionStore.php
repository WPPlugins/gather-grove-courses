<?php
/**
 * The suppression list's table.
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Consent;

defined( 'ABSPATH' ) || exit;

/**
 * `{$wpdb->base_prefix}gg_core_suppressions` — one row per address hash,
 * channel and reason.
 *
 * ## 🔑 One table for the whole network
 *
 * Consent lives in user meta, which a multisite network shares, so a person
 * who unsubscribed has unsubscribed from every site of it. The suppression
 * list follows consent: `base_prefix`, not the site's `prefix`.
 *
 * ## Made up front, like `Identity\EmailChangeLog`
 *
 * `Suppressions::maybe_install()` runs on `init` at priority 5 and whenever
 * core's version option says the schema is older — so it runs on a plugin
 * UPDATE, not only on activation (core has no activation hook of its own).
 * A write still installs as a last resort.
 *
 * @since 0.84.0
 */
final class DbSuppressionStore implements SuppressionStore {

	/** Table name (without the prefix). */
	public const TABLE = 'gg_core_suppressions';

	/**
	 * Whether the table answered this request (null = not asked yet).
	 *
	 * @var bool|null
	 */
	private ?bool $exists = null;

	public static function table(): string {
		global $wpdb;
		$prefix = isset( $wpdb->base_prefix ) && '' !== (string) $wpdb->base_prefix ? (string) $wpdb->base_prefix : (string) ( $wpdb->prefix ?? 'wp_' );
		return $prefix . self::TABLE;
	}

	/** Idempotent (dbDelta). */
	public static function install(): void {
		global $wpdb;
		if ( ! self::has_db() ) {
			return;
		}
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			address_hash CHAR(64) NOT NULL,
			channel VARCHAR(16) NOT NULL,
			reason VARCHAR(20) NOT NULL,
			source VARCHAR(64) NOT NULL DEFAULT '',
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY address_channel_reason (address_hash,channel,reason)
		) {$charset};";

		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		dbDelta( $sql );
	}

	/**
	 * Asks the table itself rather than SHOW TABLES, which can't see a
	 * temporary table (the WordPress test suite makes every created table one).
	 */
	public function table_exists(): bool {
		if ( null !== $this->exists ) {
			return $this->exists;
		}
		global $wpdb;
		if ( ! self::has_db() ) {
			return false;
		}
		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->exists = false !== $wpdb->query( $wpdb->prepare( 'SELECT 1 FROM %i LIMIT 0', self::table() ) );
		$wpdb->suppress_errors( $suppress );
		return $this->exists;
	}

	/** Forget the cached answer (after an install). */
	public function forget_existence(): void {
		$this->exists = null;
	}

	public function insert( string $hash, string $channel, string $reason, string $source ): bool {
		if ( ! self::has_db() ) {
			return false;
		}
		if ( ! $this->table_exists() ) {
			self::install();
			$this->forget_existence();
			if ( ! $this->table_exists() ) {
				return false;
			}
		}

		global $wpdb;
		// INSERT IGNORE: the unique key folds a repeat into the row it repeats,
		// so the FIRST reason's source and date are the ones kept.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (address_hash, channel, reason, source, created_at) VALUES (%s, %s, %s, %s, %s)',
				self::table(),
				$hash,
				substr( $channel, 0, 16 ),
				substr( $reason, 0, 20 ),
				Suppressions::cut_source( $source, Suppressions::SOURCE_MAX ),
				gmdate( 'Y-m-d H:i:s' )
			)
		);
		return is_int( $rows ) && $rows > 0;
	}

	public function delete( string $hash, string $channel, array $reasons ): int {
		if ( array() === $reasons || ! $this->table_exists() ) {
			return 0;
		}

		global $wpdb;
		$gone = 0;
		foreach ( $reasons as $reason ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$rows  = $wpdb->query(
				$wpdb->prepare(
					'DELETE FROM %i WHERE address_hash = %s AND channel = %s AND reason = %s',
					self::table(),
					$hash,
					$channel,
					(string) $reason
				)
			);
			$gone += is_int( $rows ) ? $rows : 0;
		}
		return $gone;
	}

	public function reasons( string $hash, string $channel ): array {
		if ( ! $this->table_exists() ) {
			return array();
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT reason FROM %i WHERE address_hash = %s AND channel = %s ORDER BY reason ASC',
				self::table(),
				$hash,
				$channel
			)
		);
		return is_array( $rows ) ? array_values( array_map( 'strval', $rows ) ) : array();
	}

	public function source( string $hash, string $channel, string $reason ): ?string {
		if ( ! $this->table_exists() ) {
			return null;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$source = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT source FROM %i WHERE address_hash = %s AND channel = %s AND reason = %s',
				self::table(),
				$hash,
				$channel,
				$reason
			)
		);
		return null === $source ? null : (string) $source;
	}

	/**
	 * Every account with a value under either key, as `[ email, key, value ]`
	 * — the one-off backfill when the table is new, so an opt-out recorded
	 * before 0.84.0 outlives its account too.
	 *
	 * @param string $stop_key   The email global-stop meta key.
	 * @param string $record_key The email marketing record meta key.
	 * @return array<int, array{email:string, key:string, value:mixed}>
	 */
	public function refusals_in_user_meta( string $stop_key, string $record_key ): array {
		if ( ! self::has_db() || ! method_exists( $GLOBALS['wpdb'], 'get_results' ) ) {
			return array();
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT u.user_email AS email, m.meta_key AS meta_key, m.meta_value AS meta_value FROM %i m INNER JOIN %i u ON u.ID = m.user_id WHERE m.meta_key = %s OR m.meta_key = %s',
				$wpdb->usermeta,
				$wpdb->users,
				$stop_key,
				$record_key
			),
			ARRAY_A
		);

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'email' => (string) ( $row['email'] ?? '' ),
				'key'   => (string) ( $row['meta_key'] ?? '' ),
				'value' => function_exists( 'maybe_unserialize' ) ? maybe_unserialize( $row['meta_value'] ?? '' ) : ( $row['meta_value'] ?? '' ),
			);
		}
		return $out;
	}

	private static function has_db(): bool {
		global $wpdb;
		return isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'query' );
	}
}
