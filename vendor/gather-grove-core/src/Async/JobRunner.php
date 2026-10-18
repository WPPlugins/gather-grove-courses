<?php
/**
 * JobRunner — the canonical async/background-job facade for the Gather Grove
 * ecosystem, with an opt-in retry + dead-letter layer.
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Async;

use GatherGrove\Core\Site\CronGate;
use GatherGrove\Core\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * A thin facade over the bundled Action Scheduler (`as_*` functions) plus a
 * retry-aware dispatch wrapper.
 *
 * Two layers:
 *
 *  1. The FACADE — {@see enqueue()} / {@see schedule()} / {@see recurring()} /
 *     {@see cancel()} / {@see is_scheduled()} — straight pass-throughs to Action
 *     Scheduler. Use these anywhere you'd reach for `as_*` directly; they give
 *     every GG plugin one uniform call site and degrade to a no-op if AS somehow
 *     isn't present (core bundles it, so at runtime it is).
 *
 *  2. The RETRY layer — {@see register()}. Register a handler with a retry
 *     policy and JobRunner wraps it: a thrown handler is re-enqueued with
 *     exponential backoff up to `max_attempts`, then parked in
 *     {@see DeadLetterLog}. This is ADR 0001's Async payload value (longevity
 *     gap #3) — Action Scheduler does NOT retry failed actions on its own.
 *
 * Retry bookkeeping rides in an envelope arg ({@see ENVELOPE_FLAG}), so a
 * registered handler still receives exactly the arguments the caller passed to
 * {@see enqueue()} / {@see schedule()} — the attempt counter stays invisible to
 * consumer code.
 */
final class JobRunner {

	/**
	 * Marker key identifying a JobRunner retry envelope (vs. a raw AS arg).
	 */
	private const ENVELOPE_FLAG = '__gg_job';

	/**
	 * Default attempt ceiling for {@see register()} when `max_attempts` is unset.
	 */
	public const DEFAULT_MAX_ATTEMPTS = 5;

	/**
	 * Default backoff schedule in seconds: 1m → 5m → 30m → 2h → 12h. The element
	 * at index N is the wait after the Nth (0-based) attempt fails. Mirrors
	 * notion-sync's hand-rolled RetryQueue so its convergence is behaviour-for-
	 * behaviour.
	 *
	 * @var int[]
	 */
	public const DEFAULT_BACKOFF = array( 60, 300, 1800, 7200, 43200 );

	/**
	 * Registered retry policies, keyed by hook.
	 *
	 * @var array<string, array{handler: callable, max_attempts: int, backoff: int[], group: string, dlq: bool}>
	 */
	private static $registry = array();

	// ---------------------------------------------------------------------
	// Facade — straight Action Scheduler pass-throughs.
	// ---------------------------------------------------------------------

	/**
	 * Run `$hook` as soon as possible, asynchronously.
	 *
	 * @param string                   $hook  The action hook to fire.
	 * @param array<int|string, mixed> $args  Handler arguments.
	 * @param string                   $group Optional Action Scheduler group.
	 * @return void
	 */
	public static function enqueue( string $hook, array $args = array(), string $group = '' ): void {
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}
		as_enqueue_async_action( $hook, self::dispatch_args( $hook, $args ), $group );
	}

	/**
	 * Run `$hook` once at a specific time.
	 *
	 * @param int                      $timestamp Unix timestamp to run at.
	 * @param string                   $hook      The action hook to fire.
	 * @param array<int|string, mixed> $args      Handler arguments.
	 * @param string                   $group     Optional Action Scheduler group.
	 * @return void
	 */
	public static function schedule( int $timestamp, string $hook, array $args = array(), string $group = '' ): void {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}
		as_schedule_single_action( $timestamp, $hook, self::dispatch_args( $hook, $args ), $group );
	}

	/**
	 * Schedule `$hook` to run every `$interval` seconds.
	 *
	 * Retry wrapping does NOT apply to recurring actions (each run is independent
	 * and the schedule itself re-fires), so args pass straight through even for a
	 * registered hook.
	 *
	 * @param int                      $interval Seconds between runs.
	 * @param string                   $hook     The action hook to fire.
	 * @param array<int|string, mixed> $args     Handler arguments.
	 * @param string                   $group    Optional Action Scheduler group.
	 * @param int|null                 $first    First-run timestamp (default now + interval).
	 * @return void
	 */
	public static function recurring( int $interval, string $hook, array $args = array(), string $group = '', ?int $first = null ): void {
		if ( ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}
		$start = null !== $first ? $first : time() + $interval;
		as_schedule_recurring_action( $start, $interval, $hook, $args, $group );
	}

	/**
	 * Cancel all scheduled instances of `$hook`.
	 *
	 * @param string                   $hook  The action hook.
	 * @param array<int|string, mixed> $args  Match these args (empty = any).
	 * @param string                   $group Optional Action Scheduler group.
	 * @return void
	 */
	public static function cancel( string $hook, array $args = array(), string $group = '' ): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( $hook, self::match_args( $hook, $args ), $group );
		}
	}

	/**
	 * Whether `$hook` has a pending scheduled action.
	 *
	 * @param string                   $hook  The action hook.
	 * @param array<int|string, mixed> $args  Match these args (empty = any).
	 * @param string                   $group Optional Action Scheduler group.
	 * @return bool
	 */
	public static function is_scheduled( string $hook, array $args = array(), string $group = '' ): bool {
		if ( ! function_exists( 'as_next_scheduled_action' ) ) {
			return false;
		}
		return false !== as_next_scheduled_action( $hook, self::match_args( $hook, $args ), $group );
	}

	/**
	 * Converge `$hook` on EXACTLY ONE pending recurring instance.
	 *
	 * The obvious idiom — `if ( ! is_scheduled() ) { recurring(); }` — leaks
	 * duplicate schedules, and the leak is not a rare race. Action Scheduler
	 * enqueues a recurring action's successor only AFTER the current run
	 * finishes, so for the whole duration of every run the hook has zero
	 * PENDING rows. Any request that evaluates the guard inside that window
	 * (callers hook this on `init`, so that is every request on the site)
	 * sees "not scheduled" and starts a second chain. Both chains then
	 * self-perpetuate forever, and the hook runs at 2x — 3x, 4x on the next
	 * unlucky deploy. Observed in the wild: two Communities hooks silently
	 * doubled weeks apart, costing ~640 wasted actions/day.
	 *
	 * So this does two things the naive guard cannot:
	 *
	 *  1. Counts IN-PROGRESS alongside PENDING, closing the window above.
	 *  2. CONVERGES rather than locking — if extras exist (from an older
	 *     build, a restore, a concurrent insert that beat us), it cancels
	 *     all but the oldest. Callers run this on `init`, so a duplicate
	 *     born from any cause is reaped on the very next request. That is
	 *     cheaper and far more robust than trying to hold a cross-process
	 *     lock around a check-then-act.
	 *
	 * The common case — exactly one pending, nothing running — costs a
	 * single indexed query and returns immediately.
	 *
	 * @param int                      $interval Seconds between runs.
	 * @param string                   $hook     The action hook to fire.
	 * @param array<int|string, mixed> $args     Handler arguments.
	 * @param string                   $group    Optional Action Scheduler group.
	 * @param int|null                 $first    First-run timestamp (default now + interval).
	 * @return int Number of duplicate instances cancelled (0 in the happy path).
	 */
	public static function ensure_recurring( int $interval, string $hook, array $args = array(), string $group = '', ?int $first = null ): int {
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! class_exists( '\ActionScheduler_Store' ) ) {
			return 0;
		}

		$pending = self::scheduled_ids( $hook, $args, $group, \ActionScheduler_Store::STATUS_PENDING );

		// Nothing pending AND nothing mid-run — the schedule is genuinely
		// lost (first boot, or an admin cancelled it). Lay a fresh chain.
		if ( ! $pending ) {
			if ( ! self::scheduled_ids( $hook, $args, $group, \ActionScheduler_Store::STATUS_RUNNING ) ) {
				self::recurring( $interval, $hook, $args, $group, $first );
			}
			return 0;
		}

		$store = \ActionScheduler::store();

		// One chain, but is it running at the interval the caller is asking
		// for? A recurring action carries the interval it was CREATED with, so
		// a release that changes a cadence would otherwise never take effect on
		// an existing site — the schedule already exists, the guard returns
		// here, and the old interval outlives the code that set it. Re-lay it.
		if ( 1 === count( $pending ) ) {
			$current = self::recurrence_of( $store, (int) $pending[0] );

			// Unreadable (null) means leave it alone — re-laying a schedule we
			// could not measure would churn it on every single request.
			if ( null === $current || $interval === $current ) {
				return 0;
			}

			try {
				$store->cancel_action( (int) $pending[0] );
			} catch ( \Exception $e ) {
				return 0; // Someone else is mid-change; next request settles it.
			}

			self::recurring( $interval, $hook, $args, $group, $first );
			return 0;
		}

		// Keep the oldest chain (lowest id) — it is the one whose cadence the
		// site has actually been running on — and cancel the newcomers. The
		// interval check above corrects the survivor on the next call.
		array_shift( $pending );

		$cancelled = 0;
		foreach ( $pending as $id ) {
			try {
				$store->cancel_action( (int) $id );
				++$cancelled;
			} catch ( \Exception $e ) {
				// A concurrent request may have cancelled or claimed it first;
				// convergence is the goal, so a lost race is not an error.
				continue;
			}
		}

		return $cancelled;
	}

	/**
	 * The recurrence interval, in seconds, of a scheduled action.
	 *
	 * Returns null when it cannot be read as a plain interval — the action is
	 * gone, the store cannot fetch it, or the schedule is cron-based (whose
	 * recurrence is an expression string, not seconds). A null result means
	 * "do not touch it": re-laying a schedule we could not measure would churn
	 * it on every request.
	 *
	 * @param object $store     An ActionScheduler store.
	 * @param int    $action_id The action to inspect.
	 * @return int|null Seconds, or null when not a readable interval.
	 */
	private static function recurrence_of( object $store, int $action_id ): ?int {
		try {
			$action = $store->fetch_action( $action_id );
		} catch ( \Exception $e ) {
			return null;
		}

		if ( ! is_object( $action ) || ! method_exists( $action, 'get_schedule' ) ) {
			return null;
		}

		$schedule = $action->get_schedule();
		if ( ! is_object( $schedule ) || ! method_exists( $schedule, 'get_recurrence' ) ) {
			return null;
		}

		$recurrence = $schedule->get_recurrence();

		// Cron schedules answer with an expression; only interval schedules
		// give back something numeric.
		return is_numeric( $recurrence ) ? (int) $recurrence : null;
	}

	/**
	 * Scheduled action ids for `$hook` in one status, oldest first.
	 *
	 * @param string                   $hook   The action hook.
	 * @param array<int|string, mixed> $args   Handler arguments to match.
	 * @param string                   $group  Optional Action Scheduler group.
	 * @param string                   $status An `ActionScheduler_Store::STATUS_*` value.
	 * @return int[]
	 */
	private static function scheduled_ids( string $hook, array $args, string $group, string $status ): array {
		$query = array(
			'hook'     => $hook,
			'args'     => $args,
			'status'   => $status,
			'per_page' => -1,
			'orderby'  => 'action_id',
			'order'    => 'ASC',
		);
		if ( '' !== $group ) {
			$query['group'] = $group;
		}

		$ids = as_get_scheduled_actions( $query, 'ids' );

		return is_array( $ids ) ? array_map( 'intval', $ids ) : array();
	}

	// ---------------------------------------------------------------------
	// Retry layer.
	// ---------------------------------------------------------------------

	/**
	 * Register a retry-aware handler for `$hook`.
	 *
	 * The handler is invoked with exactly the arguments passed to
	 * {@see enqueue()} / {@see schedule()}. If it throws, the job is re-enqueued
	 * with backoff up to `max_attempts`; on final failure it is dead-lettered
	 * (see {@see DeadLetterLog}).
	 *
	 * @param string               $hook    The action hook.
	 * @param callable             $handler Receives the caller's args; throw to signal failure.
	 * @param array<string, mixed> $opts Policy keys: `max_attempts` (int),
	 *                                    `backoff` (int[] seconds), `group`
	 *                                    (string), `dlq` (bool, default true).
	 * @return void
	 */
	public static function register( string $hook, callable $handler, array $opts = array() ): void {
		self::$registry[ $hook ] = array(
			'handler'      => $handler,
			'max_attempts' => max( 1, (int) ( $opts['max_attempts'] ?? self::DEFAULT_MAX_ATTEMPTS ) ),
			'backoff'      => self::normalize_backoff( $opts['backoff'] ?? self::DEFAULT_BACKOFF ),
			'group'        => (string) ( $opts['group'] ?? '' ),
			'dlq'          => (bool) ( $opts['dlq'] ?? true ),
		);

		if ( function_exists( 'add_action' ) ) {
			// Every arg, not just the first: enqueue()/schedule() send ONE
			// envelope, but recurring()/ensure_recurring() pass the caller's
			// args raw, and a two-arg recurring handler must still get both.
			add_action(
				$hook,
				static function () use ( $hook ) {
					$received = func_get_args();
					$first    = $received[0] ?? null;

					if ( self::hold( $hook, $first ) ) {
						return;
					}

					if ( is_array( $first ) && ! empty( $first[ self::ENVELOPE_FLAG ] ) ) {
						self::dispatch( $hook, $first );
						return;
					}

					self::dispatch( $hook, $received );
				},
				10,
				PHP_INT_MAX
			);
		}
	}

	/**
	 * Whether `$hook` has a handler registered through {@see register()}.
	 *
	 * @param string $hook The action hook.
	 * @return bool
	 */
	public static function is_registered( string $hook ): bool {
		return isset( self::$registry[ $hook ] );
	}

	/**
	 * Copy mode (site identity §3.3, core 0.81.0): on a suspected copy a
	 * registered handler does not run. A single (enveloped) job is
	 * re-scheduled one hour out with its attempt counter intact; a recurring
	 * job is simply skipped, because its own schedule brings it back.
	 *
	 * Normally {@see CronGate::hold_action()} has already held the action
	 * before Action Scheduler fires the hook; this is the same rule for a
	 * handler reached any other way.
	 *
	 * @param string $hook  The action hook.
	 * @param mixed  $first The first argument the hook fired with.
	 * @return bool True when the handler must not run.
	 */
	private static function hold( string $hook, $first ): bool {
		if ( ! CronGate::holds( $hook, true ) ) {
			return false;
		}

		if ( is_array( $first ) && ! empty( $first[ self::ENVELOPE_FLAG ] ) && function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action(
				time() + CronGate::HOLD_DELAY,
				$hook,
				array( $first ),
				(string) ( self::$registry[ $hook ]['group'] ?? '' )
			);
		}

		return true;
	}

	/**
	 * Run a registered handler, applying the retry/dead-letter policy. Called by
	 * the wrapper {@see register()} attaches to the hook.
	 *
	 * @param string               $hook     The action hook.
	 * @param array<string, mixed> $envelope The retry envelope, or — when it
	 *                                       carries no ENVELOPE_FLAG — the raw
	 *                                       list of args the action fired with.
	 * @return void
	 */
	private static function dispatch( string $hook, array $envelope ): void {
		$policy = self::$registry[ $hook ] ?? null;
		if ( null === $policy ) {
			return;
		}

		$is_envelope = ! empty( $envelope[ self::ENVELOPE_FLAG ] );
		$args        = $is_envelope ? (array) ( $envelope['args'] ?? array() ) : $envelope;
		$attempt     = $is_envelope ? (int) ( $envelope['attempt'] ?? 0 ) : 0;

		try {
			( $policy['handler'] )( ...array_values( $args ) );
		} catch ( \Throwable $e ) {
			self::handle_failure( $hook, $policy, $args, $attempt, $e );
		}
	}

	/**
	 * Decide a failed attempt's fate: re-enqueue with backoff, or dead-letter.
	 *
	 * @param string                   $hook    The action hook.
	 * @param array<string, mixed>     $policy  Normalised policy (see register()).
	 * @param array<int|string, mixed> $args    The handler args (unwrapped).
	 * @param int                      $attempt The 0-based attempt that just failed.
	 * @param \Throwable               $error   The failure.
	 * @return void
	 */
	private static function handle_failure( string $hook, array $policy, array $args, int $attempt, \Throwable $error ): void {
		$next = $attempt + 1;

		if ( $next >= $policy['max_attempts'] ) {
			if ( $policy['dlq'] ) {
				DeadLetterLog::record( $hook, $policy['group'], $args, $next, $error->getMessage() );
			}
			Logger::warning(
				'JobRunner: job dead-lettered after exhausting retries',
				array(
					'hook'     => $hook,
					'attempts' => $next,
					'error'    => $error->getMessage(),
				)
			);
			return;
		}

		$delay = self::backoff_delay( $policy['backoff'], $attempt );

		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action(
				time() + $delay,
				$hook,
				array( self::envelope( $args, $next ) ),
				$policy['group']
			);
		}
	}

	/**
	 * The backoff wait (seconds) after a given 0-based attempt fails. The last
	 * schedule entry is reused once attempts run past its length.
	 *
	 * @param int[] $backoff Backoff schedule.
	 * @param int   $attempt The 0-based attempt that just failed.
	 * @return int
	 */
	public static function backoff_delay( array $backoff, int $attempt ): int {
		if ( array() === $backoff ) {
			$backoff = self::DEFAULT_BACKOFF;
		}
		$index = max( 0, $attempt );
		$last  = count( $backoff ) - 1;
		if ( $index > $last ) {
			$index = $last;
		}
		return max( 0, (int) $backoff[ $index ] );
	}

	// ---------------------------------------------------------------------
	// Internals.
	// ---------------------------------------------------------------------

	/**
	 * The AS args list for a hook: a retry envelope when the hook is registered,
	 * the raw args otherwise (so the facade stays a clean pass-through for code
	 * that just wants Action Scheduler).
	 *
	 * @param string                   $hook The action hook.
	 * @param array<int|string, mixed> $args Caller args.
	 * @return array<int, mixed>
	 */
	private static function dispatch_args( string $hook, array $args ): array {
		if ( isset( self::$registry[ $hook ] ) ) {
			return array( self::envelope( $args, 0 ) );
		}
		return $args;
	}

	/**
	 * The AS args to MATCH on for cancel()/is_scheduled().
	 *
	 * Two things the raw pass-through got wrong: a registered hook's rows hold
	 * the retry envelope, not the caller's args, so a raw-args match never
	 * found anything; and `array()` was passed literally, which Action
	 * Scheduler reads as "rows whose args are exactly `[]`" rather than "any
	 * args". Null is AS's spelling of "any".
	 *
	 * ⚠ A registered hook's envelope carries `attempt`, so an args-scoped
	 * match finds the first attempt (the row enqueue()/schedule() wrote); a
	 * retry mid-flight carries a higher attempt and is not matched.
	 *
	 * @param string                   $hook The action hook.
	 * @param array<int|string, mixed> $args Caller args (empty = any).
	 * @return array<int, mixed>|null
	 */
	private static function match_args( string $hook, array $args ): ?array {
		if ( array() === $args ) {
			return null;
		}
		return self::dispatch_args( $hook, $args );
	}

	/**
	 * Build a retry envelope carrying the caller args and the attempt counter.
	 *
	 * @param array<int|string, mixed> $args    Caller args.
	 * @param int                      $attempt The attempt this envelope represents.
	 * @return array<string, mixed>
	 */
	private static function envelope( array $args, int $attempt ): array {
		return array(
			self::ENVELOPE_FLAG => true,
			'args'              => array_values( $args ),
			'attempt'           => $attempt,
		);
	}

	/**
	 * Coerce a backoff option to a list of non-negative ints, falling back to
	 * {@see DEFAULT_BACKOFF} when empty/invalid.
	 *
	 * @param mixed $backoff Raw `backoff` option.
	 * @return int[]
	 */
	private static function normalize_backoff( $backoff ): array {
		if ( ! is_array( $backoff ) || array() === $backoff ) {
			return self::DEFAULT_BACKOFF;
		}

		$out = array();
		foreach ( $backoff as $seconds ) {
			$out[] = max( 0, (int) $seconds );
		}
		return $out;
	}
}
