<?php
/**
 * The gather-grove-core shared Logger — the canonical leveled stderr facade.
 *
 * One implementation for the ecosystem's `error_log()`-based logging: four
 * levels (debug/info/warning/error), a per-plugin channel label, a gating
 * policy, and an optional pluggable sink seam. Booking, Forms, and Migrate keep
 * thin per-plugin Logger classes that delegate here (call sites unchanged).
 *
 * This is the leveled MESSAGE log only. Domain RECORD stores — Notion Sync's
 * sync-activity log, Companion's security AuditLog — are NOT logging in this
 * sense (their own schemas, admin UIs, retention) and stay in their plugins.
 *
 * Keep it dependency-free and PII-free: never pass personal data (form values,
 * emails, addresses) in `$message`/`$context` — see ecosystem-conventions.md §6.
 * As a safety net, values under secret-looking keys (key/secret/token/nonce/
 * password/authorization/credential/bearer) are masked before anything is
 * written or fanned out to a sink; do not rely on it in place of the rule.
 *
 * @package GatherGrove\Core\Support
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Leveled `error_log()` facade with a channel label and optional extra sinks.
 *
 * Gating policy: `error` + `warning` are always emitted (a failure should reach
 * the production log); `info` + `debug` emit only when `WP_DEBUG` is on. Any
 * registered sink receives exactly what would be logged (same gate), so a
 * consumer can fan logs out to a DB/Sentry/etc. without re-implementing the
 * policy.
 */
final class Logger {

	/**
	 * The default channel label (the bracketed prefix on each line). Booking's
	 * historical `[Gather Grove]` prefix, kept as the suite-wide default.
	 */
	public const DEFAULT_CHANNEL = 'Gather Grove';

	/**
	 * Context keys whose VALUE is masked before a record is written or fanned
	 * out to a sink. The "no PII/secrets in context" convention is the primary
	 * defence; this is the belt-and-braces net for when a caller slips a Stripe
	 * key, webhook secret, bearer token, nonce or password into `$context`
	 * anyway — WP_DEBUG's `debug.log` is world-readable on many hosts, so an
	 * un-redacted secret there is a real exposure. Substring, case-insensitive:
	 * `key` deliberately matches broadly (over-redacting a benign log value is
	 * harmless; leaking a secret is not).
	 */
	private const REDACT_KEY_PATTERN = '/(pass(word|wd)?|secret|token|nonce|authorization|credential|bearer|key)/i';

	/**
	 * The masking placeholder written in place of a redacted value.
	 */
	private const REDACTED = '[redacted]';

	/**
	 * Hard cap on the encoded-context tail of one log line, in bytes. A caller
	 * dumping a multi-megabyte payload should not fill the log (or the fan-out);
	 * the tail is truncated with a marker past this length.
	 */
	private const MAX_CONTEXT_BYTES = 4096;

	/**
	 * Levels emitted regardless of `WP_DEBUG`.
	 *
	 * @var string[]
	 */
	private const ALWAYS_LEVELS = array( 'error', 'warning' );

	/**
	 * Extra sinks: each is `callable( string $level, string $message, array $context ): void`.
	 *
	 * @var array<int, callable>
	 */
	private static $sinks = array();

	/**
	 * Log an error. Always emitted.
	 *
	 * @param string               $message Human-readable, PII-free message.
	 * @param array<string, mixed> $context Structured context (no PII).
	 * @param string               $channel Channel label (the bracketed prefix).
	 * @return void
	 */
	public static function error( string $message, array $context = array(), string $channel = self::DEFAULT_CHANNEL ): void {
		self::dispatch( 'error', $message, $context, $channel );
	}

	/**
	 * Log a warning. Always emitted.
	 *
	 * @param string               $message Human-readable, PII-free message.
	 * @param array<string, mixed> $context Structured context (no PII).
	 * @param string               $channel Channel label (the bracketed prefix).
	 * @return void
	 */
	public static function warning( string $message, array $context = array(), string $channel = self::DEFAULT_CHANNEL ): void {
		self::dispatch( 'warning', $message, $context, $channel );
	}

	/**
	 * Log an informational message. Emitted only when `WP_DEBUG` is on.
	 *
	 * @param string               $message Human-readable, PII-free message.
	 * @param array<string, mixed> $context Structured context (no PII).
	 * @param string               $channel Channel label (the bracketed prefix).
	 * @return void
	 */
	public static function info( string $message, array $context = array(), string $channel = self::DEFAULT_CHANNEL ): void {
		self::dispatch( 'info', $message, $context, $channel );
	}

	/**
	 * Log a debug message. Emitted only when `WP_DEBUG` is on.
	 *
	 * @param string               $message Human-readable, PII-free message.
	 * @param array<string, mixed> $context Structured context (no PII).
	 * @param string               $channel Channel label (the bracketed prefix).
	 * @return void
	 */
	public static function debug( string $message, array $context = array(), string $channel = self::DEFAULT_CHANNEL ): void {
		self::dispatch( 'debug', $message, $context, $channel );
	}

	/**
	 * Register an additional sink. Receives every emitted record (after the
	 * gating policy), as `( string $level, string $message, array $context )`.
	 *
	 * @param callable $sink The sink callable.
	 * @return void
	 */
	public static function add_sink( callable $sink ): void {
		self::$sinks[] = $sink;
	}

	/**
	 * Drop all registered sinks (chiefly for test isolation).
	 *
	 * @return void
	 */
	public static function reset_sinks(): void {
		self::$sinks = array();
	}

	/**
	 * Whether a level emits under the current gate (`error`/`warning` always;
	 * `info`/`debug` only when `WP_DEBUG`).
	 *
	 * @param string $level The log level.
	 * @return bool
	 */
	public static function should_emit( string $level ): bool {
		if ( in_array( $level, self::ALWAYS_LEVELS, true ) ) {
			return true;
		}
		return defined( 'WP_DEBUG' ) && WP_DEBUG;
	}

	/**
	 * Format one log line: `[<channel>][<LEVEL>] <message>{ <json context>}`.
	 *
	 * @param string               $level   The log level.
	 * @param string               $message The message.
	 * @param array<string, mixed> $context Structured context.
	 * @param string               $channel Channel label.
	 * @return string
	 */
	public static function format( string $level, string $message, array $context, string $channel ): string {
		$line = sprintf( '[%s][%s] %s', $channel, strtoupper( $level ), $message );
		if ( array() !== $context ) {
			$encoded = wp_json_encode( $context );
			if ( false !== $encoded ) {
				if ( strlen( $encoded ) > self::MAX_CONTEXT_BYTES ) {
					$encoded = substr( $encoded, 0, self::MAX_CONTEXT_BYTES ) . '…(truncated)';
				}
				$line .= ' ' . $encoded;
			}
		}
		return $line;
	}

	/**
	 * Mask secret-looking values in a context array, recursively. A key is
	 * masked when it matches {@see self::REDACT_KEY_PATTERN}; nested arrays are
	 * walked so `array( 'request' => array( 'api_key' => '…' ) )` is covered.
	 * The structure and non-secret values are preserved for debugging.
	 *
	 * @param array<string, mixed> $context Structured context.
	 * @return array<string, mixed> The same shape with secret values masked.
	 */
	public static function redact( array $context ): array {
		$clean = array();
		foreach ( $context as $key => $value ) {
			if ( is_string( $key ) && 1 === preg_match( self::REDACT_KEY_PATTERN, $key ) ) {
				$clean[ $key ] = self::REDACTED;
				continue;
			}
			$clean[ $key ] = is_array( $value ) ? self::redact( $value ) : $value;
		}
		return $clean;
	}

	/**
	 * Apply the gate, then write to the PHP error log and fan out to any sinks.
	 *
	 * @param string               $level   The log level.
	 * @param string               $message The message.
	 * @param array<string, mixed> $context Structured context.
	 * @param string               $channel Channel label.
	 * @return void
	 */
	private static function dispatch( string $level, string $message, array $context, string $channel ): void {
		if ( ! self::should_emit( $level ) ) {
			return;
		}

		// Mask once, then use the safe copy for BOTH the error_log line and
		// every sink — a Sentry/DB sink must not receive a secret either.
		$context = self::redact( $context );

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log( self::format( $level, $message, $context, $channel ) );

		foreach ( self::$sinks as $sink ) {
			$sink( $level, $message, $context );
		}
	}
}
