<?php
/**
 * Markdown → HTML conversion for lesson text blocks.
 *
 * @package GatherGrove\Courses\Lessons
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Lessons;

use GatherGrove\Courses\Vendor\Parsedown;

/**
 * Thin wrapper around the vendored Parsedown (lib/parsedown — single-file,
 * MIT) so the rest of the plugin never touches the library directly.
 *
 * Our copy lives in its own namespace (`GatherGrove\Courses\Vendor`), so
 * another plugin's global `Parsedown` never stands in for it and ours never
 * stands in for theirs. The `class_exists()` check below asks about OUR class
 * only; lib/ is not on the Composer autoloader, hence the `require_once`.
 *
 * Security posture: Parsedown runs in **safe mode** (raw HTML in the Markdown
 * is escaped, unsafe link schemes like `javascript:` are neutralized), and the
 * caller ({@see LessonContentSanitizer}) passes the converted output through
 * the SAME `wp_kses_post` path every authored HTML body already goes through.
 * Markdown is therefore never a way to store markup that raw HTML authoring
 * could not — defense in depth, two independent layers.
 */
final class MarkdownConverter {

	/**
	 * Convert Markdown source to HTML. The output is NOT yet kses-filtered —
	 * callers must run it through the same rich-text sanitization as authored
	 * HTML before storing or echoing it.
	 */
	public function to_html( string $markdown ): string {
		if ( '' === trim( $markdown ) ) {
			return '';
		}

		return $this->parsedown()->text( $markdown );
	}

	/**
	 * Lazily load the vendored library — Parsedown is only pulled into memory
	 * when a Markdown block is actually converted (save-time, not render-time).
	 */
	private function parsedown(): Parsedown {
		if ( ! class_exists( Parsedown::class ) ) {
			require_once dirname( __DIR__, 2 ) . '/lib/parsedown/Parsedown.php';
		}

		$parsedown = new Parsedown();
		$parsedown->setSafeMode( true );

		return $parsedown;
	}
}
