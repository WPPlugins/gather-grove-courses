<?php
/**
 * Shortcode tags that render nothing when their feature is not available.
 *
 * @package GatherGrove\Courses\Frontend
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * Registers shortcode tags this build does not otherwise provide, rendering
 * an empty string (1.39.1).
 *
 * A page that holds `[gather_grove_courses_certificates]` keeps it in its
 * content whichever edition of the plugin is running. Where certificates are
 * not available, WordPress would print the raw tag; registering it quietly
 * keeps the page clean instead.
 *
 * Wired only where the feature is absent ({@see \GatherGrove\Courses\Plugin}),
 * and guarded with `shortcode_exists()` so a real handler registered first
 * always wins. The tag is a literal here on purpose: this class must never
 * reference the class that owns the real handler.
 */
final class QuietShortcodes {

	/**
	 * The quiet tags.
	 */
	public const TAGS = array( 'gather_grove_courses_certificates' );

	/**
	 * Register every quiet tag that nothing else has claimed.
	 */
	public static function register(): void {
		foreach ( self::TAGS as $tag ) {
			if ( ! shortcode_exists( $tag ) ) {
				add_shortcode( $tag, array( self::class, 'render' ) );
			}
		}
	}

	/**
	 * Render nothing.
	 *
	 * @return string Always ''.
	 */
	public static function render(): string {
		return '';
	}
}
