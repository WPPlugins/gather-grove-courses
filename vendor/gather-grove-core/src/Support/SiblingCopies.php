<?php
/**
 * Finds a core class in a sibling plugin's copy of core when the winning copy
 * doesn't carry it (0.89.0).
 *
 * 🚨 Why: a plugin's WordPress.org build deletes some folders from its copy
 * of core (`EXCLUDED_DIRS` in tooling/check-free-vocabulary.php). The loader
 * boots the HIGHEST offered copy, so when that copy came from such a build,
 * every sibling plugin that needs a deleted class fataled on "not found": the
 * whole site, wp-login included. HVIA went down 2026-10-19 when Notion Sync
 * 0.54.0's wp.org build (core 0.86.0) out-versioned the copies of the other
 * Gather Grove plugins on the site.
 *
 * Safe because core is append-only: a class is never removed from a newer
 * version, so the newest copy lacks a class only when a build deleted it, and
 * any sibling copy that has the file holds the same declaration.
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Support;

defined( 'ABSPATH' ) || exit;

final class SiblingCopies {

	/**
	 * Where to look: the plugin directories WordPress loads from.
	 *
	 * @return string[]
	 */
	public static function roots(): array {
		$roots = array();
		if ( defined( 'WP_PLUGIN_DIR' ) ) {
			$roots[] = (string) WP_PLUGIN_DIR;
		}
		if ( defined( 'WPMU_PLUGIN_DIR' ) ) {
			$roots[] = (string) WPMU_PLUGIN_DIR;
		}
		return $roots;
	}

	/**
	 * The file in a sibling copy of core that declares `$relative`, or null.
	 *
	 * @param string   $relative Class name relative to `GatherGrove\Core\`,
	 *                           e.g. `Site\KeyCanary`.
	 * @param string[] $roots    Plugin directories to search.
	 */
	public static function locate( string $relative, array $roots ): ?string {
		// Class names only: nothing that could walk out of src/.
		if ( 1 !== preg_match( '/^[A-Za-z0-9_]+(\\\\[A-Za-z0-9_]+)*$/', $relative ) ) {
			return null;
		}

		$tail = 'src/' . str_replace( '\\', '/', $relative ) . '.php';

		foreach ( $roots as $root ) {
			$root = rtrim( $root, '/\\' );
			if ( '' === $root ) {
				continue;
			}
			$candidates = array_merge(
				glob( $root . '/*/vendor/gather-grove-core/' . $tail ) ?: array(),
				glob( $root . '/gather-grove-core/' . $tail ) ?: array()
			);
			sort( $candidates );
			foreach ( $candidates as $file ) {
				if ( is_file( $file ) ) {
					return $file;
				}
			}
		}

		return null;
	}
}
