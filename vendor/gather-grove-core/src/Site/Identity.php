<?php
/**
 * Site identity: is this the live site, or a copy of it?
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Site;

defined( 'ABSPATH' ) || exit;

/**
 * Records the site's canonical address and answers "is this a copy?"
 * (docs/site-identity-spec-draft.md §3).
 *
 * A staging site, a host's temporary URL, or the old host left running after
 * DNS moves runs every scheduled job with the live Stripe, Postmark and Notion
 * keys. Copy mode is how core stops that: {@see CronGate} holds every suite
 * job while {@see is_copy()} answers true, and {@see Notices} asks a person
 * which this site is.
 *
 * ## The canonical address
 *
 * Option {@see OPTION}: `[ v, home, set_at, decisions ]`. `home` is the RAW
 * `home` option, normalized ({@see normalize()}), never `home_url()`, which
 * multilingual and CDN plugins filter per request. It is written on the first
 * check, the same way {@see KeyCanary} takes its baseline.
 *
 * ## Copy mode (§3.1, decisions Q2 + Q3)
 *
 * 1. The constant {@see LIVE_CONSTANT} overrides everything: `true` = live,
 *    `false` = copy.
 * 2. Otherwise a person's `live` decision for the CURRENT address = live.
 * 3. Otherwise the current address differs from the canonical one = copy
 *    (`url`). An http→https or www change counts: it is the prompt that
 *    re-registers Stripe and Postmark webhooks (Q2).
 * 4. Otherwise a `staging` / `development` / `local` environment type = copy
 *    (`environment`, Q3).
 *
 * Entering copy mode fires {@see EVENT_COPY_DETECTED} and sends the site admin
 * ONE email, guarded by an atomic `add_option()` on {@see NOTIFIED_OPTION}, so
 * concurrent requests cannot both send it. Leaving copy mode deletes the
 * guard, so a later entry emails again.
 *
 * @since 0.81.0
 */
final class Identity {

	public const OPTION = 'gather_grove_site_identity';

	/** Exists while copy mode has been announced (the one-email guard). */
	public const NOTIFIED_OPTION = 'gather_grove_site_copy_notified';

	/** `define( 'GATHER_GROVE_SITE_LIVE', true|false );` in wp-config.php. */
	public const LIVE_CONSTANT = 'GATHER_GROVE_SITE_LIVE';

	public const EVENT_COPY_DETECTED = 'gather_grove/site/copy_detected';
	public const EVENT_URL_CHANGED   = 'gather_grove/site/url_changed';

	/**
	 * Filter: what each plugin re-pointed after a move, for the "this site
	 * moved" report (since 0.85.0). Each row is `[ 'label' => string,
	 * 'status' => STATUS_*, 'detail' => string (optional, plain text),
	 * 'fix_url' => string (optional) ]`. Do the work on
	 * {@see EVENT_URL_CHANGED}, store the result, report it here.
	 */
	public const FILTER_URL_DEPENDENTS = 'gather_grove/site/url_dependents';

	public const STATUS_DONE   = 'done';
	public const STATUS_TODO   = 'todo';
	public const STATUS_FAILED = 'failed';

	public const DECISION_LIVE = 'live';
	public const DECISION_COPY = 'copy';

	public const WHY_URL         = 'url';
	public const WHY_ENVIRONMENT = 'environment';
	public const WHY_CONSTANT    = 'constant';

	/** Environment types that mean "not the live site" unless a person says so. */
	public const COPY_ENVIRONMENTS = array( 'staging', 'development', 'local' );

	/**
	 * This request's answer: `''` when live, else a WHY_* reason. Null until
	 * evaluated.
	 *
	 * @var string|null
	 */
	private static $why = null;

	/** @var bool Whether this request already tried to announce copy mode. */
	private static $announced = false;

	private function __construct() {}

	/**
	 * Whether this site is a suspected copy (automatic jobs paused).
	 *
	 * @return bool
	 */
	public static function is_copy(): bool {
		return '' !== self::why();
	}

	/**
	 * Why this site is in copy mode: `url`, `environment` or `constant`, or
	 * `''` when it is the live site.
	 *
	 * @return string
	 */
	public static function why(): string {
		if ( null === self::$why ) {
			self::$why = self::evaluate();
		}

		if ( '' !== self::$why ) {
			self::announce( self::$why );
		} elseif ( ! self::$announced ) {
			self::$announced = true;
			// Copy mode ended some other way (the address went back, the
			// environment type changed): re-arm the one-email guard.
			if ( false !== get_option( self::NOTIFIED_OPTION, false ) ) {
				delete_option( self::NOTIFIED_OPTION );
			}
		}

		return self::$why;
	}

	/**
	 * The address this site was last confirmed at (normalized).
	 *
	 * @return string
	 */
	public static function canonical_home(): string {
		return (string) self::state()['home'];
	}

	/**
	 * The site's current address: the raw `home` option, normalized.
	 *
	 * @return string
	 */
	public static function current_home(): string {
		return self::normalize( (string) get_option( 'home', '' ) );
	}

	/**
	 * Lowercased scheme and host, no trailing slash, port and path kept.
	 *
	 * @param string $url An address.
	 * @return string
	 */
	public static function normalize( string $url ): string {
		$url = trim( $url );
		if ( '' === $url ) {
			return '';
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return rtrim( strtolower( $url ), '/' );
		}

		$out = strtolower( (string) ( $parts['scheme'] ?? 'http' ) ) . '://' . strtolower( (string) $parts['host'] );
		if ( isset( $parts['port'] ) ) {
			$out .= ':' . (int) $parts['port'];
		}

		return $out . rtrim( (string) ( $parts['path'] ?? '' ), '/' );
	}

	/**
	 * A person's decision for an address (`live`, `copy`, or `''`).
	 *
	 * @param string $url A normalized address (default: the current one).
	 * @return string
	 */
	public static function decision( string $url = '' ): string {
		$url = '' === $url ? self::current_home() : $url;

		return (string) ( self::state()['decisions'][ $url ] ?? '' );
	}

	/**
	 * Whether the constant, rather than a person, decides.
	 *
	 * @return bool
	 */
	public static function forced(): bool {
		return defined( self::LIVE_CONSTANT );
	}

	/**
	 * "This is the live site now": the current address becomes canonical,
	 * copy mode ends and paused jobs run on the next tick. Fires
	 * {@see EVENT_URL_CHANGED} when the address actually moved.
	 *
	 * @return void
	 */
	public static function confirm_live(): void {
		$state   = self::state();
		$old     = (string) $state['home'];
		$current = self::current_home();

		$moved = '' !== $old && $old !== $current;

		$state['home']                  = $current;
		$state['set_at']                = gmdate( 'Y-m-d H:i:s' );
		$state['decisions'][ $current ] = self::DECISION_LIVE;
		if ( $moved ) {
			// The "this site moved" report reads it until "Got it" (0.85.0).
			$state['moved'] = array(
				'old' => $old,
				'new' => $current,
				'at'  => gmdate( 'Y-m-d H:i:s' ),
			);
		}
		self::save( $state );

		delete_option( self::NOTIFIED_OPTION );
		self::flush();

		if ( $moved ) {
			/**
			 * A person confirmed this site's new address (site identity §3.2).
			 * Re-register anything an outside service calls back on: provider
			 * webhooks, Stripe endpoints, calendar UIDs.
			 *
			 * @since 0.81.0
			 *
			 * @param string $old The previous canonical address.
			 * @param string $new The new canonical address.
			 */
			do_action( self::EVENT_URL_CHANGED, $old, $current );
		}
	}

	/**
	 * The last confirmed move, until a person has read the report.
	 *
	 * @return array{old: string, new: string, at: string}|null
	 */
	public static function moved(): ?array {
		$moved = self::state()['moved'] ?? null;

		return is_array( $moved ) && '' !== (string) ( $moved['new'] ?? '' ) ? $moved : null;
	}

	/**
	 * "Got it": the move report has been read.
	 *
	 * @return void
	 */
	public static function acknowledge_move(): void {
		$state = self::state();
		unset( $state['moved'] );
		self::save( $state );
	}

	/**
	 * The report's rows, from {@see FILTER_URL_DEPENDENTS}: rows without a
	 * label dropped, an unknown status read as "todo".
	 *
	 * @return array<int, array{label: string, status: string, detail: string, fix_url: string}>
	 */
	public static function url_dependents(): array {
		$rows = apply_filters( self::FILTER_URL_DEPENDENTS, array() );
		$out  = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! is_array( $row ) || '' === trim( (string) ( $row['label'] ?? '' ) ) ) {
				continue;
			}
			$status = (string) ( $row['status'] ?? '' );
			$out[]  = array(
				'label'   => (string) $row['label'],
				'status'  => in_array( $status, array( self::STATUS_DONE, self::STATUS_FAILED ), true ) ? $status : self::STATUS_TODO,
				'detail'  => (string) ( $row['detail'] ?? '' ),
				'fix_url' => (string) ( $row['fix_url'] ?? '' ),
			);
		}

		return $out;
	}

	/**
	 * "This is a copy, keep it paused": remembered for this address.
	 *
	 * @return void
	 */
	public static function mark_copy(): void {
		$state = self::state();

		$state['decisions'][ self::current_home() ] = self::DECISION_COPY;
		self::save( $state );
		self::flush();
	}

	/**
	 * Forget the decision for the current address (the banner's "Change"), so
	 * the full two-button question comes back. Copy mode itself stays on.
	 *
	 * @return void
	 */
	public static function reset_decision(): void {
		$state = self::state();

		unset( $state['decisions'][ self::current_home() ] );
		self::save( $state );
		self::flush();
	}

	/**
	 * Forget this request's cached answer (after a decision; in tests).
	 *
	 * @return void
	 */
	public static function flush(): void {
		self::$why       = null;
		self::$announced = false;
	}

	/**
	 * The stored identity, written on first read when missing.
	 *
	 * @return array{v: int, home: string, set_at: string, decisions: array<string, string>, moved?: array{old: string, new: string, at: string}}
	 */
	public static function state(): array {
		$stored = get_option( self::OPTION, false );

		if ( ! is_array( $stored ) || ! isset( $stored['home'] ) || '' === (string) $stored['home'] ) {
			$stored = array(
				'v'         => 1,
				'home'      => self::current_home(),
				'set_at'    => gmdate( 'Y-m-d H:i:s' ),
				'decisions' => is_array( $stored ) && is_array( $stored['decisions'] ?? null ) ? $stored['decisions'] : array(),
			);
			if ( '' !== $stored['home'] ) {
				self::save( $stored );
			}
		}

		$stored['decisions'] = is_array( $stored['decisions'] ?? null ) ? $stored['decisions'] : array();

		return $stored;
	}

	/**
	 * @param array<string, mixed> $state The identity to store.
	 * @return void
	 */
	private static function save( array $state ): void {
		// Autoloaded: the cron gate reads it on every request.
		update_option( self::OPTION, $state, true );
	}

	/**
	 * The rule in §3.1. Returns a WHY_* reason, or `''` for live.
	 *
	 * @return string
	 */
	private static function evaluate(): string {
		if ( self::forced() ) {
			return true === (bool) constant( self::LIVE_CONSTANT ) ? '' : self::WHY_CONSTANT;
		}

		$state   = self::state();
		$current = self::current_home();
		if ( '' === $current ) {
			return '';
		}

		if ( self::DECISION_LIVE === ( $state['decisions'][ $current ] ?? '' ) ) {
			return '';
		}

		if ( $current !== (string) $state['home'] ) {
			return self::WHY_URL;
		}

		$environment = function_exists( 'wp_get_environment_type' ) ? (string) wp_get_environment_type() : 'production';

		return in_array( $environment, self::COPY_ENVIRONMENTS, true ) ? self::WHY_ENVIRONMENT : '';
	}

	/**
	 * Fire the event and send the one email, the first time copy mode is seen.
	 *
	 * @param string $why A WHY_* reason.
	 * @return void
	 */
	private static function announce( string $why ): void {
		if ( self::$announced ) {
			return;
		}

		// wp_mail() is pluggable: before WordPress has loaded it (a caller on
		// plugins_loaded) leave the guard untouched so a later call sends.
		if ( ! function_exists( 'wp_mail' ) ) {
			return;
		}
		self::$announced = true;

		// add_option() is an INSERT on a unique key: exactly one request wins.
		if ( false !== get_option( self::NOTIFIED_OPTION, false ) ) {
			return;
		}
		if ( ! add_option( self::NOTIFIED_OPTION, gmdate( 'Y-m-d H:i:s' ), '', false ) ) {
			return;
		}

		$canonical = self::canonical_home();
		$current   = self::current_home();

		/**
		 * This site just entered copy mode: automatic jobs are paused until a
		 * person says it is live (site identity §3).
		 *
		 * @since 0.81.0
		 *
		 * @param string $canonical The address the site was confirmed at.
		 * @param string $current   The address it is at now.
		 * @param string $why       `url`, `environment` or `constant`.
		 */
		do_action( self::EVENT_COPY_DETECTED, $canonical, $current, $why );

		self::send_email( $canonical, $current, $why );
	}

	/**
	 * The one email to the site admin: the safety net for a false positive on
	 * a real live site (§7). Sent through wp_mail() directly; nothing pauses it.
	 *
	 * @param string $canonical The confirmed address.
	 * @param string $current   The current address.
	 * @param string $why       A WHY_* reason.
	 * @return void
	 */
	private static function send_email( string $canonical, string $current, string $why ): void {
		$to = (string) get_option( 'admin_email', '' );
		if ( '' === $to ) {
			return;
		}

		$site = function_exists( 'wp_specialchars_decode' )
			? wp_specialchars_decode( (string) get_option( 'blogname', '' ), ENT_QUOTES )
			: (string) get_option( 'blogname', '' );

		$subject = sprintf(
			/* translators: %s: the site's name. */
			__( '[%s] Gather Grove paused automatic jobs on this site', 'gather-grove-core' ),
			$site
		);

		$lines   = array();
		$lines[] = sprintf(
			/* translators: %s: the site's current address. */
			__( 'Gather Grove paused automatic jobs on %s.', 'gather-grove-core' ),
			$current
		);
		$lines[] = Notices::reason_sentence( $canonical, $current, $why );
		$lines[] = __( 'Until you say which this is, scheduled emails, reminders, renewals, late fees and syncs are on hold. Anything you do by hand still works.', 'gather-grove-core' );
		$lines[] = '';
		if ( self::WHY_CONSTANT !== $why ) {
			$lines[] = __( 'If this is your live site, sign in and click "This is the live site now" on any admin screen:', 'gather-grove-core' );
			$lines[] = function_exists( 'admin_url' ) ? admin_url() : $current;
			$lines[] = '';
			$lines[] = __( 'If it is a copy (staging, a test site, the old host), click "This is a copy, keep it paused". Nothing else is needed.', 'gather-grove-core' );
		}

		wp_mail( $to, $subject, implode( "\n", $lines ) );
	}
}
