<?php
/**
 * Keep the site's account list away from logged-out visitors.
 *
 * WordPress core publishes three lists of account names to anyone who asks:
 *
 * - `/wp-json/wp/v2/users` — every user who has published content in a
 *   REST-visible post type (pages, and GG's classes, services, courses,
 *   instructors). On a studio site that is the owner and the instructors,
 *   and each record carries the `slug`, which is the login name unless
 *   someone changed it.
 * - `/?author=3` — redirects to `/author/{slug}/`, walking ids 1, 2, 3…
 * - `/wp-sitemap-users-1.xml` — the core sitemap's author list.
 *
 * Those login names are the half of a password-guessing attack the attacker
 * would otherwise have to guess. On chakrabreathing.org, Tor exit nodes walked
 * `/wp-json/wp/v2/users/1…30` on 2026-09-26 (15:38 UTC) and got the owner's
 * and the site admin's login names.
 *
 * ⚠ Logged-OUT callers only. The block editor, Elementor's editor and
 * Booking's manual-booking client picker all read `/wp/v2/users` as a
 * signed-in user; none of that changes. Studios that want the public list
 * (a headless front end, a directory) return false from
 * {@see self::ENABLED_FILTER}.
 *
 * Wired from bootstrap.php by the winning core copy, so every GG plugin
 * carries it.
 *
 * @package GatherGrove\Core\Security
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Security;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Anonymous user-enumeration guard.
 */
final class UserEnumeration {

	/**
	 * Return false to publish the account list again.
	 */
	public const ENABLED_FILTER = 'gather_grove/security/hide_user_list';

	/**
	 * @return void
	 */
	public static function register_hooks(): void {
		add_filter( 'rest_pre_dispatch', array( self::class, 'guard_rest' ), 10, 3 );
		add_action( 'template_redirect', array( self::class, 'guard_author_query' ), 1 );
		add_filter( 'wp_sitemaps_add_provider', array( self::class, 'drop_users_sitemap' ), 10, 2 );
	}

	/**
	 * Refuse `/wp/v2/users` and `/wp/v2/users/{id}` to logged-out callers
	 * with the same 401 core gives for a user it will not show.
	 *
	 * @param mixed  $result  Short-circuit value so far (null = dispatch normally).
	 * @param mixed  $server  WP_REST_Server (unused).
	 * @param object $request WP_REST_Request.
	 * @return mixed
	 */
	public static function guard_rest( $result, $server, $request ) {
		unset( $server );

		if ( null !== $result || ! self::applies() ) {
			return $result;
		}

		$route = is_object( $request ) && method_exists( $request, 'get_route' ) ? (string) $request->get_route() : '';
		if ( ! preg_match( '#^/wp/v2/users(?:/|$)#', $route ) ) {
			return $result;
		}

		return new WP_Error(
			'rest_user_cannot_view',
			__( 'Sorry, you are not allowed to list users.', 'gather-grove-core' ),
			array( 'status' => 401 )
		);
	}

	/**
	 * `/?author=N` → the home page, for logged-out visitors.
	 *
	 * @return void
	 */
	public static function guard_author_query(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only presence check on a public query var; nothing is processed.
		if ( ! self::should_redirect_author_query( $_GET ) ) {
			return;
		}

		wp_safe_redirect( home_url( '/' ), 301 );
		exit;
	}

	/**
	 * The decision behind {@see self::guard_author_query()}, apart from the
	 * redirect + exit so it can be tested.
	 *
	 * @param array<string,mixed> $query The request's query string.
	 * @return bool
	 */
	public static function should_redirect_author_query( array $query ): bool {
		return isset( $query['author'] ) && self::applies();
	}

	/**
	 * Remove the core sitemap's user list. The sitemap is public by nature,
	 * so this does not depend on who is asking.
	 *
	 * @param mixed  $provider The sitemap provider.
	 * @param string $name     Provider name ('posts', 'taxonomies', 'users').
	 * @return mixed
	 */
	public static function drop_users_sitemap( $provider, $name ) {
		if ( 'users' === $name && self::enabled() ) {
			return false;
		}

		return $provider;
	}

	/**
	 * @return bool
	 */
	private static function applies(): bool {
		return ! is_user_logged_in() && self::enabled();
	}

	/**
	 * @return bool
	 */
	private static function enabled(): bool {
		return (bool) apply_filters( self::ENABLED_FILTER, true );
	}
}
