<?php
/**
 * Pure rules for cross-device watch state.
 *
 * @package GatherGrove\Courses\Progress
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Progress;

use GatherGrove\Courses\Lessons\WatchGate;

/**
 * The input rules for what the watch-state endpoint may store (kickoff D13):
 * which blocks can carry state at all, and what a position or block id may
 * look like once it has crossed the wire. Stateless and WordPress-light so the
 * unit suite can hold it to the rules without a database.
 *
 * **Only trackable media carries state** — the same rule that decides gating
 * ({@see WatchGate::is_trackable_url()}). A provider embed renders as the
 * provider's iframe with no `data-gg-block`, so `media.js` could never report a
 * position for it; accepting one would only mean accepting something the page
 * did not send.
 */
final class WatchState {

	/**
	 * Longest position accepted, in seconds (24 hours). Anything larger is not a
	 * lesson video; it is a bug or a forged request, and is clamped rather than
	 * trusted.
	 */
	public const MAX_POSITION = 86400;

	/**
	 * A client-sent position as whole seconds, clamped to 0–MAX_POSITION, or
	 * null when absent or not a number (which means "leave the stored position
	 * alone").
	 *
	 * @param mixed $raw
	 */
	public static function position( $raw ): ?int {
		if ( null === $raw || '' === $raw || is_bool( $raw ) || ! is_numeric( $raw ) ) {
			return null;
		}

		$seconds = (float) $raw;
		if ( ! is_finite( $seconds ) ) {
			return null;
		}

		return (int) max( 0, min( self::MAX_POSITION, floor( $seconds ) ) );
	}

	/**
	 * A client-sent block id in the sanitizer's alphabet (`[A-Za-z0-9_-]`, at
	 * most 40 characters), or '' when nothing usable is left.
	 *
	 * @param mixed $raw
	 */
	public static function block_id( $raw ): string {
		if ( ! is_scalar( $raw ) ) {
			return '';
		}

		return substr( (string) preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $raw ), 0, 40 );
	}

	/**
	 * Every media block in a (v2-shaped) lesson payload that renders as our own
	 * element, keyed by block id, with whether it is watch-gated.
	 *
	 * @param array<string, mixed> $content A v2 payload (`LessonContentMigration::to_v2()`).
	 * @return array<string, array{type: string, gated: bool}>
	 */
	public static function trackable_blocks( array $content ): array {
		$blocks = is_array( $content['blocks'] ?? null ) ? $content['blocks'] : array();
		$found  = array();

		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}

			$type = (string) ( $block['type'] ?? '' );
			if ( 'video' !== $type && 'audio' !== $type ) {
				continue;
			}

			$id   = is_scalar( $block['id'] ?? null ) ? (string) $block['id'] : '';
			$data = is_array( $block['data'] ?? null ) ? $block['data'] : array();
			$url  = is_scalar( $data['url'] ?? null ) ? (string) $data['url'] : '';

			if ( '' === $id || ! WatchGate::is_trackable_url( $url ) ) {
				continue;
			}

			$found[ $id ] = array(
				'type'  => $type,
				'gated' => null !== WatchGate::threshold( $data ),
			);
		}

		return $found;
	}
}
