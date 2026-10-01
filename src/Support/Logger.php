<?php
/**
 * Plugin logger — levelled, gated, PII-aware.
 *
 * @package GatherGrove\Courses\Support
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Support;

use GatherGrove\Core\Support\Logger as CoreLogger;

/**
 * Thin delegator over the shared `GatherGrove\Core\Support\Logger` (core 0.16.0,
 * vendored + loaded via GG_Core_Loader).
 *
 * Courses keeps this instance-shaped class so the DI container binding and the
 * `$this->logger->info( … )` call sites stay stable; the levels, gating, and
 * `error_log()` sink live in core. The `[GG Courses]` channel prefix is
 * preserved.
 *
 * Gating (core's policy): warning + error are always logged; debug + info only
 * under WP_DEBUG.
 *
 * **PII rule:** never pass Member-identifying data, progress payloads, or
 * quiz answers to this logger (ecosystem-conventions.md §6; data-model.md §2.1).
 * The activity history lives in the `gg_activity_log` table (Booking-owned),
 * not in the standard log.
 */
final class Logger {

	/**
	 * Channel label — Courses' `[GG Courses]` log prefix.
	 */
	private const CHANNEL = 'GG Courses';

	/**
	 * Log a debug message. Suppressed unless WP_DEBUG is on.
	 *
	 * @param array<string, mixed> $context Optional structured context. Must not contain PII.
	 */
	public function debug( string $message, array $context = array() ): void {
		CoreLogger::debug( $message, $context, self::CHANNEL );
	}

	/**
	 * Log an informational message. Suppressed unless WP_DEBUG is on.
	 *
	 * @param array<string, mixed> $context Optional structured context. Must not contain PII.
	 */
	public function info( string $message, array $context = array() ): void {
		CoreLogger::info( $message, $context, self::CHANNEL );
	}

	/**
	 * Log a warning. Always written.
	 *
	 * @param array<string, mixed> $context Optional structured context. Must not contain PII.
	 */
	public function warning( string $message, array $context = array() ): void {
		CoreLogger::warning( $message, $context, self::CHANNEL );
	}

	/**
	 * Log an error. Always written.
	 *
	 * @param array<string, mixed> $context Optional structured context. Must not contain PII.
	 */
	public function error( string $message, array $context = array() ): void {
		CoreLogger::error( $message, $context, self::CHANNEL );
	}
}
