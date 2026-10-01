<?php
/**
 * GG_Core_Loader — version-gated bootstrap selector for gather-grove-core.
 *
 * Each Gather Grove plugin file-copy vendors a complete copy of this package
 * and, at plugin-load time, `require_once`s THIS file then offers its copy:
 *
 *     require_once __DIR__ . '/vendor/gather-grove-core/gg-core-loader.php';
 *     GG_Core_Loader::offer(
 *         '0.2.0',                                    // a LITERAL — this copy's version
 *         __DIR__ . '/vendor/gather-grove-core/bootstrap.php'
 *     );
 *
 * The version MUST be a literal string, never \GatherGrove\Core\Core::VERSION:
 * core is deliberately NOT Composer-autoloaded, so the class isn't loadable at
 * offer-time — and a class constant would resolve to whichever vendored copy
 * loaded first, collapsing the newest-wins arbitration this loader exists to do.
 * Keep the literal equal to the vendored src/Core.php VERSION (each consumer
 * ships a CoreOfferVersionTest guarding exactly that).
 *
 * On `plugins_loaded` the loader requires the HIGHEST offered version's
 * bootstrap exactly once, so the newest bundled copy wins regardless of plugin
 * load order. Modeled on WooCommerce's `ActionScheduler_Versions` (already a
 * dependency of Booking) — the same pattern, scoped to Gather Grove.
 *
 * ─────────────────────────────────────────────────────────────────────────
 * FROZEN API. The FIRST copy of this file to load defines the class; every
 * other copy reuses it (the class_exists guard below). Whichever loader is
 * defined first is the one that runs — so this file's public signature is
 * APPEND-ONLY FOREVER. Never rename or change the parameters of offer() /
 * boot() / active_version() / offered_versions(). New behaviour = a new
 * method; the existing ones never change. (See ADR 0001.)
 * ─────────────────────────────────────────────────────────────────────────
 *
 * @package GatherGrove\Core
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'GG_Core_Loader', false ) ) {

	/**
	 * Selects and boots the newest vendored gather-grove-core copy present.
	 */
	final class GG_Core_Loader {

		/**
		 * Offered copies, keyed by version string => absolute bootstrap path.
		 *
		 * @var array<string, string>
		 */
		private static $offers = array();

		/**
		 * Whether the plugins_loaded boot hook has been registered.
		 *
		 * @var bool
		 */
		private static $hooked = false;

		/**
		 * Whether boot() has already run (it runs once).
		 *
		 * @var bool
		 */
		private static $booted = false;

		/**
		 * The version that won arbitration and was booted (null until boot).
		 *
		 * @var string|null
		 */
		private static $active_version = null;

		/**
		 * Register a vendored gather-grove-core copy as a boot candidate.
		 *
		 * Safe to call from every plugin that vendors core — the highest
		 * version offered is the one that boots. Called at plugin-load time,
		 * before plugins_loaded fires.
		 *
		 * @param string $version   Semantic version of this copy (Core::VERSION).
		 * @param string $bootstrap Absolute path to this copy's bootstrap.php.
		 * @return void
		 */
		public static function offer( $version, $bootstrap ) {
			// First registrant for a given version wins — identical versions
			// are identical code, so the path choice is immaterial.
			if ( ! isset( self::$offers[ (string) $version ] ) ) {
				self::$offers[ (string) $version ] = (string) $bootstrap;
			}

			// An offer made AFTER plugins_loaded has fired — a sibling's
			// activation hook including its copy during activate_plugin(),
			// say — would register a hook that never runs, and core would
			// never boot in that request. Boot now instead; boot() is
			// idempotent, so an offer arriving after the winner booted is
			// simply recorded.
			if ( function_exists( 'did_action' ) && did_action( 'plugins_loaded' ) ) {
				self::boot();
				return;
			}

			if ( ! self::$hooked && function_exists( 'add_action' ) ) {
				self::$hooked = true;
				// Boot at plugins_loaded:0 — before the admin-shell host boots
				// (priority 10) and before consumers register modules (20).
				add_action( 'plugins_loaded', array( __CLASS__, 'boot' ), 0 );
			}
		}

		/**
		 * Require the highest-offered copy's bootstrap exactly once.
		 *
		 * Public so it can be called directly in a non-WordPress test context
		 * (where no plugins_loaded hook exists). Idempotent.
		 *
		 * @return void
		 */
		public static function boot() {
			if ( self::$booted || array() === self::$offers ) {
				return;
			}
			self::$booted = true;

			// Ascending semantic order — the last key is the highest version.
			uksort( self::$offers, 'version_compare' );
			$version = array_key_last( self::$offers );

			self::$active_version = $version;
			require_once self::$offers[ $version ];
		}

		/**
		 * The version that won arbitration, or null before boot().
		 *
		 * @return string|null
		 */
		public static function active_version() {
			return self::$active_version;
		}

		/**
		 * Every offered version (diagnostics / tests).
		 *
		 * @return string[]
		 */
		public static function offered_versions() {
			return array_keys( self::$offers );
		}
	}
}
