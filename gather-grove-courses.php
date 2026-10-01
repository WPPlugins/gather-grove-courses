<?php
/**
 * Plugin Name:       Gather Grove Courses
 * Plugin URI:        https://gathergrove.io/courses
 * Description:       The on-demand learning layer of the Gather Grove studio ecosystem — courses, cohorts, drip release, and the live-class attendance handshake with Gather Grove Booking.
 * Version:           1.40.2
 * Requires at least: 6.9
 * Requires PHP:      8.1
 * Author:            Rob Hewitt / Gather Grove
 * Author URI:        https://gathergrove.io
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       gather-grove-courses
 * Domain Path:       /languages
 * Elementor tested up to: 4.3.2
 *
 *
 * @package GatherGrove\Courses
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

/**
 * Plugin constants.
 *
 * Single source of truth for plugin metadata and filesystem paths. Defined
 * here (not in Plugin.php) so they're available before autoload and during
 * activation/uninstall.
 */
if ( ! defined( 'GATHER_GROVE_COURSES_VERSION' ) ) {
	define( 'GATHER_GROVE_COURSES_VERSION', '1.40.2' );
}
if ( ! defined( 'GATHER_GROVE_COURSES_FILE' ) ) {
	define( 'GATHER_GROVE_COURSES_FILE', __FILE__ );
}
if ( ! defined( 'GATHER_GROVE_COURSES_DIR' ) ) {
	define( 'GATHER_GROVE_COURSES_DIR', plugin_dir_path( __FILE__ ) );
}
if ( ! defined( 'GATHER_GROVE_COURSES_URL' ) ) {
	define( 'GATHER_GROVE_COURSES_URL', plugin_dir_url( __FILE__ ) );
}
if ( ! defined( 'GATHER_GROVE_COURSES_BASENAME' ) ) {
	define( 'GATHER_GROVE_COURSES_BASENAME', plugin_basename( __FILE__ ) );
}


/**
 * Composer autoload.
 *
 * If vendor/autoload.php is missing the plugin shows an admin notice and bails
 * out (rather than fataling). This protects against installing without running
 * `composer install`.
 */
$gather_grove_courses_autoload = GATHER_GROVE_COURSES_DIR . 'vendor/autoload.php';
if ( ! is_readable( $gather_grove_courses_autoload ) ) {
	add_action(
		'admin_notices',
		static function (): void {
			printf(
				'<div class="notice notice-error"><p><strong>%1$s</strong> %2$s</p></div>',
				esc_html__( 'Gather Grove Courses:', 'gather-grove-courses' ),
				wp_kses(
					/* translators: %s: the command to run, as inline code. */
					sprintf( __( 'Required files are missing. Run %s in the plugin directory, or reinstall the plugin.', 'gather-grove-courses' ), '<code>composer install</code>' ),
					array( 'code' => array() )
				)
			);
		}
	);
	return;
}
require_once $gather_grove_courses_autoload;
unset( $gather_grove_courses_autoload );


/**
 * Gather Grove core — offer this plugin's vendored copy to the shared loader.
 *
 * Every Gather Grove plugin ships its own file-copy of core (vendored, like
 * tokens.css). GG_Core_Loader arbitrates at plugins_loaded:0 so the highest
 * Core::VERSION offered across all active GG plugins boots — see ADR 0001. The
 * Admin Shell host comes up from that winning copy; Courses self-registers as a
 * `top_level` consumer module at plugins_loaded:20 (see Admin\ModularBootstrap).
 * Must run at file-load time, before plugins_loaded.
 */
require_once GATHER_GROVE_COURSES_DIR . 'vendor/gather-grove-core/gg-core-loader.php';

// The offered version is a literal, not \GatherGrove\Core\Core::VERSION (ADR
// 0001): core is deliberately NOT Composer-autoloaded (so newest-copy-wins
// holds), so the class isn't loadable here — and a class constant would read
// whichever copy loaded first, collapsing arbitration. Must equal
// vendor/gather-grove-core/src/Core.php::VERSION; re-sync with
// `bash ../gather-grove-core/bin/vendor-core.sh .` and bump together.
GG_Core_Loader::offer(
	'0.70.0',
	GATHER_GROVE_COURSES_DIR . 'vendor/gather-grove-core/bootstrap.php'
);

// Activation-window guard: on a first-ever activation (no other GG plugin
// already active), this file loads after plugins_loaded has fired, so the
// loader's plugins_loaded:0 boot hook never runs — leaving core classes
// unloaded when Activator::activate() runs. Boot the winning copy now. boot()
// is idempotent: a no-op on normal requests where the hook already ran.
if ( did_action( 'plugins_loaded' ) ) {
	GG_Core_Loader::boot();
}

/**
 * Lifecycle hooks.
 *
 * Activator: register capabilities, run migrations, seed defaults, flush rewrites.
 * Deactivator: clear scheduled events, flush rewrites. Never destroys data.
 * Uninstaller: opt-in data destruction (only when the gather_grove_courses_uninstall_data
 * option is on). Never via register_uninstall_hook(), which stores a serialized
 * callback that can become stale.
 */
register_activation_hook( __FILE__, array( \GatherGrove\Courses\Activator::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \GatherGrove\Courses\Deactivator::class, 'deactivate' ) );

/**
 * Bootstrap the plugin.
 *
 * `plugins_loaded` priority 10 (default) is intentional: late enough that
 * sibling plugins (Booking, Communities, Forms) have registered their own
 * hooks, so Courses can discover them and subscribe to their bridge events.
 */
add_action(
	'plugins_loaded',
	static function (): void {
		\GatherGrove\Courses\Plugin::instance()->boot();
	}
);
