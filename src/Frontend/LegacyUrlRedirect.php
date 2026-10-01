<?php
/**
 * Permanent redirects for URLs carrying the pre-prefix parameter names.
 *
 * @package GatherGrove\Courses\Frontend
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Frontend;

use GatherGrove\Courses\Support\PrefixMigration;

/**
 * The public URL parameters were renamed onto the `gather_grove_courses_`
 * prefix, but the old spellings live on outside the site: certificate links a
 * member shared or printed (`?gg_courses_verify=<uuid>`,
 * `?gg_courses_certificate=<uuid>`), and lesson links in emails, bookmarks and
 * browser history (`?gg_lesson=<uuid>`, `?gg_view=resources`).
 *
 * Rather than keep registering the old names as query vars, a request that
 * carries one is answered with a 301 to the same URL under the new name, read
 * raw from the query string and sanitized — so the old links keep working and
 * search engines learn the new address.
 *
 * Deliberately NOT redirected: the author-preview (`gg_preview`) and
 * self-enroll (`gg_self_enroll`) links carry a nonce whose action was renamed
 * too, so an old one could not verify anyway — and both are generated per
 * page view, never shared. Admin screens' own parameters are not bookmarks.
 */
final class LegacyUrlRedirect {

	/**
	 * Attach the redirect ahead of WordPress's own canonical redirect.
	 */
	public function register_hooks(): void {
		add_action( 'template_redirect', array( $this, 'maybe_redirect' ), 1 );
	}

	/**
	 * Old parameter name => current name.
	 *
	 * @return array<string, string>
	 */
	public static function legacy_params(): array {
		$params = array(
			PrefixMigration::legacy_short( PlayerView::LESSON_QUERY_VAR ) => PlayerView::LESSON_QUERY_VAR,
			PrefixMigration::legacy_short( PlayerView::VIEW_QUERY_VAR )   => PlayerView::VIEW_QUERY_VAR,
		);

		

		return $params;
	}

	/**
	 * `template_redirect`: 301 a request that carries an old parameter name.
	 */
	public function maybe_redirect(): void {
		$found = array();
		foreach ( array_keys( self::legacy_params() ) as $old ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only: a public, bookmarkable link is redirected, nothing is changed.
			if ( isset( $_GET[ $old ] ) && is_string( $_GET[ $old ] ) ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- As above.
				$found[ $old ] = sanitize_text_field( wp_unslash( $_GET[ $old ] ) );
			}
		}

		if ( array() === $found ) {
			return;
		}

		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		$target      = self::target( $found, $request_uri );
		if ( null === $target ) {
			return;
		}

		wp_safe_redirect( $target, 301 );
		exit;
	}

	/**
	 * The URL a request should move to, or null when it carries no old name.
	 *
	 * Every old name is dropped from the URL; each non-empty value is carried
	 * across under its new name (unless the URL already has the new one). Any
	 * other parameter is kept as it was.
	 *
	 * @param array<string, string> $found       Old name => sanitized value, as found on the request.
	 * @param string                $request_uri The request's path and query string.
	 */
	public static function target( array $found, string $request_uri ): ?string {
		$params  = self::legacy_params();
		$remove  = array();
		$renamed = array();

		foreach ( $found as $old => $value ) {
			if ( ! isset( $params[ $old ] ) ) {
				continue;
			}
			$remove[] = $old;
			$new      = $params[ $old ];
			if ( '' !== $value && false === self::query_has( $request_uri, $new ) ) {
				$renamed[ $new ] = rawurlencode( $value );
			}
		}

		if ( array() === $remove ) {
			return null;
		}

		return add_query_arg( $renamed, remove_query_arg( $remove, $request_uri ) );
	}

	/**
	 * Does a URL's query string already carry a parameter?
	 *
	 * @param string $url  The URL.
	 * @param string $name Parameter name.
	 */
	private static function query_has( string $url, string $name ): bool {
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		if ( '' === $query ) {
			return false;
		}
		wp_parse_str( $query, $args );
		return isset( $args[ $name ] );
	}
}
