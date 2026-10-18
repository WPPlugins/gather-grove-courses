<?php
/**
 * Admin Shell — Contract constants.
 *
 * Hook names + lifecycle priorities for the Gather Grove Admin Shell.
 * See ../../../gather-grove-core/docs/admin-shell-contract.md.
 *
 * Phase A: skeleton only. No user-facing change.
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Admin\Shell;

defined( 'ABSPATH' ) || exit;

final class Contract {

	/** Siblings fire this action to register themselves. */
	public const HOOK_REGISTER_MODULE   = 'gather_grove/register_module';

	/** Shell fires this once registration is closed. Payload: Registry instance. */
	public const HOOK_ADMIN_SHELL_READY = 'gather_grove/admin_shell_ready';

	/* ------------------------------------------------------------------
	 * Lifecycle priorities — see admin-shell-contract.md §7.
	 * ------------------------------------------------------------------ */

	/** plugins_loaded priority for sibling registrations. */
	public const PRIORITY_SIBLINGS_REGISTER  = 20;

	/** plugins_loaded priority at which the shell stops accepting registrations. */
	public const PRIORITY_REGISTRATION_CLOSE = 30;

	/** plugins_loaded priority for the admin_shell_ready dispatch. */
	public const PRIORITY_SHELL_READY        = 31;

	/** init priority for shell REST route registration (Phase B). */
	public const PRIORITY_REST_INIT          = 10;

	/** admin_menu priority for the shell menu build (Phase B). */
	public const PRIORITY_ADMIN_MENU         = 9;

	/** wp_dashboard_setup priority for the GG dashboard widget (Phase B). */
	public const PRIORITY_DASHBOARD_SETUP    = 10;

	/** plugins_loaded priority at which core boots the shell host. */
	public const PRIORITY_HOST_BOOT          = 10;

	/* ------------------------------------------------------------------
	 * Module placement values.
	 * ------------------------------------------------------------------ */

	public const PLACEMENT_TOP_LEVEL = 'top_level';
	public const PLACEMENT_SUBMENU   = 'submenu';

	/**
	 * A core-owned, tab-only module (0.64.0, ADR 0016 §7): a Settings tab and
	 * nothing else. No menu entry, no `menu_callback`, and it does not count
	 * toward R1, so a core module can never tip a single-plugin site into the
	 * unified menu. Requires a `settings_tab` callback.
	 */
	public const PLACEMENT_SETTINGS = 'settings';

	/** @var list<string> Allowed values for the placement field. */
	public const VALID_PLACEMENTS = [
		self::PLACEMENT_TOP_LEVEL,
		self::PLACEMENT_SUBMENU,
		self::PLACEMENT_SETTINGS,
	];

	/**
	 * @var list<string> Required keys on every module registration.
	 *                   `menu_callback` is waived for {@see PLACEMENT_SETTINGS}.
	 */
	public const REQUIRED_FIELDS = [
		'id',
		'label',
		'version',
		'capability',
		'placement',
		'menu_callback',
	];

	/** Default value used when a module omits the `order` key. */
	public const DEFAULT_ORDER = 50;

	/**
	 * Resolves a module field that may be given lazily.
	 *
	 * `label` and `description` accept either a plain string or a callable
	 * returning one. The callable form exists because siblings MUST register on
	 * `plugins_loaded` priority 20 (§7) — before `init` — while a translated
	 * string may not be produced until `init` or later. Since WordPress 6.7,
	 * calling `__()` before `init` emits a `_load_textdomain_just_in_time`
	 * `_doing_it_wrong` notice, so a module that translated its label at
	 * registration time warned on every page load.
	 *
	 * Deferring the call to render time (`admin_menu`, which runs well after
	 * `init`) is what makes the translation legal. Plain strings pass through
	 * untouched, so every existing registration keeps working unchanged.
	 *
	 * @param mixed $value Either a string, or a callable returning one.
	 */
	public static function resolve( $value ): string {
		if ( is_string( $value ) ) {
			return $value;
		}

		if ( is_callable( $value ) ) {
			return (string) $value();
		}

		return (string) $value;
	}

	/**
	 * Calls a module's `dashboard_panel` callback (contract §4.3) and returns
	 * its panel array — never what it printed.
	 *
	 * 🚨 The contract has the callback RETURN `{title, metrics, cta}`. Two
	 * modules (Communities < 1.77.1, Pulse < 0.77.1) echoed HTML and returned
	 * void instead, and nothing raised: the cast below made their panel an
	 * empty array, the WordPress Dashboard widget got an empty card, the
	 * echo leaked into the `gather-grove/admin/v1/dashboard` JSON body, and
	 * the Gather Grove Dashboard page printed it outside any card.
	 *
	 * So the call is buffered. Anything printed is discarded — in a REST
	 * response it would corrupt the JSON, and on the Dashboard page it lands
	 * outside the card layout — and reported once through `_doing_it_wrong()`,
	 * naming the module, so the mistake shows in a debug log instead of only
	 * as a blank card.
	 *
	 * @param string   $id       The module id, for the notice.
	 * @param callable $callback The module's dashboard_panel callback.
	 * @return array<string, mixed>
	 */
	public static function call_dashboard_panel( string $id, callable $callback ): array {
		ob_start();

		try {
			$panel = call_user_func( $callback );
		} finally {
			$printed = (string) ob_get_clean();
		}

		if ( '' !== trim( $printed ) && function_exists( '_doing_it_wrong' ) ) {
			_doing_it_wrong(
				esc_html( 'dashboard_panel (' . $id . ')' ),
				esc_html( 'A dashboard_panel callback must return its {title, metrics, cta} array, not print HTML. The printed output was discarded. See admin-shell-contract.md §4.3.' ),
				'0.75.1'
			);
		}

		return is_array( $panel ) ? $panel : array();
	}

	/** Suppress instantiation — constants only. */
	private function __construct() {}
}
