<?php
/**
 * The registry plugins fill with interactive widgets.
 *
 * @package GatherGrove\Core\Interactive
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Interactive;

defined( 'ABSPATH' ) || exit;

/**
 * Spec §1.3. A provider registers on `gather_grove/interactive/register`:
 *
 * ```php
 * add_action( 'gather_grove/interactive/register', function ( WidgetRegistry $r ) {
 *     $r->register( 'acme/tuner', array(
 *         'label'        => 'Tuner',           // translated by the provider
 *         'description'  => 'Match the reference pitch.',
 *         'provider'     => 'Acme',
 *         'script'       => 'acme-tuner',      // a handle Acme registered
 *         'style'        => 'acme-widgets',    // optional
 *         'options'      => array( … ),        // OptionSchema types
 *         'can_complete' => true,
 *         'has_state'    => false,
 *         'fallback'     => 'A tuner. Enable JavaScript to use it.',
 *     ) );
 * } );
 * ```
 *
 * 🚨 **Handles, never code.** `script` / `style` name assets the provider
 * registered through the dependency API. The registry accepts no inline JS
 * and no URL, which keeps core clear of hand-written tags (wp.org) and means a
 * widget ships through its own plugin's update path.
 *
 * The action fires once, the first time anything reads the registry, so a
 * provider can hook it any time before a page renders.
 */
final class WidgetRegistry {

	public const HOOK = 'gather_grove/interactive/register';

	/** @var self|null */
	private static $instance = null;

	/** @var bool */
	private static $collecting = false;

	/** @var bool */
	private static $collected = false;

	/** @var array<string, array<string, mixed>> */
	private $widgets = array();

	private function __construct() {
	}

	private static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		if ( ! self::$collected && ! self::$collecting ) {
			self::$collecting = true;
			do_action( self::HOOK, self::$instance );
			self::$collecting = false;
			self::$collected  = true;
		}
		return self::$instance;
	}

	/**
	 * Register a widget. A malformed registration is refused with a
	 * `_doing_it_wrong()` notice and never half-registered.
	 *
	 * @param array<string, mixed> $args
	 */
	public function register( string $slug, array $args ): bool {
		if ( ! Config::valid_slug( $slug ) ) {
			_doing_it_wrong( __METHOD__, esc_html( "Interactive widget slug '{$slug}' is not valid (vendor/name, lowercase letters, digits, hyphens)." ), '0.72.0' );
			return false;
		}

		if ( empty( $args['label'] ) || empty( $args['script'] ) || ! is_string( $args['script'] ) ) {
			_doing_it_wrong( __METHOD__, esc_html( "Interactive widget '{$slug}' needs a label and a registered script handle." ), '0.72.0' );
			return false;
		}

		$options = OptionSchema::normalise_options( $args['options'] ?? array() );
		if ( is_string( $options ) ) {
			_doing_it_wrong( __METHOD__, esc_html( "Interactive widget '{$slug}': {$options}." ), '0.72.0' );
			return false;
		}

		$this->widgets[ $slug ] = array(
			'slug'         => $slug,
			'label'        => (string) $args['label'],
			'description'  => (string) ( $args['description'] ?? '' ),
			'provider'     => (string) ( $args['provider'] ?? '' ),
			'script'       => $args['script'],
			'style'        => isset( $args['style'] ) && is_string( $args['style'] ) ? $args['style'] : '',
			'options'      => $options,
			'can_complete' => ! empty( $args['can_complete'] ),
			'has_state'    => ! empty( $args['has_state'] ),
			'fallback'     => (string) ( $args['fallback'] ?? '' ),
		);

		return true;
	}

	/**
	 * Remove a widget (a provider withdrawing one of its own, or a site
	 * hiding a built-in).
	 */
	public function unregister( string $slug ): void {
		unset( $this->widgets[ $slug ] );
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function get( string $slug ): ?array {
		return self::instance()->widgets[ $slug ] ?? null;
	}

	public static function has( string $slug ): bool {
		return null !== self::get( $slug );
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	public static function all(): array {
		return self::instance()->widgets;
	}

	/**
	 * What a builder needs to list widgets and generate their settings form:
	 * everything except the asset handles.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function for_builder(): array {
		$out = array();
		foreach ( self::all() as $widget ) {
			$out[] = array(
				'slug'         => $widget['slug'],
				'label'        => $widget['label'],
				'description'  => $widget['description'],
				'provider'     => $widget['provider'],
				'options'      => $widget['options'],
				'can_complete' => $widget['can_complete'],
			);
		}
		usort( $out, static fn ( $a, $b ): int => strcasecmp( $a['label'], $b['label'] ) );
		return $out;
	}

	/**
	 * Test seam: forget every registration and let the hook fire again.
	 */
	public static function reset(): void {
		self::$instance   = null;
		self::$collected  = false;
		self::$collecting = false;
	}
}
