<?php
/**
 * The key canary: did this site's security keys change?
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Site;

defined( 'ABSPATH' ) || exit;

/**
 * Fingerprints the eight `wp-config.php` keys and salts and notices when they
 * change (docs/site-identity-spec-draft.md §2).
 *
 * A new host writes its own `wp-config.php` with new salts. Every credential
 * vault, Forms' upload encryption and every signed link are keyed on them, so
 * a key change silently turns stored secrets into noise. Nothing errors. This
 * makes it loud.
 *
 * ## Fingerprints, never secrets
 *
 * Option {@see OPTION} (not autoloaded) holds one HMAC per constant:
 * `hash_hmac( 'sha256', 'gather-grove-key-canary', <value> )` — the value is
 * the HMAC KEY, so the stored print reveals nothing about it. One print per
 * constant, so the notice can name which changed. A constant that is not
 * defined (or still holds WordPress's placeholder phrase) is printed from
 * {@see wp_salt()}'s value for its scheme, which is what WordPress itself then
 * uses, so a site without constants is covered too.
 *
 * ## Lifecycle
 *
 * - The first check writes the baseline (on an existing site: the first load
 *   after the core update).
 * - A mismatch fires {@see EVENT_KEYS_CHANGED} ONCE per distinct set of new
 *   prints and records `changed` = `{ names, set, at }`.
 * - When the old keys come back, the next check matches and `changed` clears.
 * - {@see rebaseline()} ("I've reconnected everything") takes the current keys
 *   as the new baseline.
 *
 * Checked on `admin_init` and at the start of every cron run ({@see CronGate}).
 *
 * @since 0.81.0
 */
final class KeyCanary {

	public const OPTION = 'gather_grove_site_keys';

	public const EVENT_KEYS_CHANGED = 'gather_grove/site/keys_changed';

	/**
	 * Filter: who is affected when the keys change. Each row is
	 * `[ 'label' => string, 'fix_url' => string, 'keys' => string[] (optional) ]`.
	 * A row with `keys` is shown only when one of those constants changed.
	 */
	public const FILTER_DEPENDENTS = 'gather_grove/site/key_dependents';

	/** The data the HMAC is computed over; the secret is the key. */
	private const PRINT_DATA = 'gather-grove-key-canary';

	/** WordPress's wp-config-sample.php placeholder; wp_salt() ignores it too. */
	private const PLACEHOLDER = 'put your unique phrase here';

	public const CONSTANTS = array(
		'AUTH_KEY',
		'SECURE_AUTH_KEY',
		'LOGGED_IN_KEY',
		'NONCE_KEY',
		'AUTH_SALT',
		'SECURE_AUTH_SALT',
		'LOGGED_IN_SALT',
		'NONCE_SALT',
	);

	/**
	 * Reads a constant's secret by name. Defaults to {@see read_secret()};
	 * tests inject their own, because a PHP constant cannot change mid-process.
	 *
	 * @var callable(string): string
	 */
	private $reader;

	/**
	 * @param callable|null $reader `fn( string $constant ): string`.
	 */
	public function __construct( ?callable $reader = null ) {
		$this->reader = $reader ?? array( self::class, 'read_secret' );
	}

	/**
	 * Check on every admin page load, and register core's own dependents.
	 *
	 * @return void
	 */
	public static function register_hooks(): void {
		add_action( 'admin_init', array( self::class, 'on_admin_init' ), 1, 0 );
		add_filter( self::FILTER_DEPENDENTS, array( self::class, 'core_dependents' ), 5, 1 );
	}

	/**
	 * `admin_init`: eight HMACs and one option read.
	 *
	 * @return void
	 */
	public static function on_admin_init(): void {
		( new self() )->check();
	}

	/**
	 * The secret WordPress actually uses for a constant: its value, or — when
	 * it is undefined, empty or the placeholder — wp_salt()'s value for that
	 * scheme (the DB-stored fallback).
	 *
	 * @param string $name One of {@see CONSTANTS}.
	 * @return string
	 */
	public static function read_secret( string $name ): string {
		if ( defined( $name ) ) {
			$value = (string) constant( $name );
			if ( '' !== $value && self::PLACEHOLDER !== $value ) {
				return $value;
			}
		}

		if ( ! function_exists( 'wp_salt' ) ) {
			return '';
		}

		$scheme = strtolower( (string) preg_replace( '/_(KEY|SALT)$/', '', $name ) );
		$part   = '_KEY' === substr( $name, -4 ) ? 'key' : 'salt';

		return wp_salt( $scheme ) . '|' . $part;
	}

	/**
	 * The current fingerprints, one per constant.
	 *
	 * @return array<string, string>
	 */
	public function prints(): array {
		$out = array();
		foreach ( self::CONSTANTS as $name ) {
			$out[ $name ] = hash_hmac( 'sha256', self::PRINT_DATA, (string) ( $this->reader )( $name ) );
		}
		return $out;
	}

	/**
	 * Compare the keys against the baseline. Writes the baseline when there is
	 * none; fires the event once per new set of prints; clears the state when
	 * the keys match again.
	 *
	 * @return string[] The constants that differ from the baseline (empty = all match).
	 */
	public function check(): array {
		$current = $this->prints();
		$stored  = get_option( self::OPTION, false );

		if ( ! is_array( $stored ) || ! is_array( $stored['prints'] ?? null ) || array() === $stored['prints'] ) {
			$this->save( $current, null );
			return array();
		}

		$changed = array();
		foreach ( self::CONSTANTS as $name ) {
			if ( ! hash_equals( (string) ( $stored['prints'][ $name ] ?? '' ), $current[ $name ] ) ) {
				$changed[] = $name;
			}
		}

		$previous = is_array( $stored['changed'] ?? null ) ? $stored['changed'] : null;

		if ( array() === $changed ) {
			if ( null !== $previous ) {
				$stored['changed'] = null;
				update_option( self::OPTION, $stored, false );
			}
			return array();
		}

		$set = hash( 'sha256', implode( '|', $current ) );
		if ( null !== $previous && ( $previous['set'] ?? '' ) === $set ) {
			return $changed;
		}

		$stored['changed'] = array(
			'names' => $changed,
			'set'   => $set,
			'at'    => gmdate( 'Y-m-d H:i:s' ),
		);
		update_option( self::OPTION, $stored, false );

		/**
		 * This site's security keys changed: anything encrypted or signed with
		 * the old keys can no longer be read (site identity §2). Fires once per
		 * distinct set of new keys. Mark a connection "needs reconnecting"
		 * rather than failing silently.
		 *
		 * @since 0.81.0
		 *
		 * @param string[] $changed_names The constants that changed, e.g. `AUTH_KEY`.
		 */
		do_action( self::EVENT_KEYS_CHANGED, $changed );

		return $changed;
	}

	/**
	 * The recorded change, or null when the keys match the baseline.
	 *
	 * @return array{names: string[], set: string, at: string}|null
	 */
	public static function changed(): ?array {
		$stored = get_option( self::OPTION, false );

		return is_array( $stored ) && is_array( $stored['changed'] ?? null ) ? $stored['changed'] : null;
	}

	/**
	 * "I've reconnected everything": the current keys become the baseline.
	 *
	 * @return void
	 */
	public function rebaseline(): void {
		$this->save( $this->prints(), null );
	}

	/**
	 * Rows naming what the change broke, from {@see FILTER_DEPENDENTS}.
	 *
	 * @param string[] $changed The constants that changed.
	 * @return array<int, array{label: string, fix_url: string}>
	 */
	public static function dependents( array $changed ): array {
		$rows = apply_filters( self::FILTER_DEPENDENTS, array() );
		$out  = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! is_array( $row ) || '' === trim( (string) ( $row['label'] ?? '' ) ) ) {
				continue;
			}
			$keys = $row['keys'] ?? null;
			if ( is_array( $keys ) && array() !== $keys && array() === array_intersect( $keys, $changed ) ) {
				continue;
			}
			$out[] = array(
				'label'   => (string) $row['label'],
				'fix_url' => (string) ( $row['fix_url'] ?? '' ),
			);
		}

		return $out;
	}

	/**
	 * Core's own rows: signed links (wp_hash() / wp_salt( 'auth' )) and the
	 * Email delivery provider key (the `mail` credential vault, AUTH_KEY).
	 *
	 * @param mixed $rows Rows so far.
	 * @return array<int, array<string, mixed>>
	 */
	public static function core_dependents( $rows ): array {
		$rows   = is_array( $rows ) ? $rows : array();
		$rows[] = array(
			'label'   => __( 'Links already sent by email (sign-in, unsubscribe and similar links) stop working; new ones work', 'gather-grove-core' ),
			'fix_url' => '',
			'keys'    => array( 'AUTH_KEY', 'AUTH_SALT' ),
		);

		if ( '' !== ( new \GatherGrove\Core\Mail\Connection() )->provider_id() ) {
			$rows[] = array(
				'label'   => __( 'Email delivery: the email provider key', 'gather-grove-core' ),
				'fix_url' => \GatherGrove\Core\Mail\Admin\EmailDeliveryPage::url(),
				'keys'    => array( 'AUTH_KEY' ),
			);
		}

		return $rows;
	}

	/**
	 * @param array<string, string>     $prints  Fingerprints.
	 * @param array<string, mixed>|null $changed The recorded change.
	 * @return void
	 */
	private function save( array $prints, ?array $changed ): void {
		update_option(
			self::OPTION,
			array(
				'v'       => 1,
				'set_at'  => gmdate( 'Y-m-d H:i:s' ),
				'prints'  => $prints,
				'changed' => $changed,
			),
			false
		);
	}
}
