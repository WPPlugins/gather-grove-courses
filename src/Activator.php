<?php
/**
 * Plugin activation lifecycle.
 *
 * @package GatherGrove\Courses
 */

declare(strict_types=1);

namespace GatherGrove\Courses;

use GatherGrove\Courses\PostTypes\CoursePostType;
use GatherGrove\Courses\Support\Migrations;

/**
 * Runs on plugin activation. Must be idempotent — running twice is safe.
 *
 * Activation responsibilities (per ecosystem-conventions.md §3):
 *   - Register custom capabilities and grant them to the administrator role.
 *   - Run database migrations (Support\Migrations).
 *   - Seed default options where absent.
 *   - Register the rewrite rules the plugin owns, then flush them (the
 *     `ggrove_course` post type registers a `courses` rewrite slug).
 *
 * Never performs external HTTP. Activation must be fast and offline-safe.
 */
final class Activator {

	/**
	 * Capabilities owned by Gather Grove Courses.
	 *
	 * Convention: gg_<verb>_<noun>, no plugin segment
	 * (ecosystem-conventions.md §6; courses-spec-draft.md §5.6). Never
	 * `manage_options`. `gg_grade_assignments` is deferred to 1.1 (Assignments
	 * ship then — courses-spec §4.2) and is intentionally not registered yet.
	 *
	 * @var list<string>
	 */
	public const CAPABILITIES = array(
		'gg_manage_courses',
		'gg_manage_enrollments',
		'gg_view_enrollments',
		'gg_view_own_progress',
	);

	/**
	 * Capabilities granted to the subscriber role by default.
	 *
	 * Members read their own progress; everything else is admin-gated.
	 *
	 * @var list<string>
	 */
	private const SUBSCRIBER_CAPABILITIES = array(
		'gg_view_own_progress',
	);

	/**
	 * Roles that receive the FULL capability set — the studio's staff.
	 *
	 * 🚨 `administrator` was the only one, and on a Booking-powered site that
	 * is nearly nobody. The people who build and run a studio's courses hold
	 * Booking's roles — `gg_admin` for the studio's Gather Grove administrator,
	 * `gg_manager` for its front desk — and neither is a WordPress
	 * administrator. `gg_manage_courses` is the menu gate, so without it
	 * Courses never appeared in their sidebar at all.
	 *
	 * ⚠ `gg_instructor` is deliberately absent. It is the role with the
	 * strongest claim to a subset here — grading is instructor work — but
	 * `gg_manage_courses` is not that subset: `Gating\LessonGate` treats it as
	 * "sees every lesson unlocked, everywhere", and `CoursePostType` maps it to
	 * full edit/delete on every course on the site. Granting it to instructors
	 * would hand each of them authorship of everyone else's curriculum. The
	 * instructor-sized capability is `gg_grade_assignments`, which this
	 * Activator's own docblock notes is deferred to 1.1 with Assignments.
	 *
	 * 🚨 That second clause was **false when it was written** and is true only
	 * as of 1.27.0. `CoursePostType` claimed a `map_meta_cap` filter it never
	 * registered, so until that release the course post type used WordPress's
	 * own `post` capabilities: this reason for withholding the grant did not
	 * hold, and separately every role here needed `edit_posts` on top of
	 * `gg_manage_courses` to open a course at all. Both are fixed there. The
	 * conclusion stands — it just needed the guard it named.
	 *
	 * `gg_studio_director` (Booking 1.198.0, "Studio Director") is the front
	 * desk plus catalog and waiver editing — `gg_manager` and more — so it gets
	 * the same full staff set. If Booking has not created the role yet,
	 * `get_role()` returns null and it is skipped here; that is fine, because
	 * Booking's role sync mirrors every capability `gg_manager` holds onto the
	 * new role when it creates it.
	 *
	 * The roles are Booking's, but the grant belongs here — Courses owns its
	 * own capabilities, and `add_cap()` is a harmless no-op when a role is
	 * absent (a Courses install with no Booking grants to `administrator`
	 * and stops).
	 *
	 * @since 1.40.0 `gg_studio_director`.
	 *
	 * @var list<string>
	 */
	public const STAFF_ROLES = array(
		'administrator',
		'gg_admin',
		'gg_manager',
		'gg_studio_director',
	);

	/**
	 * Activation entry point.
	 */
	public static function activate(): void {
		self::register_capabilities();
		Migrations::run();
		self::seed_defaults();

		// The `ggrove_course` post type registers a `courses` rewrite slug;
		// flush so the pretty permalink resolves without a manual Settings →
		// Permalinks save. The rules have to exist before the flush writes them.
		self::register_rewrites();
		flush_rewrite_rules();
	}

	/**
	 * Register every rewrite rule the plugin owns, ahead of the activation
	 * flush.
	 *
	 * 🚨 On the request that activates the plugin, this file is loaded after
	 * `plugins_loaded` and `init` have both fired, so `Plugin::boot()` never
	 * runs and `CoursePostType::register()` — hooked on `init` — never
	 * registers anything. Flushing without this wrote a rule set with no
	 * `courses/` rules in it, and every course permalink was a 404 until
	 * someone happened to re-save Settings → Permalinks. WordPress.org's
	 * review of 1.39.0 found it; the integration suite never could, because
	 * its bootstrap activates after `init` has registered the post type.
	 *
	 * Registering here is safe on any other request too: registering a post
	 * type or a rewrite rule twice replaces the first registration with an
	 * identical one.
	 */
	private static function register_rewrites(): void {
		( new CoursePostType() )->register();

		
	}

	/**
	 * Grant plugin capabilities to the studio's staff roles and to subscribers.
	 *
	 * Idempotent — `add_cap()` is a no-op if the capability is already granted.
	 */
	public static function register_capabilities(): void {
		foreach ( self::STAFF_ROLES as $role_slug ) {
			$role = get_role( $role_slug );
			if ( null === $role ) {
				continue;
			}
			foreach ( self::CAPABILITIES as $cap ) {
				$role->add_cap( $cap );
			}
		}

		$subscriber = get_role( 'subscriber' );
		if ( null !== $subscriber ) {
			foreach ( self::SUBSCRIBER_CAPABILITIES as $cap ) {
				$subscriber->add_cap( $cap );
			}
		}
	}

	/**
	 * Seed default option values if not present.
	 *
	 * `add_option()` only writes when the option is absent — exactly the
	 * semantics we want for idempotent activation.
	 */
	private static function seed_defaults(): void {
		add_option( 'gather_grove_courses_uninstall_data', false );
	}
}
