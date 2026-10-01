<?php
/**
 * Plugin deactivation lifecycle.
 *
 * @package GatherGrove\Courses
 */

declare(strict_types=1);

namespace GatherGrove\Courses;

/**
 * Runs on plugin deactivation. Never destroys user data — deactivation is the
 * "I'm going to reinstall this" pathway, not the "I want it gone" one.
 *
 * Per courses-spec-draft.md §7.3, deactivating Courses is also the documented
 * LearnDash-migration rollback: GG data is left intact, LearnDash data was
 * never touched, so the site simply reverts to LearnDash.
 *
 * Deactivation responsibilities:
 *   - Clear all scheduled cron events owned by this plugin.
 *   - Flush rewrite rules (the gg_course CPT's rewrite slug is unregistered).
 */
final class Deactivator {

	/**
	 * Cron hook names registered by this plugin.
	 *
	 * Kept hardcoded so deactivation works even if the plugin's autoloader is
	 * partially broken.
	 *
	 * ⚠ There is no longer a `Support\Cron` to mirror. That class shipped with
	 * an empty schedule map at Phase 3 and stayed empty: `register()` and
	 * `unregister()` iterated nothing, `Plugin` built it and called it for no
	 * effect, and its one constant was referenced nowhere but its own
	 * definition — re-typed as a literal below with both docblocks instructing
	 * "keep in sync". Certificates shipped print-only HTML with no PDF worker
	 * (ADR 0011), and the async work Courses does have runs through core's
	 * `JobRunner`, not WP-Cron. The hook name stays HERE because an install
	 * that somehow carries a stale event still deserves to have it cleared.
	 *
	 * @var list<string>
	 */
	private const CRON_HOOKS = array(
		// Certificate PDF generation backstop sweep (courses-spec §8.4).
		'gather_grove_courses_generate_pending_certificates',
	);

	/**
	 * Deactivation entry point.
	 */
	public static function deactivate(): void {
		self::clear_scheduled_events();
		flush_rewrite_rules();
	}

	/**
	 * Unschedule every cron event the plugin owns.
	 */
	private static function clear_scheduled_events(): void {
		foreach ( self::CRON_HOOKS as $hook ) {
			$timestamp = wp_next_scheduled( $hook );
			while ( false !== $timestamp ) {
				wp_unschedule_event( $timestamp, $hook );
				$timestamp = wp_next_scheduled( $hook );
			}
		}
	}
}
