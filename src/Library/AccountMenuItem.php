<?php
/**
 * A built-in "My Courses" row in Booking's account menu.
 *
 * @package GatherGrove\Courses\Library
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Library;

use GatherGrove\Core\Settings\SettingsManager;
use GatherGrove\Courses\Enrollment\EnrollmentRepository;
use GatherGrove\Courses\Enrollment\TeachingAccess;
use GatherGrove\Courses\Support\MemberContext;
use GatherGrove\Courses\Support\Wording;

/**
 * Every studio running Courses was adding the same row to the Login widget's
 * account menu by hand — "My Courses", pointing at the account page's courses
 * tab. This adds it for them.
 *
 * **A hook subscription only — no coupling to Booking's code.** Booking's
 * Login widget resolves its menu rows and then runs them through
 * `gather_grove/booking/account_menu_items`; Courses subscribes by string
 * name. With Booking absent the filter never fires and this is inert.
 *
 * The row is `[ 'type' => 'my_courses', 'label', 'url', 'atts' => '' ]` — the
 * shape Booking's own rows carry. It is added only when:
 *
 *   - the studio has not turned it off ({@see Wording::KEY_ACCOUNT_MENU_ITEM});
 *   - the viewer has at least one active enrollment, or teaches at least one
 *     published course (a menu row into an empty tab is a promise the page
 *     cannot keep — and a facilitator's tab is not empty: it lists the
 *     courses they teach, {@see \GatherGrove\Courses\Enrollment\TeachingAccess});
 *   - Booking's My Account page is configured — the URL is that page plus
 *     `#library`, which Booking's dashboard binds to Courses' tab. It is read
 *     from the same `gather_grove_general` → `my_account_page_url` option
 *     Booking's own "My Account" row reads, never guessed;
 *   - no row already points at that URL — studios that added one by hand keep
 *     theirs and get no duplicate.
 *
 * It lands directly after the "My Account" row, or last when there is none.
 */
final class AccountMenuItem {

	/** Booking's account-menu filter (a string — Booking stays optional). */
	public const MENU_FILTER = 'gather_grove/booking/account_menu_items';

	/** The item type this row carries. */
	public const TYPE = 'my_courses';

	/** Booking's settings prefix + the key its "My Account" row resolves. */
	private const BOOKING_PREFIX      = 'gather_grove';
	private const BOOKING_ACCOUNT_KEY = 'general.my_account_page_url';

	/** The dashboard tab id Courses registers ({@see LibraryController}). */
	private const TAB_HASH = '#library';

	public function __construct(
		private readonly EnrollmentRepository $enrollments,
		private readonly MemberContext $members,
		private readonly ?TeachingAccess $teaching = null
	) {}

	public function register_hooks(): void {
		add_filter( self::MENU_FILTER, array( $this, 'add_item' ) );
	}

	/**
	 * The courses tab of the member's account page, or '' when Booking has no
	 * My Account page configured.
	 */
	public static function url(): string {
		$account = trim( (string) SettingsManager::for( self::BOOKING_PREFIX )->get( self::BOOKING_ACCOUNT_KEY, '' ) );

		return '' !== $account ? $account . self::TAB_HASH : '';
	}

	/**
	 * @param mixed $items Booking's resolved menu rows (defensive: arrays only).
	 * @return mixed
	 */
	public function add_item( $items ) {
		if ( ! is_array( $items ) || ! Wording::account_menu_item_enabled() ) {
			return $items;
		}

		$url = self::url();
		if ( '' === $url || $this->already_linked( $items, $url ) ) {
			return $items;
		}

		$member_id = $this->members->current_member_id();
		if ( $member_id <= 0 || ! $this->has_courses( $member_id ) ) {
			return $items;
		}

		$item = array(
			'type'  => self::TYPE,
			'label' => Wording::my_courses_label(),
			'url'   => $url,
			'atts'  => '',
		);

		$position = count( $items );
		foreach ( array_values( $items ) as $index => $row ) {
			if ( is_array( $row ) && 'my_account' === ( $row['type'] ?? '' ) ) {
				$position = $index + 1;
				break;
			}
		}

		$items = array_values( $items );
		array_splice( $items, $position, 0, array( $item ) );

		return $items;
	}

	/**
	 * Something to show on the courses tab: a course they take, or one they
	 * teach. Enrollment first — it is the common case and one indexed read.
	 */
	private function has_courses( int $member_id ): bool {
		if ( array() !== $this->enrollments->active_course_ids( $member_id ) ) {
			return true;
		}

		return null !== $this->teaching && $this->teaching->teaches_any( $member_id );
	}

	/**
	 * Whether a row already leads to the courses tab (or is ours).
	 *
	 * @param array<int|string, mixed> $items
	 */
	private function already_linked( array $items, string $url ): bool {
		$target = self::normalize( $url );

		foreach ( $items as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			if ( self::TYPE === ( $row['type'] ?? '' ) ) {
				return true;
			}
			if ( self::normalize( (string) ( $row['url'] ?? '' ) ) === $target ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Compare URLs the way a person would: scheme, case and a trailing slash
	 * before the fragment do not make a different destination.
	 */
	private static function normalize( string $url ): string {
		$url = strtolower( trim( $url ) );
		$url = (string) preg_replace( '#^https?://#', '', $url );

		$hash = '';
		$pos  = strpos( $url, '#' );
		if ( false !== $pos ) {
			$hash = substr( $url, $pos );
			$url  = substr( $url, 0, $pos );
		}

		return rtrim( $url, '/' ) . $hash;
	}
}
