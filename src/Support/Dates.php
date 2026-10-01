<?php
/**
 * Rendering a stored UTC timestamp in the studio's own time.
 *
 * @package GatherGrove\Courses\Support
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Support;

defined( 'ABSPATH' ) || exit;

/**
 * One place that turns a stored `Y-m-d H:i:s` UTC string into the date a
 * member reads.
 *
 * ## 🔑 Why this exists
 *
 * The same eight lines were written nine times — in `CertificateController`,
 * `PlayerView`, `DripPreviewPage`, `CertificatesView`, `LessonNavigatorWidget`,
 * `DiscussionPresenter`, `GradingQueuePage` and inline in two Elementor
 * widgets. Six were byte-identical, which is the state just before a drift,
 * and two had already drifted:
 *
 * - `DiscussionPresenter` parsed `$utc . ' UTC'` where the others use
 *   `' +0000'`. Equivalent on a normal PHP build, and not on one where the
 *   timezone database disagrees about the abbreviation — a difference nobody
 *   would find deliberately.
 * - The same copy returned `wp_date()` **uncast** from a method declared
 *   `: string`. `wp_date()` returns `string|false`, so a timestamp it refuses
 *   would raise a TypeError on a member's lesson page rather than falling back.
 *
 * ⚠ Every copy already knew to append an explicit UTC offset before
 * `strtotime()`, because these columns are written with `gmdate()` while
 * WordPress's default timezone is UTC — read without the offset they drift by
 * the site's offset. Keep that.
 *
 * @since 1.30.0
 */
final class Dates {

	/**
	 * A stored UTC timestamp in the site's timezone and date format.
	 *
	 * @param string $utc       `Y-m-d H:i:s`, as written by `gmdate()`.
	 * @param bool   $with_time Append the site's time format.
	 *
	 * @return string The formatted date, or `$utc` unchanged when it cannot be parsed.
	 */
	public static function format_utc( string $utc, bool $with_time = false ): string {
		$timestamp = strtotime( $utc . ' +0000' );
		if ( false === $timestamp ) {
			return $utc;
		}

		$format = (string) get_option( 'date_format', 'F j, Y' );
		if ( $with_time ) {
			$format .= ' ' . (string) get_option( 'time_format', 'g:i a' );
		}

		$formatted = wp_date( $format, $timestamp );

		// `wp_date()` returns string|false. Falling back to the raw value beats
		// a TypeError on a member's lesson page.
		return false === $formatted ? $utc : $formatted;
	}

	/**
	 * A **date-only** value (`Y-m-d`) in the site's date format.
	 *
	 * ⚠ Deliberately NOT `format_utc()`. A cohort's `starts_on` is a calendar
	 * date, not an instant: appending ` +0000` would make `2026-09-15` mean
	 * midnight UTC, which a Pacific studio's site then renders as September
	 * 14th. That is the same off-by-one `Gating\LessonGate::anchor_timestamp()`
	 * documents avoiding, and it is why this case gets its own method rather
	 * than being folded into the one above.
	 *
	 * @return string The formatted date, or `$date` unchanged when unparseable.
	 */
	public static function format_date_only( string $date ): string {
		// 🚨 **Anchored in the SITE's timezone, not PHP's.** WordPress sets
		// PHP's default timezone to UTC, so `strtotime( '2026-09-15' )` means
		// midnight UTC — which `wp_date()` then renders, for a Los Angeles
		// studio, as September 14th. That is this method's entire reason for
		// existing, and the first version of it had the bug anyway; the
		// integration test moves the site to `America/Los_Angeles` to catch
		// it, because on a UTC site (every default test environment) the two
		// readings agree and nothing looks wrong.
		//
		// Same construction `Gating\LessonGate::anchor_timestamp()` uses for
		// a cohort's `starts_on`, so the date a member is TOLD a cohort starts
		// and the date the gate actually unlocks on cannot disagree.
		try {
			$timestamp = ( new \DateTimeImmutable( $date, wp_timezone() ) )->getTimestamp();
		} catch ( \Exception $e ) {
			return $date;
		}

		$formatted = wp_date( (string) get_option( 'date_format', 'F j, Y' ), $timestamp );

		return false === $formatted ? $date : $formatted;
	}

	/**
	 * The same, for a value that may be absent — a queue row with no submission
	 * time, say. Renders an em dash rather than an empty cell.
	 */
	public static function format_utc_or_dash( ?string $utc, bool $with_time = false ): string {
		if ( null === $utc || '' === $utc ) {
			return '—';
		}

		return self::format_utc( $utc, $with_time );
	}
}
