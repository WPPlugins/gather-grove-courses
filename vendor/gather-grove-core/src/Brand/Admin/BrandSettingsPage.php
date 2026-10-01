<?php
/**
 * The studio's Brand settings — Gather Grove → Settings → Brand (0.64.0,
 * ADR 0016).
 *
 * The one screen where a studio sets its brand: studio name and logo, a
 * named palette, the Elementor 4 brand Variables (first-run "Adopt my site
 * brand", edit, re-sync), the --gg-* color and font overrides, and a
 * click-to-copy reference of the colors in use. Every Gather Grove plugin
 * reads what this screen writes, so it lives in core: a Forms-only or
 * Courses-only studio can set its brand too.
 *
 * Moved from Booking's `Admin\Settings\BrandSettings` with its storage
 * untouched: the same `gather_grove_style` and `gather_grove_branding`
 * options, the same `gather_grove_brand` settings group, the same
 * `wp_ajax_gather_grove_brand_*` actions and nonce. No migration.
 *
 * Three rules this class keeps (ADR 0016):
 *
 *   1. **Merge, never rebuild** (§4). Two screens write `gather_grove_branding`
 *      (this one; Booking's chart color). Each sanitiser starts from the
 *      STORED value: a key left out of a save is kept, a key submitted blank
 *      is cleared, and a submitted key this class doesn't own survives only
 *      when {@see FILTER_EXTRA_KEY} claims it. A sanitiser that rebuilt the
 *      array would make the other screen silently write-only (the 2026-08-24
 *      settings-group bug).
 *   2. **Stand down for an older Booking** (§6). While Booking still ships
 *      its own `BrandSettings`, it owns this screen and every hook here
 *      stays unregistered — one screen, one `register_setting()`, one handler
 *      per AJAX action.
 *   3. **Tab-only core module** (§7). Registers with placement `settings`,
 *      so it never counts toward R1 and never adds a menu entry.
 *
 * @package GatherGrove\Core\Brand
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Brand\Admin;

use GatherGrove\Core\Admin\Shell\Contract;
use GatherGrove\Core\Admin\Shell\Menu;
use GatherGrove\Core\Brand\ElementorVariables;
use GatherGrove\Core\Brand\Palettes;
use GatherGrove\Core\Brand\Swatches;
use GatherGrove\Core\Core;

defined( 'ABSPATH' ) || exit;

final class BrandSettingsPage {

	/** Shell module id and the Settings tab's `tab=` value. */
	public const MODULE_ID = 'brand';

	public const OPTION_STYLE    = 'gather_grove_style';
	public const OPTION_BRANDING = 'gather_grove_branding';

	/** Shared settings group: both options register under it, so one form saves both. */
	public const SETTINGS_GROUP = 'gather_grove_brand';

	/** The Settings API page id the fields render under. */
	private const FIELDS_PAGE = 'gather-grove-brand';

	/**
	 * Installation-wide flag: the first-run "Adopt my site brand" / palette
	 * choice has been made and the gg-brand-* Variables created.
	 */
	public const INIT_OPTION = 'gather_grove_brand_variables_initialized';

	/** Meta capability, mapped to whichever of {@see capabilities()} the user holds. */
	public const CAPABILITY = 'gather_grove_manage_brand';

	/** Filter: the primitive capabilities that may edit the brand. Any one suffices. */
	public const FILTER_CAPABILITIES = 'gather_grove/brand/capabilities';

	/**
	 * Filter: sanitise a submitted key this screen doesn't own. Return the
	 * clean value to keep it, or null to drop it (the default).
	 *
	 * @see sanitize_extra()
	 */
	public const FILTER_EXTRA_KEY = 'gather_grove/brand/sanitize_extra_key';

	/** While this class exists, an older Booking owns the Brand screen (§6). */
	public const LEGACY_OWNER = 'GatherGrove\\Booking\\Admin\\Settings\\BrandSettings';

	/** The nonce action every AJAX call on this screen carries. */
	private const NONCE_ACTION = 'gather_grove_brand_init';

	public const SCRIPT_HANDLE = 'gg-brand-settings';

	/** Tab order: first on the Settings page. */
	private const ORDER = 10;

	/**
	 * The overridable --gg-* variables (stored in `gather_grove_style`).
	 * `group` routes each field to its section: main (the 5 brand colors with
	 * a Variable), advanced (semantic UI colors), typography (2 font stacks).
	 * Defaults are the canonical gathergrove.io palette (tokens.css) and double
	 * as the color-picker placeholder and reset value.
	 *
	 * Labels and descriptions are translated at read time, in {@see fields()}.
	 *
	 * @var array<string, array{type: string, group: string, fallback: string}>
	 */
	private const FIELDS = array(
		'primary'      => array(
			'type'     => 'color',
			'group'    => 'main',
			'fallback' => '#254032',
		),
		'primary_dark' => array(
			'type'     => 'color',
			'group'    => 'main',
			'fallback' => '#8eb18c',
		),
		'accent'       => array(
			'type'     => 'color',
			'group'    => 'main',
			'fallback' => '#c4a484',
		),
		'background'   => array(
			'type'     => 'color',
			'group'    => 'main',
			'fallback' => '#fefaf7',
		),
		'text'         => array(
			'type'     => 'color',
			'group'    => 'main',
			'fallback' => '#2c2a26',
		),
		'text_light'   => array(
			'type'     => 'color',
			'group'    => 'advanced',
			'fallback' => '#6b675f',
		),
		'border'       => array(
			'type'     => 'color',
			'group'    => 'advanced',
			'fallback' => '#e8e3d8',
		),
		'success'      => array(
			'type'     => 'color',
			'group'    => 'advanced',
			'fallback' => '#4a7c4a',
		),
		'error'        => array(
			'type'     => 'color',
			'group'    => 'advanced',
			'fallback' => '#b04646',
		),
		'warning'      => array(
			'type'     => 'color',
			'group'    => 'advanced',
			'fallback' => '#c98828',
		),
		'font_base'    => array(
			'type'     => 'font',
			'group'    => 'typography',
			'fallback' => '',
		),
		'font_heading' => array(
			'type'     => 'font',
			'group'    => 'typography',
			'fallback' => '',
		),
	);

	/** The `gather_grove_branding` keys this screen owns. */
	private const BRANDING_KEYS = array( 'studio_name', 'studio_logo_id' );

	/**
	 * Whether register_hooks() has run (idempotency + test seam).
	 *
	 * @var bool
	 */
	private static bool $hooked = false;

	/**
	 * Whether Elementor 4 Variables drive the brand on this request.
	 *
	 * @var bool
	 */
	private static bool $variables_active = false;

	/** @var array<string, string> Live Variable values when {@see $variables_active}. */
	private static array $variable_values = array();

	/* ───────────────────────────── Wiring ───────────────────────────── */

	/**
	 * Wire every hook. Called once from core's bootstrap (the winning copy
	 * only). Each callback re-checks {@see stands_down()}, so the decision is
	 * made after every plugin's autoloader is registered.
	 */
	public static function register_hooks(): void {
		if ( self::$hooked ) {
			return;
		}
		self::$hooked = true;

		add_action( 'plugins_loaded', array( self::class, 'register_module' ), Contract::PRIORITY_SIBLINGS_REGISTER );
		add_filter( 'map_meta_cap', array( self::class, 'map_meta_cap' ), 10, 3 );
		add_filter( 'option_page_capability_' . self::SETTINGS_GROUP, array( self::class, 'option_page_capability' ) );
		add_action( 'admin_init', array( self::class, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ), 10, 0 );

		foreach ( array( 'adopt', 'defaults', 'save_variables', 'resync', 'apply_palette' ) as $action ) {
			add_action( 'wp_ajax_gather_grove_brand_' . $action, array( self::class, 'ajax_' . $action ), 10, 0 );
		}
	}

	/**
	 * True while an older Booking still ships its own Brand screen (§6).
	 * Remove after Booking has shipped two minors without the class.
	 */
	public static function stands_down(): bool {
		return class_exists( self::LEGACY_OWNER );
	}

	/**
	 * Register the Brand tab as a core-owned shell module (§7).
	 */
	public static function register_module(): void {
		if ( self::stands_down() ) {
			return;
		}

		do_action( Contract::HOOK_REGISTER_MODULE, self::module() );
	}

	/**
	 * The shell module this screen registers.
	 *
	 * @return array<string, mixed>
	 */
	public static function module(): array {
		return array(
			'id'           => self::MODULE_ID,
			'label'        => static fn(): string => __( 'Brand', 'gather-grove-core' ),
			'version'      => Core::VERSION,
			'capability'   => self::CAPABILITY,
			'placement'    => Contract::PLACEMENT_SETTINGS,
			'order'        => self::ORDER,
			'settings_tab' => array( self::class, 'render_tab' ),
			'description'  => static fn(): string => __( 'Your studio name, logo, colors and fonts, shared by every Gather Grove plugin.', 'gather-grove-core' ),
		);
	}

	/**
	 * The primitive capabilities that may edit the brand. Booking's Team &
	 * Roles grants `gg_manage_settings` to studio managers, so they keep
	 * access; a site without Booking falls back to `manage_options`.
	 *
	 * @return string[]
	 */
	public static function capabilities(): array {
		/**
		 * Capabilities that may edit the studio's brand. Any one suffices.
		 *
		 * @param string[] $caps Default: manage_options, gg_manage_settings.
		 */
		return array_values( array_filter( (array) apply_filters( self::FILTER_CAPABILITIES, array( 'manage_options', 'gg_manage_settings' ) ), 'is_string' ) );
	}

	/**
	 * Map {@see CAPABILITY} to the first primitive capability the user holds.
	 *
	 * @param string[] $caps    Primitive caps WordPress would check.
	 * @param string   $cap     The capability being checked.
	 * @param int      $user_id The user.
	 * @return string[]
	 */
	public static function map_meta_cap( $caps, $cap, $user_id ): array {
		if ( self::CAPABILITY !== $cap ) {
			return (array) $caps;
		}

		foreach ( self::capabilities() as $primitive ) {
			if ( '' !== $primitive && user_can( (int) $user_id, $primitive ) ) {
				return array( $primitive );
			}
		}

		return array( 'do_not_allow' );
	}

	/**
	 * The capability options.php demands to save the group. Without this it
	 * is `manage_options`, and a studio manager who can open the screen
	 * (gg_manage_settings) would be refused on Save.
	 *
	 * @param string $capability The capability WordPress would require.
	 */
	public static function option_page_capability( $capability ): string {
		return self::stands_down() ? (string) $capability : self::CAPABILITY;
	}

	/**
	 * Register both options under the shared group. On every admin request,
	 * not just this screen's: options.php checks the group's allowed options
	 * when the form posts.
	 */
	public static function register_settings(): void {
		if ( self::stands_down() ) {
			return;
		}

		register_setting(
			self::SETTINGS_GROUP,
			self::OPTION_STYLE,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( self::class, 'sanitize_style' ),
				'default'           => array(),
			)
		);

		register_setting(
			self::SETTINGS_GROUP,
			self::OPTION_BRANDING,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( self::class, 'sanitize_branding' ),
				'default'           => array(),
			)
		);
	}

	/**
	 * Scripts and styles for the Settings page, wherever it is parented.
	 * Keyed on `?page=` rather than the hook suffix, which changes with the
	 * parent (Gather Grove, or Settings on a single-plugin site).
	 */
	public static function enqueue(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page check.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( Menu::SLUG_SETTINGS !== $page || self::stands_down() ) {
			return;
		}

		wp_enqueue_media();
		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_style(
			self::SCRIPT_HANDLE,
			Core::asset_url( 'assets/admin/css/gg-brand-settings.css' ),
			array( 'wp-color-picker' ),
			Core::VERSION
		);
		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			Core::asset_url( 'assets/admin/js/gg-brand-settings.js' ),
			array( 'jquery', 'wp-color-picker' ),
			Core::VERSION,
			true
		);
		wp_localize_script(
			self::SCRIPT_HANDLE,
			'ggBrandSettings',
			array(
				'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
				'nonce'         => wp_create_nonce( self::NONCE_ACTION ),
				'pickerPalette' => array_keys( Swatches::earthtone() ),
				'i18n'          => array(
					'working'       => __( 'Creating your brand Variables…', 'gather-grove-core' ),
					'applying'      => __( 'Applying palette…', 'gather-grove-core' ),
					'saving'        => __( 'Saving…', 'gather-grove-core' ),
					'resyncing'     => __( 'Re-syncing from your site…', 'gather-grove-core' ),
					'error'         => __( 'Something went wrong. Please try again.', 'gather-grove-core' ),
					'confirmApply'  => __( 'Apply this palette as your brand? It replaces your current brand colors (you can fine-tune afterward).', 'gather-grove-core' ),
					'confirmResync' => __( 'Replace your brand Variables with the current values from your Elementor site globals? Any overrides below are kept.', 'gather-grove-core' ),
					/* translators: %s: the color value that was copied to the clipboard. */
					'copied'        => __( 'Copied %s to your clipboard', 'gather-grove-core' ),
					'copyFailed'    => __( 'Couldn’t copy — press Ctrl/Cmd-C to copy the highlighted value.', 'gather-grove-core' ),
					'logoTitle'     => __( 'Select studio logo', 'gather-grove-core' ),
					'logoButton'    => __( 'Use this image', 'gather-grove-core' ),
				),
			)
		);
	}

	/* ───────────────────────────── Fields ───────────────────────────── */

	/**
	 * The --gg-* field registry with translated labels. Public for readers
	 * that emit the variables (Booking's front-end injector).
	 *
	 * @return array<string, array{label: string, type: string, group: string, fallback: string, description: string}>
	 */
	public static function fields(): array {
		$copy = array(
			'primary'      => array( __( 'Primary', 'gather-grove-core' ), __( 'Main brand color — buttons, focused borders, link colors.', 'gather-grove-core' ) ),
			'primary_dark' => array( __( 'Secondary', 'gather-grove-core' ), __( 'Secondary brand color — soft fills, accent rules, and the hover/active state of primary.', 'gather-grove-core' ) ),
			'accent'       => array( __( 'Accent', 'gather-grove-core' ), __( 'Highlight color — badges, callouts, alternate emphasis.', 'gather-grove-core' ) ),
			'background'   => array( __( 'Background', 'gather-grove-core' ), __( 'Widget surface background (cards, form wrappers).', 'gather-grove-core' ) ),
			'text'         => array( __( 'Text', 'gather-grove-core' ), __( 'Default body text.', 'gather-grove-core' ) ),
			'text_light'   => array( __( 'Text (Light)', 'gather-grove-core' ), __( 'Muted text — captions, metadata, helper copy.', 'gather-grove-core' ) ),
			'border'       => array( __( 'Border', 'gather-grove-core' ), __( 'Card edges, form input outlines, dividers.', 'gather-grove-core' ) ),
			'success'      => array( __( 'Success', 'gather-grove-core' ), __( 'Confirmation notices, verified badges, "good" states.', 'gather-grove-core' ) ),
			'error'        => array( __( 'Error', 'gather-grove-core' ), __( 'Form errors, cancellation notices, destructive actions.', 'gather-grove-core' ) ),
			'warning'      => array( __( 'Warning', 'gather-grove-core' ), __( 'Capacity warnings, pending states, attention prompts.', 'gather-grove-core' ) ),
			'font_base'    => array( __( 'Body Font', 'gather-grove-core' ), __( 'CSS font-family stack for body copy. Quote multi-word names ("Open Sans", sans-serif).', 'gather-grove-core' ) ),
			'font_heading' => array( __( 'Heading Font', 'gather-grove-core' ), __( 'CSS font-family stack for headings.', 'gather-grove-core' ) ),
		);

		$out = array();
		foreach ( self::FIELDS as $key => $cfg ) {
			$out[ $key ] = array(
				'label'       => $copy[ $key ][0],
				'type'        => $cfg['type'],
				'group'       => $cfg['group'],
				'fallback'    => $cfg['fallback'],
				'description' => $copy[ $key ][1],
			);
		}

		return $out;
	}

	/**
	 * The 7 brand-Variable defaults (gathergrove.io palette). brand_key => CSS value.
	 *
	 * @return array<string, string>
	 */
	public static function default_variable_values(): array {
		return array(
			'primary'      => self::FIELDS['primary']['fallback'],
			'primary_dark' => self::FIELDS['primary_dark']['fallback'],
			'accent'       => self::FIELDS['accent']['fallback'],
			'text'         => self::FIELDS['text']['fallback'],
			'background'   => self::FIELDS['background']['fallback'],
			'font_base'    => 'Montserrat, sans-serif',
			'font_heading' => '"Red Hat Display", sans-serif',
		);
	}

	/** Whether the first-run brand-Variables choice has been made. */
	public static function is_initialized(): bool {
		return (bool) get_option( self::INIT_OPTION, false );
	}

	private static function mark_initialized(): void {
		update_option( self::INIT_OPTION, '1' );
	}

	/* ───────────────────────────── Sanitisers ───────────────────────────── */

	/**
	 * Sanitise `gather_grove_style`. Merges over the stored value (rule 1).
	 * Colors go through sanitize_hex_color (invalid → cleared so the cascade
	 * falls through); fonts through sanitize_text_field, whitespace collapsed.
	 * The `palette` marker is re-derived from the saved colors every time.
	 *
	 * @param mixed $input The submitted value.
	 * @return array<string, mixed>
	 */
	public static function sanitize_style( $input ): array {
		$clean = self::stored( self::OPTION_STYLE );
		if ( ! is_array( $input ) ) {
			return $clean; // Not submitted (another screen posted the group): keep.
		}

		foreach ( self::FIELDS as $key => $cfg ) {
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			unset( $clean[ $key ] );

			$raw = trim( (string) $input[ $key ] );
			if ( '' === $raw ) {
				continue;
			}

			if ( 'color' === $cfg['type'] ) {
				$hex = sanitize_hex_color( $raw );
				if ( is_string( $hex ) && '' !== $hex ) {
					$clean[ $key ] = $hex;
				}
				continue;
			}

			$clean[ $key ] = (string) preg_replace( '/\s+/', ' ', sanitize_text_field( $raw ) );
		}

		$clean = self::sanitize_extra( $clean, $input, array_merge( array_keys( self::FIELDS ), array( 'palette' ) ), self::OPTION_STYLE );

		// Keep the palette marker truthful: stamp the slug only while the
		// saved colors still match a named palette exactly.
		unset( $clean['palette'] );
		$matched = Palettes::match( $clean );
		if ( '' !== $matched ) {
			$clean['palette'] = $matched;
		}

		return $clean;
	}

	/**
	 * Sanitise `gather_grove_branding` (studio name, logo; other screens'
	 * keys such as Booking's chart color pass through {@see FILTER_EXTRA_KEY}).
	 * Merges over the stored value (rule 1).
	 *
	 * @param mixed $input The submitted value.
	 * @return array<string, mixed>
	 */
	public static function sanitize_branding( $input ): array {
		$clean = self::stored( self::OPTION_BRANDING );
		if ( ! is_array( $input ) ) {
			return $clean;
		}

		if ( array_key_exists( 'studio_name', $input ) ) {
			unset( $clean['studio_name'] );
			$name = sanitize_text_field( (string) $input['studio_name'] );
			if ( '' !== $name ) {
				$clean['studio_name'] = $name;
			}
		}

		if ( array_key_exists( 'studio_logo_id', $input ) ) {
			unset( $clean['studio_logo_id'] );
			$logo_id = absint( $input['studio_logo_id'] );
			if ( $logo_id > 0 && wp_attachment_is_image( $logo_id ) ) {
				$clean['studio_logo_id'] = $logo_id;
			}
		}

		return self::sanitize_extra( $clean, $input, self::BRANDING_KEYS, self::OPTION_BRANDING );
	}

	/**
	 * Run every submitted key this screen doesn't own through
	 * {@see FILTER_EXTRA_KEY}. A claimed key is stored as the filter returns
	 * it; an unclaimed one is dropped. Stored keys that weren't submitted
	 * are untouched.
	 *
	 * @param array<string, mixed> $clean  The merged value so far.
	 * @param array<mixed>         $input  The submitted value.
	 * @param string[]             $owned  Keys this screen sanitises itself.
	 * @param string               $option The option being saved.
	 * @return array<string, mixed>
	 */
	private static function sanitize_extra( array $clean, array $input, array $owned, string $option ): array {
		foreach ( $input as $key => $raw ) {
			$key = (string) $key;
			if ( in_array( $key, $owned, true ) ) {
				continue;
			}

			/**
			 * Sanitise a key another screen stores in a brand option. Return
			 * the clean value to keep it; null (the default) drops it. Booking
			 * claims `chart_primary_color` in `gather_grove_branding` here.
			 *
			 * @param mixed|null $value  Null until a screen claims the key.
			 * @param string     $key    The submitted key.
			 * @param mixed      $raw    The submitted value, unsanitised.
			 * @param string     $option The option being saved.
			 */
			$value = apply_filters( self::FILTER_EXTRA_KEY, null, $key, $raw, $option );

			unset( $clean[ $key ] );
			if ( null !== $value && '' !== $value ) {
				$clean[ $key ] = $value;
			}
		}

		return $clean;
	}

	/**
	 * A brand option's stored value, always an array.
	 *
	 * @return array<string, mixed>
	 */
	private static function stored( string $option ): array {
		$value = get_option( $option, array() );
		return is_array( $value ) ? $value : array();
	}

	/* ───────────────────────────── AJAX ───────────────────────────── */

	/** AJAX: "Adopt my site brand" — Elementor site globals over the GG defaults. */
	public static function ajax_adopt(): void {
		self::handle_first_run( true );
	}

	/** AJAX: "Start from Gather Grove defaults". */
	public static function ajax_defaults(): void {
		self::handle_first_run( false );
	}

	private static function handle_first_run( bool $adopt ): void {
		$bridge = self::ajax_guard( true );

		$values = self::default_variable_values();
		if ( $adopt ) {
			// Site globals win where present; background (no Elementor global) keeps the default.
			$values = array_merge( $values, $bridge->read_site_globals() );
		}

		// skip_if_exists — never clobber a Variable the studio already created.
		$result = $bridge->write_all( $values, true );
		self::mark_initialized();

		wp_send_json_success(
			array(
				'written' => $result['written'],
				'failed'  => $result['failed'],
				'message' => esc_html__( 'Brand Variables created.', 'gather-grove-core' ),
			)
		);
	}

	/** AJAX: save the edited Variable values from the steady-state panel. */
	public static function ajax_save_variables(): void {
		$bridge = self::ajax_guard( true );

		// Nonce verified in ajax_guard(); each value is sanitised per its Variable type below.
		$raw    = isset( $_POST['values'] ) && is_array( $_POST['values'] ) ? wp_unslash( $_POST['values'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$values = array();
		foreach ( ElementorVariables::map() as $key => $cfg ) {
			if ( ! isset( $raw[ $key ] ) ) {
				continue;
			}
			$val = (string) $raw[ $key ];
			if ( ElementorVariables::TYPE_COLOR === $cfg['type'] ) {
				$hex = sanitize_hex_color( trim( $val ) );
				if ( is_string( $hex ) && '' !== $hex ) {
					$values[ $key ] = $hex;
				}
			} else {
				$clean = (string) preg_replace( '/\s+/', ' ', sanitize_text_field( $val ) );
				if ( '' !== $clean ) {
					$values[ $key ] = $clean;
				}
			}
		}

		$result = $bridge->write_all( $values, false );
		wp_send_json_success(
			array(
				'written' => $result['written'],
				'message' => esc_html__( 'Brand Variables saved.', 'gather-grove-core' ),
			)
		);
	}

	/** AJAX: rebuild the Variables from the site's current Elementor globals. */
	public static function ajax_resync(): void {
		$bridge = self::ajax_guard( true );

		$values = array_merge( self::default_variable_values(), $bridge->read_site_globals() );
		$result = $bridge->write_all( $values, false );
		wp_send_json_success(
			array(
				'written' => $result['written'],
				'message' => esc_html__( 'Re-synced from your site.', 'gather-grove-core' ),
			)
		);
	}

	/**
	 * AJAX: apply a named palette. Bakes its themed brand + neutral values
	 * into `gather_grove_style` (other stored keys kept) and, where Elementor
	 * 4 Variables exist, syncs the 5 brand colors there too. Semantic colors
	 * and fonts are untouched: palettes theme brand + neutrals only.
	 */
	public static function ajax_apply_palette(): void {
		self::ajax_guard( false );

		$slug = isset( $_POST['palette'] ) ? sanitize_key( wp_unslash( $_POST['palette'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in ajax_guard().
		if ( ! Palettes::exists( $slug ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Unknown palette.', 'gather-grove-core' ) ), 400 );
		}

		$stored = self::stored( self::OPTION_STYLE );
		foreach ( Palettes::colors( $slug ) as $key => $hex ) {
			$stored[ $key ] = $hex;
		}
		$stored['palette'] = $slug;
		update_option( self::OPTION_STYLE, $stored );

		$synced = false;
		$bridge = new ElementorVariables();
		if ( $bridge->is_available() ) {
			$bridge->write_all( Palettes::variable_values( $slug ), false );
			self::mark_initialized();
			$synced = true;
		}

		wp_send_json_success(
			array(
				'palette'          => $slug,
				'synced_variables' => $synced,
				'message'          => esc_html__( 'Palette applied.', 'gather-grove-core' ),
			)
		);
	}

	/**
	 * Nonce + capability for every AJAX action; optionally require Variables.
	 * Ends the request with a JSON error on failure.
	 */
	private static function ajax_guard( bool $needs_variables ): ElementorVariables {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );

		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'You do not have permission to do this.', 'gather-grove-core' ) ), 403 );
		}

		$bridge = new ElementorVariables();
		if ( $needs_variables && ! $bridge->is_available() ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Elementor 4 Variables are not available.', 'gather-grove-core' ) ), 409 );
		}

		return $bridge;
	}

	/* ───────────────────────────── Render ───────────────────────────── */

	/**
	 * The Brand tab body: the brand surface on top (first-run card, Variables
	 * panel or palette picker), then the settings form.
	 */
	public static function render_tab(): void {
		$bridge                 = new ElementorVariables();
		self::$variables_active = $bridge->is_available();
		self::$variable_values  = self::$variables_active ? $bridge->read_all() : array();

		echo '<div class="gg-brand-settings">';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- options.php's post-save flag only.
		if ( isset( $_GET['settings-updated'] ) ) {
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html__( 'Brand saved.', 'gather-grove-core' )
			);
		}

		self::render_top( $bridge );

		self::add_fields();

		echo '<form method="post" action="' . esc_url( admin_url( 'options.php' ) ) . '" class="gg-brand-form">';
		settings_fields( self::SETTINGS_GROUP );
		foreach ( self::sections() as $id => $section ) {
			self::render_section( $id, $section );
		}
		submit_button( __( 'Save brand', 'gather-grove-core' ) );
		echo '</form>';

		echo '</div>';
	}

	/**
	 * The form's sections, in order. With Elementor 4 Variables the --gg-*
	 * fields are optional overrides, collapsed by default; without them they
	 * are the brand editor.
	 *
	 * @return array<string, array{title: string, intro: callable, collapsed?: bool}>
	 */
	private static function sections(): array {
		$sections = array(
			'identity' => array(
				'title' => __( 'Studio identity', 'gather-grove-core' ),
				'intro' => array( self::class, 'render_identity_intro' ),
			),
			'swatches' => array(
				'title' => __( 'Brand color reference', 'gather-grove-core' ),
				'intro' => array( self::class, 'render_swatches' ),
			),
		);

		if ( self::$variables_active ) {
			$sections['overrides'] = array(
				'title'     => __( 'Overrides for Gather Grove plugins', 'gather-grove-core' ),
				'intro'     => array( self::class, 'render_overrides_intro' ),
				'collapsed' => true,
			);
			return $sections;
		}

		$sections['colors']     = array(
			'title' => __( 'Colors', 'gather-grove-core' ),
			'intro' => array( self::class, 'render_colors_intro' ),
		);
		$sections['typography'] = array(
			'title' => __( 'Typography', 'gather-grove-core' ),
			'intro' => array( self::class, 'render_typography_intro' ),
		);
		$sections['advanced']   = array(
			'title' => __( 'Advanced colors', 'gather-grove-core' ),
			'intro' => array( self::class, 'render_advanced_intro' ),
		);

		return $sections;
	}

	/**
	 * Register the Settings API fields against their sections. Done at render
	 * time, not admin_init, so Elementor is only asked about Variables on
	 * this screen.
	 */
	private static function add_fields(): void {
		add_settings_field( 'studio_name', esc_html__( 'Studio name', 'gather-grove-core' ), array( self::class, 'render_studio_name_field' ), self::FIELDS_PAGE, 'identity' );
		add_settings_field( 'studio_logo_id', esc_html__( 'Studio logo', 'gather-grove-core' ), array( self::class, 'render_studio_logo_field' ), self::FIELDS_PAGE, 'identity' );

		foreach ( self::fields() as $key => $cfg ) {
			if ( self::$variables_active ) {
				$section = 'overrides';
			} else {
				$section = match ( $cfg['group'] ) {
					'typography' => 'typography',
					'advanced'   => 'advanced',
					default      => 'colors',
				};
			}

			add_settings_field(
				$key,
				esc_html( $cfg['label'] ),
				static function () use ( $key, $cfg ): void {
					self::render_style_field( $key, $cfg );
				},
				self::FIELDS_PAGE,
				$section
			);
		}
	}

	/**
	 * One section: a heading, its intro, then its fields. A collapsed
	 * section is a native <details>, so no script is needed to fold it.
	 *
	 * @param array{title: string, intro: callable, collapsed?: bool} $section
	 */
	private static function render_section( string $id, array $section ): void {
		$collapsed = ! empty( $section['collapsed'] );

		if ( $collapsed ) {
			echo '<details class="gg-brand-section gg-brand-section--' . esc_attr( $id ) . '">';
			echo '<summary><h2>' . esc_html( $section['title'] ) . '</h2></summary>';
		} else {
			echo '<div class="gg-brand-section gg-brand-section--' . esc_attr( $id ) . '">';
			echo '<h2>' . esc_html( $section['title'] ) . '</h2>';
		}

		call_user_func( $section['intro'] );

		echo '<table class="form-table" role="presentation">';
		do_settings_fields( self::FIELDS_PAGE, $id );
		echo '</table>';

		echo $collapsed ? '</details>' : '</div>';
	}

	/**
	 * The brand surface above the form, by the state of Elementor 4 Variables:
	 * unavailable → palette picker + a note; available and fresh → the
	 * first-run choice; available and set up → the Variables panel + picker.
	 */
	private static function render_top( ElementorVariables $bridge ): void {
		if ( ! self::$variables_active ) {
			self::render_palette_picker( 'standalone' );
			echo '<div class="notice notice-info inline"><p>'
				. esc_html__( 'Brand colors and fonts below are saved as Gather Grove overrides. Activate Elementor 4 (with Variables) to also sync them as site-wide Variables you can reuse across your whole site.', 'gather-grove-core' )
				. '</p></div>';
			return;
		}

		if ( self::is_initialized() ) {
			self::render_variables_panel( $bridge );
			self::render_palette_picker( 'switcher' );
			return;
		}

		echo '<div class="gg-brand-firstrun card">';
		echo '<h2>' . esc_html__( 'Brand for Gather Grove', 'gather-grove-core' ) . '</h2>';
		echo '<p>' . esc_html__( 'Your Gather Grove plugins share one brand. Pick a starting palette below — or adopt your site’s existing brand. Either way you can fine-tune every color and font afterward.', 'gather-grove-core' ) . '</p>';
		self::render_palette_picker( 'firstrun' );
		echo '<div class="gg-brand-firstrun__adopt">';
		echo '<button type="button" class="button button-hero" id="gg-brand-adopt">' . esc_html__( '✨ Adopt my site brand', 'gather-grove-core' ) . '</button>';
		echo '<span class="description">' . esc_html__( 'Uses your existing Elementor global colors and fonts as the starting point instead of a palette.', 'gather-grove-core' ) . '</span>';
		echo '</div>';
		echo '<p id="gg-brand-firstrun-status" class="gg-brand-status" role="status"></p>';
		echo '</div>';
	}

	/**
	 * The named-palette picker (Grove / Stone / River / Hearth).
	 *
	 * @param string $context 'firstrun' (no confirm), 'switcher' or 'standalone'.
	 */
	private static function render_palette_picker( string $context ): void {
		$stored = self::stored( self::OPTION_STYLE );
		$active = Palettes::match( $stored );
		$marker = ( isset( $stored['palette'] ) && Palettes::exists( (string) $stored['palette'] ) ) ? (string) $stored['palette'] : '';

		$swatch_keys = array( 'primary', 'primary_dark', 'accent', 'background', 'text' );
		$wrap_class  = 'firstrun' === $context ? 'gg-brand-palettes' : 'gg-brand-palettes card';

		echo '<div class="' . esc_attr( $wrap_class ) . '">';
		if ( 'firstrun' !== $context ) {
			echo '<h3>' . esc_html__( 'Color theme', 'gather-grove-core' ) . '</h3>';
			echo '<p class="description">' . esc_html__( 'Apply a ready-made Gather Grove palette as your brand starting point. Picking one sets your brand colors; you can still fine-tune any field afterward.', 'gather-grove-core' ) . '</p>';
		}

		echo '<div class="gg-brand-palette-grid" data-gg-context="' . esc_attr( $context ) . '">';
		foreach ( Palettes::all() as $slug => $cfg ) {
			$is_active = ( $slug === $active );
			printf(
				'<button type="button" class="gg-brand-palette-card%1$s" data-gg-palette="%2$s" aria-pressed="%3$s" title="%4$s">',
				$is_active ? ' is-active' : '',
				esc_attr( $slug ),
				$is_active ? 'true' : 'false',
				esc_attr( Palettes::mood( $slug ) )
			);
			echo '<span class="gg-brand-palette-card__head"><strong>' . esc_html( $cfg['label'] ) . '</strong>';
			if ( $is_active ) {
				echo '<span class="gg-brand-palette-card__active">✓ ' . esc_html__( 'Active', 'gather-grove-core' ) . '</span>';
			}
			echo '</span><span class="gg-brand-palette-card__strip">';
			foreach ( $swatch_keys as $sk ) {
				echo '<span style="background:' . esc_attr( (string) ( $cfg['colors'][ $sk ] ?? '#ffffff' ) ) . ';"></span>';
			}
			echo '</span><span class="description gg-brand-palette-card__mood">' . esc_html( $cfg['mood'] ) . '</span>';
			echo '</button>';
		}
		echo '</div>';

		if ( '' !== $marker && '' === $active ) {
			echo '<p class="description">';
			/* translators: %s: palette name, e.g. "Stone". */
			printf( esc_html__( 'Based on the %s palette (customized — your brand colors no longer match the palette exactly).', 'gather-grove-core' ), esc_html( Palettes::label( $marker ) ) );
			echo '</p>';
		}

		echo '<p class="gg-brand-palette-status gg-brand-status" role="status"></p>';
		echo '</div>';
	}

	/**
	 * The steady-state Variables panel: the 7 gg-brand-* Variables, editable,
	 * plus re-sync from the site's Elementor globals.
	 */
	private static function render_variables_panel( ElementorVariables $bridge ): void {
		$values = array_merge( self::default_variable_values(), $bridge->read_all() );
		$fields = self::fields();

		echo '<details class="gg-brand-variables card" id="gg-brand-variables-panel">';
		echo '<summary><strong>' . esc_html__( 'Brand Variables', 'gather-grove-core' ) . '</strong> ';
		foreach ( array( 'primary', 'primary_dark', 'accent', 'text', 'background' ) as $sk ) {
			$sc = (string) ( $values[ $sk ] ?? '' );
			echo '<span class="gg-brand-variables__chip" title="' . esc_attr( $sc ) . '" style="background:' . esc_attr( $sc ) . ';"></span>';
		}
		echo '<span class="description">' . esc_html__( 'synced to Elementor — click to edit', 'gather-grove-core' ) . '</span>';
		echo '</summary><div class="gg-brand-variables__body">';

		echo '<p class="description">' . esc_html__( 'Your brand lives in Elementor 4 Variables — these drive colors and fonts across every Gather Grove plugin. Edit a value and save, or re-pull from your site’s Elementor globals.', 'gather-grove-core' );
		echo ' <button type="button" class="button button-small" id="gg-brand-resync">↻ ' . esc_html__( 'Re-sync from site', 'gather-grove-core' ) . '</button></p>';

		echo '<table class="form-table" role="presentation"><tbody>';
		foreach ( ElementorVariables::map() as $key => $cfg ) {
			$id  = 'gg-brandvar-' . $key;
			$val = (string) ( $values[ $key ] ?? '' );
			echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $fields[ $key ]['label'] ) . '</label></th><td>';
			if ( ElementorVariables::TYPE_COLOR === $cfg['type'] ) {
				printf(
					'<input type="text" id="%1$s" class="gg-brand-color-picker gg-brand-var" data-key="%2$s" data-default-color="%3$s" value="%4$s" />',
					esc_attr( $id ),
					esc_attr( $key ),
					esc_attr( $fields[ $key ]['fallback'] ),
					esc_attr( $val )
				);
			} else {
				printf(
					'<input type="text" id="%1$s" class="regular-text gg-brand-var" data-key="%2$s" value="%3$s" />',
					esc_attr( $id ),
					esc_attr( $key ),
					esc_attr( $val )
				);
			}
			echo ' <code class="gg-brand-variables__label">--' . esc_html( $cfg['label'] ) . '</code></td></tr>';
		}
		echo '</tbody></table>';

		echo '<p><button type="button" class="button button-primary" id="gg-brand-vars-save">' . esc_html__( 'Save brand Variables', 'gather-grove-core' ) . '</button>';
		echo ' <span id="gg-brand-vars-status" class="gg-brand-status" role="status"></span></p>';
		echo '</div></details>';
	}

	/* ───────────────────────── Section intros ───────────────────────── */

	/** Intro: studio identity. */
	public static function render_identity_intro(): void {
		echo '<p>' . esc_html__( 'Your studio name and logo appear in emails, invoices, reports and anywhere else Gather Grove shows your studio.', 'gather-grove-core' ) . '</p>';
	}

	/** Intro: colors (no Elementor 4 Variables). */
	public static function render_colors_intro(): void {
		echo '<p>' . esc_html__( 'Set your brand colors. Blank fields fall through to your Elementor global colors (when Elementor is active) and then to the Gather Grove defaults. Each placeholder shows the current default.', 'gather-grove-core' ) . '</p>';
	}

	/** Intro: typography. */
	public static function render_typography_intro(): void {
		echo '<p>' . esc_html__( 'Optional studio-wide font overrides. Leave blank to inherit your Elementor typography globals. Use a full CSS font-family stack with multi-word names quoted, e.g. "Open Sans", sans-serif.', 'gather-grove-core' ) . '</p>';
	}

	/** Intro: advanced (semantic) colors. */
	public static function render_advanced_intro(): void {
		echo '<p>' . esc_html__( 'Semantic UI colors. Most studios never need to change these — they default to readable success / error / warning conventions. Blank = use the default.', 'gather-grove-core' ) . '</p>';
	}

	/** Intro: the collapsed overrides section (Elementor 4 Variables active). */
	public static function render_overrides_intro(): void {
		if ( self::is_initialized() ) {
			echo '<p>' . esc_html__( 'Optional — most studios never need these. Leave a field blank to use your brand Variable above (its placeholder shows the value you’ll get). Fill one only to pin a color or font for Gather Grove plugins that differs from your site brand.', 'gather-grove-core' ) . '</p>';
			return;
		}
		echo '<p>' . esc_html__( 'Optional. Set up your brand above first. Fill a field here only to pin a color or font for Gather Grove plugins — leave them blank otherwise.', 'gather-grove-core' ) . '</p>';
	}

	/**
	 * A click-to-copy grid of the studio's effective brand colors
	 * (override → Variable → default).
	 */
	public static function render_swatches(): void {
		echo '<p>' . esc_html__( 'Your brand colors currently in use, resolved through your overrides, Variables, and defaults. Click any swatch to copy its hex code.', 'gather-grove-core' ) . '</p>';

		$stored = self::stored( self::OPTION_STYLE );

		echo '<div class="gg-brand-swatches">';
		foreach ( self::fields() as $key => $cfg ) {
			if ( 'color' !== $cfg['type'] ) {
				continue;
			}

			$hex = self::effective_color( $key, $cfg['fallback'], $stored );

			printf(
				'<button type="button" class="gg-brand-swatch" data-gg-copy="%1$s" title="%2$s"><span class="gg-brand-swatch__chip" style="background:%1$s;color:%3$s;">%1$s</span><span class="gg-brand-swatch__meta"><span class="gg-brand-swatch__label">%4$s</span><code class="gg-brand-swatch__var">%5$s</code></span></button>',
				esc_attr( $hex ),
				/* translators: %s: hex color code. */
				esc_attr( sprintf( __( 'Copy %s', 'gather-grove-core' ), $hex ) ),
				esc_attr( self::contrast_text( $hex ) ),
				esc_html( $cfg['label'] ),
				esc_html( '--gg-' . str_replace( '_', '-', $key ) )
			);
		}
		echo '</div>';
		echo '<p class="gg-brand-swatch-status gg-brand-status" role="status" aria-live="polite"></p>';
	}

	/**
	 * A color's effective hex: studio override → Elementor Variable → default.
	 *
	 * @param array<string, mixed> $stored The stored `gather_grove_style`.
	 */
	private static function effective_color( string $key, string $fallback, array $stored ): string {
		$override = trim( (string) ( $stored[ $key ] ?? '' ) );
		if ( '' !== $override ) {
			return $override;
		}

		$variable = (string) ( self::$variable_values[ $key ] ?? '' );
		return '' !== $variable ? $variable : $fallback;
	}

	/**
	 * Black or white text for a background hex (perceived luminance, BT.601).
	 */
	public static function contrast_text( string $hex ): string {
		$hex = ltrim( $hex, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		if ( 6 !== strlen( $hex ) || ! ctype_xdigit( $hex ) ) {
			return '#ffffff';
		}
		$luma = 0.299 * hexdec( substr( $hex, 0, 2 ) ) + 0.587 * hexdec( substr( $hex, 2, 2 ) ) + 0.114 * hexdec( substr( $hex, 4, 2 ) );
		return $luma > 140 ? '#000000' : '#ffffff';
	}

	/* ───────────────────────── Field renderers ───────────────────────── */

	/**
	 * One --gg-* color or font field.
	 *
	 * @param array{label: string, type: string, group: string, fallback: string, description: string} $cfg
	 */
	private static function render_style_field( string $key, array $cfg ): void {
		$stored = self::stored( self::OPTION_STYLE );
		$value  = (string) ( $stored[ $key ] ?? '' );
		$name   = self::OPTION_STYLE . '[' . $key . ']';
		$id     = 'gg_brand_' . $key;

		// With Variables, the placeholder shows the live Variable ("blank = your brand").
		$variable = (string) ( self::$variable_values[ $key ] ?? '' );

		if ( 'color' === $cfg['type'] ) {
			$placeholder = '' !== $variable ? $variable : $cfg['fallback'];
			printf(
				'<input type="text" id="%1$s" name="%2$s" value="%3$s" class="gg-brand-color-picker" data-default-color="%4$s" placeholder="%4$s" />',
				esc_attr( $id ),
				esc_attr( $name ),
				esc_attr( $value ),
				esc_attr( $placeholder )
			);
		} else {
			$placeholder = '' !== $variable ? $variable : __( 'inherit', 'gather-grove-core' );
			printf(
				'<input type="text" id="%1$s" name="%2$s" value="%3$s" class="regular-text" placeholder="%4$s" />',
				esc_attr( $id ),
				esc_attr( $name ),
				esc_attr( $value ),
				esc_attr( $placeholder )
			);
		}

		echo '<p class="description">' . esc_html( $cfg['description'] ) . '</p>';
	}

	/** Field: studio name. */
	public static function render_studio_name_field(): void {
		$branding = self::stored( self::OPTION_BRANDING );

		printf(
			'<input type="text" id="gg_brand_studio_name" name="%1$s" value="%2$s" class="regular-text" placeholder="%3$s" />',
			esc_attr( self::OPTION_BRANDING . '[studio_name]' ),
			esc_attr( sanitize_text_field( (string) ( $branding['studio_name'] ?? '' ) ) ),
			esc_attr( (string) get_bloginfo( 'name' ) )
		);
		echo '<p class="description">' . esc_html__( 'Your studio or business name. Leave blank to fall back to your WordPress site title.', 'gather-grove-core' ) . '</p>';
	}

	/** Field: studio logo (media library picker). */
	public static function render_studio_logo_field(): void {
		$branding = self::stored( self::OPTION_BRANDING );
		$logo_id  = absint( $branding['studio_logo_id'] ?? 0 );
		$logo_url = $logo_id ? wp_get_attachment_image_url( $logo_id, 'medium' ) : '';

		echo '<div id="gg-brand-logo-preview" class="gg-brand-logo-preview">';
		if ( $logo_url ) {
			echo '<img src="' . esc_url( $logo_url ) . '" alt="" />';
		}
		echo '</div>';
		printf(
			'<input type="hidden" id="gg_studio_logo_id" name="%1$s" value="%2$s" />',
			esc_attr( self::OPTION_BRANDING . '[studio_logo_id]' ),
			esc_attr( (string) $logo_id )
		);
		echo '<button type="button" class="button" id="gg-brand-upload-logo">' . esc_html__( 'Select logo', 'gather-grove-core' ) . '</button> ';
		echo '<button type="button" class="button" id="gg-brand-remove-logo"' . ( $logo_id ? '' : ' hidden' ) . '>' . esc_html__( 'Remove', 'gather-grove-core' ) . '</button>';
		echo '<p class="description">' . esc_html__( 'Used in email headers, invoices and report exports. Recommended max height: 80px.', 'gather-grove-core' ) . '</p>';
	}

	/**
	 * Test seam — forget that hooks were registered and the request state.
	 */
	public static function reset(): void {
		self::$hooked           = false;
		self::$variables_active = false;
		self::$variable_values  = array();
	}
}
