<?php
/**
 * Lesson availability value object.
 *
 * @package GatherGrove\Courses\Gating
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Gating;

/**
 * The result of {@see LessonGate::evaluate()} — whether a lesson is unlocked
 * *right now* for a Member, and if not, why and (where known) when it will be
 * (ADR 0009 §2).
 *
 * `reason` is `'drip'` (not yet released), `'prereq'` (an earlier module is
 * incomplete) or `'unpublished'` (the lesson's module is drafted, so it is not
 * open to members at all), or null when unlocked. `unlocks_at` is a UTC `Y-m-d H:i:s` string
 * the Cohort Countdown / nav can render — but it is **null for
 * `attendance_relative` drip**, where there is no fixed date ("after you attend
 * week N"), and null for prereq locks.
 *
 * Immutable: the gate computes it once per lesson and readers only read it.
 */
final class Availability {

	public function __construct(
		public readonly bool $unlocked,
		public readonly ?string $reason = null,
		public readonly ?string $unlocks_at = null
	) {}

	/**
	 * An unlocked lesson.
	 */
	public static function unlocked(): self {
		return new self( true, null, null );
	}

	/**
	 * A locked lesson. `$reason` is `'drip'`, `'prereq'` or `'unpublished'`; `$unlocks_at` is the
	 * release datetime when one is known (calendar / enrollment_relative drip),
	 * else null (attendance_relative drip, prereq locks).
	 */
	public static function locked( string $reason, ?string $unlocks_at = null ): self {
		return new self( false, $reason, $unlocks_at );
	}
}
