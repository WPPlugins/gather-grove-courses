<?php
/**
 * Live lesson → its join link: the "Join live lesson" button in the player.
 *
 * @package GatherGrove\Courses\Bridge
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Bridge;

use wpdb;

/**
 * A live lesson is taught in a Booking session (`course_lesson_id` on the
 * session row). Booking already sends a booked member the session's join link
 * by email, calendar invite and the Join Online button on their account page,
 * but the lesson itself never showed it (live-video research 2026-10-29 §1),
 * so a member opening the lesson to join the class found nothing to click.
 *
 * This answers one question for the player: for this lesson and this person,
 * is there a session still to come (or running now) that they are booked on,
 * and what link does it carry?
 *
 * **No coupling to Booking code**, like {@see RecordingResolver} and
 * {@see AttendanceListener}: Booking's tables are read directly (data-model
 * §6.1 consumer contract). Booking stores the link it resolved on the session
 * (`virtual_url`, whatever its source: a Zoom meeting, the class's link, the
 * instructor's room), so the table holds the same link the emails carry.
 *
 * **Who gets the link:** only someone with a confirmed booking on that
 * session, the same rule as the account page's Join Online button. Anyone
 * else sees when the session is, without the link.
 */
final class LiveSessionJoin {

	/** No linked session ahead (or Booking inactive): show nothing. */
	public const STATE_NONE = 'none';

	/** A session is ahead but this person isn't booked on it: show the time only. */
	public const STATE_NOT_BOOKED = 'not_booked';

	/** Booked on an in-person session (no online link): show the time and place. */
	public const STATE_IN_PERSON = 'in_person';

	/** Booked on an online session: show the time and the Join button. */
	public const STATE_JOIN = 'join';

	public function __construct( private readonly wpdb $wpdb ) {}

	/**
	 * The join state for a (lesson, WordPress user) pair at `$now`.
	 *
	 * @param int $lesson_id  The lesson.
	 * @param int $wp_user_id The viewer's WordPress user id (0 = none).
	 * @param int $now        Current Unix time.
	 * @return array{state:string, session_id:int, url:string, starts_at:int, ends_at:int, location_id:int}
	 */
	public function join_state( int $lesson_id, int $wp_user_id, int $now ): array {
		$none = array(
			'state'       => self::STATE_NONE,
			'session_id'  => 0,
			'url'         => '',
			'starts_at'   => 0,
			'ends_at'     => 0,
			'location_id' => 0,
		);

		$sessions = $this->sessions_table();
		if ( $lesson_id <= 0 || '' === $sessions ) {
			return $none;
		}

		$wpdb = $this->wpdb;

		// A Booking old enough to lack one of these columns answers "nothing
		// ahead" instead of printing a database error on a member's lesson.
		$quiet = $wpdb->suppress_errors( true );

		// The next session for this lesson that hasn't ended: a member running
		// late still needs the button, so "ahead" means end, not start.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Booking-owned table read (data-model §6.1); table name is a probed internal value; values parameterized.
		$session = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, start_datetime, end_datetime, virtual_url, location_id FROM %i WHERE course_lesson_id = %d AND end_datetime > %s AND ( status IS NULL OR status <> %s ) ORDER BY start_datetime ASC, id ASC LIMIT 1',
				$sessions,
				$lesson_id,
				gmdate( 'Y-m-d H:i:s', $now ),
				'cancelled'
			),
			ARRAY_A
		);

		$wpdb->suppress_errors( $quiet );

		if ( ! is_array( $session ) ) {
			return $none;
		}

		$state = array(
			'state'       => self::STATE_NOT_BOOKED,
			'session_id'  => (int) $session['id'],
			'url'         => '',
			'starts_at'   => self::utc_time( (string) $session['start_datetime'] ),
			'ends_at'     => self::utc_time( (string) $session['end_datetime'] ),
			'location_id' => (int) $session['location_id'],
		);

		if ( ! $this->is_booked( $state['session_id'], $wp_user_id ) ) {
			return $state;
		}

		$url = trim( (string) ( $session['virtual_url'] ?? '' ) );
		if ( '' === $url || ! self::is_virtual_location( $state['location_id'] ) || ! self::is_web_url( $url ) ) {
			$state['state'] = self::STATE_IN_PERSON;

			return $state;
		}

		$state['state'] = self::STATE_JOIN;
		$state['url']   = $url;

		return $state;
	}

	/**
	 * Does this WordPress user hold a confirmed booking on the session?
	 */
	private function is_booked( int $session_id, int $wp_user_id ): bool {
		if ( $session_id <= 0 || $wp_user_id <= 0 ) {
			return false;
		}

		$bookings = $this->bookings_table();
		$clients  = $this->clients_table();
		if ( '' === $bookings || '' === $clients ) {
			return false;
		}

		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Booking-owned table read (data-model §6.1); table names are probed internal values; values parameterized.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT b.id FROM %i b INNER JOIN %i c ON c.id = b.client_id WHERE b.session_id = %d AND c.user_id = %d AND b.status = %s LIMIT 1',
				$bookings,
				$clients,
				$session_id,
				$wp_user_id,
				'confirmed'
			)
		);

		return null !== $found && (int) $found > 0;
	}

	/**
	 * Only a session at a location marked "Virtual Location" sends a join
	 * link: an in-person location's URL field is not a meeting link (Booking's
	 * own rule, OnlineLinkResolver).
	 */
	private static function is_virtual_location( int $location_id ): bool {
		return $location_id > 0 && function_exists( 'get_post_meta' ) && (bool) get_post_meta( $location_id, 'gg_location_is_virtual', true );
	}

	/**
	 * An http(s) link, nothing else (a meeting link is printed as an href).
	 */
	private static function is_web_url( string $url ): bool {
		return 1 === preg_match( '#^https?://#i', $url );
	}

	/**
	 * Booking stores session times as UTC "Y-m-d H:i:s".
	 */
	private static function utc_time( string $value ): int {
		$ts = '' === $value ? false : strtotime( $value . ' UTC' );

		return false === $ts ? 0 : $ts;
	}

	private function sessions_table(): string {
		return $this->resolve( 'sessions' );
	}

	private function bookings_table(): string {
		return $this->resolve( 'bookings' );
	}

	private function clients_table(): string {
		return $this->resolve( 'clients' );
	}

	/**
	 * Booking's table for an entity, under either naming (`gg_booking_*`, or
	 * the pre-rename `gg_*`), or '' when Booking isn't installed.
	 */
	private function resolve( string $entity ): string {
		$wpdb = $this->wpdb;
		foreach ( array( $wpdb->prefix . 'gg_booking_' . $entity, $wpdb->prefix . 'gg_' . $entity ) as $candidate ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- cross-plugin table existence probe; LIKE value parameterized.
			if ( $candidate === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $candidate ) ) ) {
				return $candidate;
			}
		}

		return '';
	}
}
