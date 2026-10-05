<?php
/**
 * The one decision about whether an interactive block gates completion.
 *
 * @package GatherGrove\Courses\Lessons
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Lessons;

use GatherGrove\Core\Interactive\WidgetRegistry;
use GatherGrove\Courses\Plugin;

/**
 * The interactive block's mirror of {@see WatchGate}
 * (`courses-interactive-and-listening-spec-draft.md` §1.6), read by the same
 * four parties: the sanitizer, the renderer, the player and the progress route.
 *
 * A block is gated iff **all** of:
 *
 *   - the block is available on this site ({@see self::available()});
 *   - the author ticked "Completes the lesson" (`completes_lesson: true`);
 *   - its widget is registered right now;
 *   - that widget declares `can_complete`.
 *
 * Every uncertainty fails toward "the member can press Mark complete", the
 * posture WatchGate's docblock records:
 *
 *   - **an unregistered widget is not gated.** A deactivated plugin must
 *     never lock a lesson nobody can finish;
 *   - **where the block isn't available it is never gated.** It renders
 *     nothing there, so a gate would leave the button disabled forever.
 *
 * The claim it asks for is a nudge, not anti-cheat. Courses that need proof
 * use a quiz.
 */
final class InteractiveGate {

	/**
	 * Test seam: force {@see self::available()}. Null defers to the build and
	 *
	 * @var bool|null
	 */
	private static ?bool $available_override = null;

	public static function set_available( ?bool $available ): void {
		self::$available_override = $available;
	}

	/**
	 * Whether the interactive block works on this site: core's Interactive
	 */
	public static function available(): bool {
		if ( null !== self::$available_override ) {
			return self::$available_override;
		}

		if ( ! class_exists( WidgetRegistry::class ) ) {
			return false;
		}

		$available = false;
		

		return $available;
	}

	/**
	 * Whether one interactive block's `data` gates completion.
	 *
	 * @param array<string, mixed> $data The block's `data`.
	 */
	public static function is_gated( array $data ): bool {
		if ( true !== ( $data['completes_lesson'] ?? null ) || ! self::available() ) {
			return false;
		}

		$widget = WidgetRegistry::get( is_string( $data['widget'] ?? null ) ? $data['widget'] : '' );

		return null !== $widget && ! empty( $widget['can_complete'] );
	}

	/**
	 * The ids of every gated interactive block in a lesson's stored content.
	 *
	 * @param mixed $content_json The lesson's raw `content_json` column value.
	 * @return list<string>
	 */
	public static function gated_block_ids( $content_json ): array {
		if ( ! is_string( $content_json ) || '' === $content_json || ! self::available() ) {
			return array();
		}

		$content = json_decode( $content_json, true );
		$blocks  = is_array( $content ) && is_array( $content['blocks'] ?? null ) ? $content['blocks'] : array();
		$gated   = array();

		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) || 'interactive' !== ( $block['type'] ?? '' ) ) {
				continue;
			}

			$id   = (string) ( $block['id'] ?? '' );
			$data = is_array( $block['data'] ?? null ) ? $block['data'] : array();
			if ( '' !== $id && self::is_gated( $data ) ) {
				$gated[] = $id;
			}
		}

		return $gated;
	}
}
