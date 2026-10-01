<?php
/**
 * Injectable wall clock.
 *
 * @package GatherGrove\Courses\Support
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Support;

/**
 * A one-method indirection over "now", so time-dependent logic (the drip release
 * math in {@see \GatherGrove\Courses\Gating\LessonGate}) can be exercised with a
 * fixed clock. This is what makes the admin **drip preview** ("what does an
 * enrollee on March 1 see?") the *same code path* as production with a simulated
 * `now`, never a second implementation (ADR 0009 §2).
 *
 * Default construction is the real clock; pass a fixed UNIX timestamp to freeze
 * it (preview + tests).
 */
final class Clock {

	public function __construct( private readonly ?int $fixed = null ) {}

	/**
	 * Current UNIX timestamp (UTC), or the frozen value.
	 */
	public function timestamp(): int {
		return $this->fixed ?? time();
	}

	/**
	 * Current time as a UTC `Y-m-d H:i:s` string — the storage format used across
	 * the plugin's DATETIME columns.
	 */
	public function now(): string {
		return gmdate( 'Y-m-d H:i:s', $this->timestamp() );
	}
}
