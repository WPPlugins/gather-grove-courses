<?php
/**
 * A member's name: split it, show it, find it — and never show an email.
 *
 * Suite data-sync audit L10 / ID-4, and the Inspire Roots request to look
 * people up by first and last name (member lifecycle spec §3.7):
 *
 * - Several sign-up paths took one "Name" box and split it themselves, one of
 *   them wrongly ("Mary Jo Smith" → last name "Jo", "Smith" dropped).
 * - Paths with no name set `display_name` to the email, which Communities
 *   then showed to other members on posts, comments and chat, and matched
 *   in its member search.
 * - Searches matched `display_name` or a combined name column, never the
 *   first and last names WordPress already stores.
 *
 * `split()` and `display()` are pure; `search_user_ids()` reads user meta.
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Identity;

defined( 'ABSPATH' ) || exit;

final class Names {

	/**
	 * First and last name from one typed name.
	 *
	 * "Mary Jo Smith" → Mary / Jo Smith (the first word, then the rest).
	 * "Smith, Mary Jo" → Mary Jo / Smith (a comma means "Last, First").
	 * "Cher" → Cher / ''. Whitespace is collapsed; nothing is dropped.
	 *
	 * @return array{first: string, last: string}
	 */
	public static function split( string $full ): array {
		$full = trim( (string) preg_replace( '/\s+/u', ' ', $full ) );
		if ( '' === $full ) {
			return array(
				'first' => '',
				'last'  => '',
			);
		}

		if ( false !== strpos( $full, ',' ) ) {
			list( $last, $first ) = array_map( 'trim', explode( ',', $full, 2 ) );
			if ( '' !== $first && '' !== $last ) {
				return array(
					'first' => $first,
					'last'  => $last,
				);
			}
			$full = trim( str_replace( ',', ' ', $full ) );
		}

		$parts = explode( ' ', $full, 2 );

		return array(
			'first' => $parts[0],
			'last'  => $parts[1] ?? '',
		);
	}

	/**
	 * The name to show for a member: "First Last", or First alone. Never an
	 * email — with no usable name it is "New member" (translatable), because
	 * even an email's local part ("jane.doe1984") gives most of it away in a
	 * member directory.
	 */
	public static function display( string $first, string $last = '' ): string {
		$first = self::is_email_shaped( $first ) ? '' : trim( $first );
		$last  = self::is_email_shaped( $last ) ? '' : trim( $last );
		$name  = trim( $first . ' ' . $last );

		return '' !== $name ? $name : self::fallback();
	}

	/** The name shown when a member has none. */
	public static function fallback(): string {
		return function_exists( '__' ) ? __( 'New member', 'gather-grove-core' ) : 'New member';
	}

	/** Whether a "name" is really an email address (or carries one). */
	public static function is_email_shaped( string $name ): bool {
		return false !== strpos( $name, '@' );
	}

	/**
	 * Accounts whose first name, last name, "First Last" or "Last, First"
	 * contains the search term (case-insensitive, as MySQL compares). For
	 * screens that also match their own columns: OR `ID IN ( … )` these ids.
	 *
	 * @return int[] User ids, at most $limit.
	 */
	public static function search_user_ids( string $term, int $limit = 200 ): array {
		global $wpdb;

		$term = trim( (string) preg_replace( '/\s+/u', ' ', $term ) );
		if ( '' === $term ) {
			return array();
		}
		$like  = '%' . $wpdb->esc_like( $term ) . '%';
		$limit = max( 1, min( 1000, $limit ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a read over user meta; WP_User_Query cannot match a CONCAT of two meta rows.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT f.user_id
				 FROM {$wpdb->usermeta} f
				 LEFT JOIN {$wpdb->usermeta} l ON l.user_id = f.user_id AND l.meta_key = 'last_name'
				 WHERE f.meta_key = 'first_name'
				   AND ( f.meta_value LIKE %s
				      OR l.meta_value LIKE %s
				      OR CONCAT( f.meta_value, ' ', COALESCE( l.meta_value, '' ) ) LIKE %s
				      OR CONCAT( COALESCE( l.meta_value, '' ), ', ', f.meta_value ) LIKE %s )
				 LIMIT %d",
				$like,
				$like,
				$like,
				$like,
				$limit
			)
		);

		return array_map( 'intval', (array) $ids );
	}
}
