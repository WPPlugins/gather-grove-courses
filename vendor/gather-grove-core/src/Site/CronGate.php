<?php
/**
 * The cron gate: on a suspected copy, suite jobs do not run.
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Site;

use GatherGrove\Core\Async\JobRunner;
use GatherGrove\Core\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Holds every automatic suite job while {@see Identity::is_copy()} is true
 * (docs/site-identity-spec-draft.md §3.3). One gate in core, so no plugin has
 * to change and a new plugin is covered by its hook names alone.
 *
 * ## WP-Cron
 *
 * `pre_get_ready_cron_jobs` short-circuits {@see wp_get_ready_cron_jobs()},
 * which `wp-cron.php`, alternate cron, `spawn_cron()` and
 * `wp cron event run --due-now` all read. In copy mode the gate returns the
 * due list WITHOUT suite hooks. Dropped events stay in the cron array, so they
 * run on the first tick after the site is confirmed live (a missed recurring
 * event runs once, it does not replay every interval). `wp cron event run
 * <hook>` names a hook by hand and is not gated: a person did it.
 *
 * ## Action Scheduler
 *
 * `action_scheduler_before_execute` runs before Action Scheduler checks the
 * action is still pending. In copy mode the gate stores a replacement (a
 * single action one hour out; a recurring action's next instance) and cancels
 * the claimed one, so Action Scheduler skips it as "execution ignored". It is
 * NOT a failure: throwing here (as the draft spec proposed) is recorded as a
 * failure, never retried, and for a recurring action ends the schedule,
 * because Action Scheduler only schedules the next instance after it fetched
 * the action, which a throw from this hook pre-empts.
 *
 * This covers every Action Scheduler user, including direct
 * `as_schedule_single_action()` callers (Booking's `gather_grove_send_mail`
 * and `gather_grove_booking_stripe_customer_sync`, both suite-prefixed).
 * {@see JobRunner} also checks {@see holds()} inside the handlers it wraps.
 *
 * ## Which hooks
 *
 * A suite hook starts with `gather_grove` or `gg_`, or is listed by
 * {@see FILTER_PAUSED} (older hook names). {@see FILTER_ALWAYS_RUN} lists
 * exceptions (housekeeping a copy still needs). Core schedules no housekeeping
 * of its own today, so that list starts empty.
 *
 * @since 0.81.0
 */
final class CronGate {

	public const FILTER_PAUSED     = 'gather_grove/site/paused_hooks';
	public const FILTER_ALWAYS_RUN = 'gather_grove/site/always_run_hooks';

	/** How far a held Action Scheduler single action is pushed out. */
	public const HOLD_DELAY = 3600;

	/** Hook prefixes that make a hook a suite hook. */
	public const PREFIXES = array( 'gather_grove', 'gg_' );

	/**
	 * Late, so a filter that already answered is filtered rather than replaced.
	 */
	public const PRIORITY = 999;

	private function __construct() {}

	/**
	 * Wire the WP-Cron and Action Scheduler gates. Both only filter what is
	 * about to run; nothing happens until WordPress or Action Scheduler asks.
	 *
	 * @return void
	 */
	public static function register_hooks(): void {
		add_filter( 'pre_get_ready_cron_jobs', array( self::class, 'filter_ready' ), self::PRIORITY, 1 );
		add_action( 'action_scheduler_before_execute', array( self::class, 'hold_action' ), 0, 2 );
	}

	/**
	 * Whether `$hook` belongs to the suite (before the always-run exceptions).
	 *
	 * @param string $hook A cron / Action Scheduler hook.
	 * @return bool
	 */
	public static function is_suite_hook( string $hook ): bool {
		return self::matches( $hook, self::list_filter( self::FILTER_PAUSED ) );
	}

	/**
	 * Whether `$hook` must not run right now.
	 *
	 * @param string $hook       A cron / Action Scheduler hook.
	 * @param bool   $registered True when the hook is a JobRunner-registered
	 *                           handler, which is held whatever its name.
	 * @return bool
	 */
	public static function holds( string $hook, bool $registered = false ): bool {
		if ( ! $registered && ! self::is_suite_hook( $hook ) ) {
			return false;
		}
		if ( in_array( $hook, self::list_filter( self::FILTER_ALWAYS_RUN ), true ) ) {
			return false;
		}

		return Identity::is_copy();
	}

	/**
	 * `pre_get_ready_cron_jobs`: the start of a cron run. Checks the keys and
	 * the address, then drops due suite events in copy mode.
	 *
	 * @param mixed $pre Null, or the due list an earlier filter returned.
	 * @return mixed The due list (unchanged out of copy mode).
	 */
	public static function filter_ready( $pre ) {
		if ( self::is_cron_run() ) {
			( new KeyCanary() )->check();
		}

		if ( ! Identity::is_copy() ) {
			return $pre;
		}

		$jobs = is_array( $pre ) ? $pre : self::ready_jobs();

		return self::without_suite_hooks( $jobs );
	}

	/**
	 * The due list with every held hook removed (timestamps left empty go too).
	 *
	 * @param array<int|string, mixed> $jobs `timestamp => hook => key => event`.
	 * @return array<int|string, mixed>
	 */
	public static function without_suite_hooks( array $jobs ): array {
		$always = self::list_filter( self::FILTER_ALWAYS_RUN );
		$paused = self::list_filter( self::FILTER_PAUSED );
		$out    = array();

		foreach ( $jobs as $timestamp => $hooks ) {
			if ( ! is_array( $hooks ) ) {
				continue;
			}
			foreach ( $hooks as $hook => $events ) {
				$hook = (string) $hook;
				if ( in_array( $hook, $always, true ) || ! self::matches( $hook, $paused ) ) {
					$out[ $timestamp ][ $hook ] = $events;
				}
			}
		}

		return $out;
	}

	/**
	 * `action_scheduler_before_execute`: hold a claimed suite action.
	 *
	 * @param int|string $action_id The claimed action.
	 * @param mixed      $context   Runner context (unused).
	 * @return void
	 * @throws \RuntimeException When no replacement could be stored: the action
	 *                           is then recorded as failed (visible) rather
	 *                           than run on a copy or silently dropped.
	 */
	public static function hold_action( $action_id, $context = '' ): void {
		unset( $context );

		if ( ! class_exists( '\ActionScheduler', false ) || ! Identity::is_copy() ) {
			return;
		}

		$store  = \ActionScheduler::store();
		$action = $store->fetch_action( (int) $action_id );
		if ( ! is_object( $action ) || ! method_exists( $action, 'get_hook' ) || $action instanceof \ActionScheduler_NullAction ) {
			return;
		}

		$hook = (string) $action->get_hook();
		if ( ! self::holds( $hook, JobRunner::is_registered( $hook ) ) ) {
			return;
		}

		try {
			self::store_replacement( $action );
		} catch ( \Throwable $e ) {
			Logger::warning(
				'Site copy mode: could not re-schedule a held action.',
				array(
					'hook'  => $hook,
					'error' => $e->getMessage(),
				)
			);
			throw new \RuntimeException( 'Gather Grove copy mode: this action was held and could not be re-scheduled.' );
		}

		$store->cancel_action( (int) $action_id );

		if ( method_exists( '\ActionScheduler', 'logger' ) ) {
			\ActionScheduler::logger()->log(
				(int) $action_id,
				__( 'Held by Gather Grove: this site looks like a copy, so automatic jobs are paused. A replacement was scheduled.', 'gather-grove-core' )
			);
		}
	}

	/**
	 * Store the held action again: its next instance when recurring, the same
	 * action an hour out otherwise.
	 *
	 * @param object $action An `ActionScheduler_Action`.
	 * @return void
	 */
	private static function store_replacement( object $action ): void {
		$schedule = method_exists( $action, 'get_schedule' ) ? $action->get_schedule() : null;

		if ( is_object( $schedule ) && method_exists( $schedule, 'is_recurring' ) && $schedule->is_recurring() ) {
			\ActionScheduler::factory()->repeat( $action );
			return;
		}

		$replacement = new \ActionScheduler_Action(
			(string) $action->get_hook(),
			(array) $action->get_args(),
			new \ActionScheduler_SimpleSchedule( as_get_datetime_object( time() + self::HOLD_DELAY ) ),
			(string) $action->get_group()
		);
		if ( method_exists( $action, 'get_priority' ) ) {
			$replacement->set_priority( (int) $action->get_priority() );
		}

		\ActionScheduler::store()->save_action( $replacement );
	}

	/**
	 * WordPress's own due-list computation ({@see wp_get_ready_cron_jobs()}),
	 * for when the gate is the one answering the short-circuit.
	 *
	 * @return array<int|string, mixed>
	 */
	private static function ready_jobs(): array {
		$crons = function_exists( '_get_cron_array' ) ? _get_cron_array() : array();
		$now   = microtime( true );
		$out   = array();

		foreach ( is_array( $crons ) ? $crons : array() as $timestamp => $hooks ) {
			if ( $timestamp > $now ) {
				break;
			}
			$out[ $timestamp ] = $hooks;
		}

		return $out;
	}

	/**
	 * @param string   $hook   A hook.
	 * @param string[] $paused The FILTER_PAUSED list.
	 * @return bool Whether it is a suite hook.
	 */
	private static function matches( string $hook, array $paused ): bool {
		foreach ( self::PREFIXES as $prefix ) {
			if ( 0 === strpos( $hook, $prefix ) ) {
				return true;
			}
		}

		return in_array( $hook, $paused, true );
	}

	/**
	 * @param string $filter A hook-list filter.
	 * @return string[]
	 */
	private static function list_filter( string $filter ): array {
		$list = apply_filters( $filter, array() );

		return is_array( $list ) ? array_values( array_map( 'strval', $list ) ) : array();
	}

	/**
	 * Whether this request is a cron run (WP-Cron or WP-CLI).
	 *
	 * @return bool
	 */
	private static function is_cron_run(): bool {
		if ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
			return true;
		}

		return defined( 'WP_CLI' ) && WP_CLI;
	}
}
