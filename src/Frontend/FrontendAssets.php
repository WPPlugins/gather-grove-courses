<?php
/**
 * Shared front-end asset helper.
 *
 * @package GatherGrove\Courses\Frontend
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Frontend;

use GatherGrove\Core\Brand\StyleBridge;

/**
 * Ensures the design-token :root + studio brand cascade is enqueued on the front
 * end, once, regardless of how many Courses surfaces (player, library) render on
 * a page. The tier-3 tokens come from `assets/css/tokens/tokens.css`; the tier-1
 * studio overrides are inlined after via the shared {@see StyleBridge} (§7) so
 * they win. Mirrors the admin cascade in `Admin\Menu`.
 *
 * Surface stylesheets (`player.css`, `library.css`) declare the returned handle
 * as a dependency so they always load after the tokens.
 */
final class FrontendAssets {

	/**
	 * The tokens style handle — the dependency every Courses front-end style
	 * declares.
	 */
	public const TOKENS_HANDLE = 'gather-grove-courses-tokens';

	public function __construct( private readonly StyleBridge $style_bridge ) {}

	/**
	 * Enqueue the token cascade if not already enqueued, and return its handle.
	 * Idempotent — safe to call from every surface that renders.
	 *
	 * ⚠ **The guard is REGISTERED, not merely enqueued, and the difference is
	 * load-bearing.** Callers use the returned handle to hang inline styles on
	 * (`wp_add_inline_style`), and that silently no-ops when the handle is not
	 * *registered*. The two states can diverge — `wp_deregister_style()` drops
	 * a handle from the registry without removing it from the queue — so a
	 * short-circuit on "enqueued" alone can hand back a handle that swallows
	 * every rule attached to it, with no error anywhere.
	 *
	 * That is the same failure family as slice S4: styling that vanishes
	 * quietly reads as a CSS bug and is hunted for in the wrong file.
	 */
	public function ensure_tokens(): string {
		if ( wp_style_is( self::TOKENS_HANDLE, 'registered' ) ) {
			// Re-enqueue is a no-op when it is already queued, and the repair
			// when it is registered but was dequeued by something else.
			wp_enqueue_style( self::TOKENS_HANDLE );

			return self::TOKENS_HANDLE;
		}

		wp_enqueue_style(
			self::TOKENS_HANDLE,
			GATHER_GROVE_COURSES_URL . 'assets/css/tokens/tokens.css',
			array(),
			GATHER_GROVE_COURSES_VERSION
		);

		$studio_overrides = $this->style_bridge->inline_css();
		if ( '' !== $studio_overrides ) {
			wp_add_inline_style( self::TOKENS_HANDLE, wp_strip_all_tags( $studio_overrides ) );
		}

		return self::TOKENS_HANDLE;
	}
}
