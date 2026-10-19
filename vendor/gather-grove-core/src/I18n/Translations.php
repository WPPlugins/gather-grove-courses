<?php
/**
 * Loads core's own translations — the `gather-grove-core` text domain.
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core\I18n;

use GatherGrove\Core\Core;

defined( 'ABSPATH' ) || exit;

/**
 * The `gather-grove-core` text domain loader (0.83.0).
 *
 * Core's ~780 `__()`-family calls (portal shell, mail, PWA, player, reports,
 * site identity, member deletion, interactive…) all name `gather-grove-core`,
 * but until 0.83.0 nothing ever loaded that domain, so every one of them
 * rendered English on every site whatever its language.
 *
 * **Why `load_textdomain()` and not `load_plugin_textdomain()`.** Core is a
 * library vendored into each plugin, not a plugin — it has no header, no
 * WordPress.org project and therefore no translate.wordpress.org language
 * pack. WordPress will never fetch `gather-grove-core-*.mo` on its own, so
 * the translations ship inside core (`languages/`) and core loads them.
 * `load_plugin_textdomain()` is the call Plugin Check discourages in wp.org
 * plugins (WordPress loads a hosted plugin's own domain automatically since
 * 4.6); that reasoning does not reach a domain wp.org does not host, and this
 * class does not call it. ecosystem-conventions §8.1.
 *
 * **Language packs still win.** A file a site placed (or a future pack put)
 * at `wp-content/languages/plugins/gather-grove-core-{locale}.mo` is tried
 * first, and if anything already loaded the domain this does nothing.
 *
 * **Timing.** `init` priority 1, never earlier: WordPress 6.7+ reports
 * translations loaded before `init` (`_load_textdomain_just_in_time`). A
 * string translated before then stays English for that request — the
 * lazy-label rule in admin-shell-contract.md §3.1 is the fix for those.
 *
 * **Only the winning copy loads.** This is wired from bootstrap.php, which
 * only the copy GG_Core_Loader selected ever runs, and it reads that copy's
 * directory through Core::dir(). Five plugins vendoring core load ONE file:
 * the newest core's, whose strings match the code actually running.
 *
 * @since 0.83.0
 */
final class Translations {

	/** Core's text domain. */
	public const DOMAIN = 'gather-grove-core';

	/** The `init` priority the domain loads at. */
	public const PRIORITY = 1;

	private function __construct() {}

	/**
	 * Wire the loader.
	 *
	 * @return void
	 */
	public static function register_hooks(): void {
		add_action( 'init', array( self::class, 'load' ), self::PRIORITY, 0 );
	}

	/**
	 * `init`: load the domain for the current locale, if nothing has yet.
	 *
	 * @return bool True when a translation file was loaded by this call.
	 */
	public static function load(): bool {
		if ( is_textdomain_loaded( self::DOMAIN ) ) {
			return false;
		}

		$locale = (string) apply_filters( 'plugin_locale', determine_locale(), self::DOMAIN );
		if ( '' === $locale || 'en_US' === $locale ) {
			return false;
		}

		foreach ( self::candidates( $locale ) as $file ) {
			if ( load_textdomain( self::DOMAIN, $file, $locale ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Where a `.mo` for $locale may live, in the order they are tried: the
	 * site's language directory first, then the winning core copy's own.
	 *
	 * @param string $locale A WordPress locale, e.g. `it_IT`.
	 * @return list<string>
	 */
	public static function candidates( string $locale ): array {
		$name  = self::DOMAIN . '-' . $locale . '.mo';
		$files = array();

		if ( defined( 'WP_LANG_DIR' ) ) {
			$files[] = rtrim( (string) WP_LANG_DIR, '/\\' ) . '/plugins/' . $name;
		}

		$files[] = self::dir() . '/' . $name;

		return $files;
	}

	/**
	 * The winning copy's `languages/` directory — also the path handed to
	 * `wp_set_script_translations()` for core's scripts.
	 *
	 * @return string
	 */
	public static function dir(): string {
		return Core::dir() . '/languages';
	}

	/**
	 * Attach core's JavaScript translations to a registered script handle.
	 *
	 * The JSON files are named `gather-grove-core-{locale}-{handle}.json`,
	 * the by-handle name WordPress tries before the md5-of-path one: the md5
	 * name hashes the script's path inside the PLUGIN, and a vendored copy's
	 * path (`vendor/gather-grove-core/assets/…`) is different in every
	 * consumer and in core's own checkout. bin/make-json.sh writes them.
	 *
	 * @param string $handle A registered script handle that declares `wp-i18n`.
	 * @return void
	 */
	public static function script( string $handle ): void {
		if ( function_exists( 'wp_set_script_translations' ) ) {
			wp_set_script_translations( $handle, self::DOMAIN, self::dir() );
		}
	}
}
