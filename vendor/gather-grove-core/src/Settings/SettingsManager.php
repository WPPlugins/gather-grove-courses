<?php
/**
 * Centralised settings access layer.
 *
 * A prefix-bound facade over grouped wp_options: settings are keyed with dot
 * notation `group.field`, and each group maps to a single wp_options row named
 * `{prefix}_{group}`. Obtain a per-plugin instance with {@see for()} — the
 * `{prefix}` is the option-name prefix (e.g. `gather_grove`, `gg_courses`), so
 * each consumer owns its own option namespace and they never collide on a
 * shared site.
 *
 * Consuming plugins should route ALL option access through their bound instance
 * rather than calling get_option()/update_option() directly, so caching,
 * defaults, and key conventions stay in one place.
 *
 * Sanitization/validation stays per-plugin (each settings group registers its
 * own sanitize_callback via the WP Settings API) — this layer is a generic
 * storage facade and does not sanitize on write.
 *
 * Usage:
 *   $settings = SettingsManager::for( 'gather_grove' )->set_defaults( $defaults );
 *   $settings->get( 'booking.cancellation_window_hours' );        // built-in default
 *   $settings->get( 'general.currency', 'USD' );                  // caller default
 *   $settings->set( 'branding.studio_name', 'Sunrise Yoga Studio' );
 *
 * @package GatherGrove\Core\Settings
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Prefix-bound, dot-notation settings access over grouped wp_options. One
 * instance per option-name prefix, cached by {@see for()}.
 */
final class SettingsManager {

	/**
	 * Cached instances keyed by option-name prefix.
	 *
	 * @var array<string, self>
	 */
	private static array $instances = array();

	/**
	 * The option-name prefix this instance is bound to (no trailing underscore).
	 *
	 * @var string
	 */
	private string $prefix;

	/**
	 * Defaults applied when a stored value is absent, keyed by full dot key.
	 *
	 * @var array<string, mixed>
	 */
	private array $defaults = array();

	/**
	 * In-memory cache keyed by option group name.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $cache = array();

	/**
	 * Private — obtain instances through {@see for()}.
	 *
	 * @param string $prefix The option-name prefix (no trailing underscore).
	 */
	private function __construct( string $prefix ) {
		$this->prefix = $prefix;
	}

	/**
	 * The settings facade bound to a plugin's option-name prefix.
	 *
	 * @param string $prefix Option-name prefix, e.g. `gather_grove`, `gg_courses`.
	 *                       A trailing underscore is tolerated and stripped.
	 * @return self
	 */
	public static function for( string $prefix ): self {
		$prefix = rtrim( $prefix, '_' );
		if ( ! isset( self::$instances[ $prefix ] ) ) {
			self::$instances[ $prefix ] = new self( $prefix );
		}
		return self::$instances[ $prefix ];
	}

	/**
	 * Registers defaults (full dot keys → values), merged over any already set.
	 *
	 * Call once at boot. A registered default is returned by {@see get()} when no
	 * stored value exists, before the caller-supplied default.
	 *
	 * @param array<string, mixed> $defaults Map of `group.field` => default value.
	 * @return self
	 */
	public function set_defaults( array $defaults ): self {
		$this->defaults = array_merge( $this->defaults, $defaults );
		return $this;
	}

	/**
	 * Retrieves a setting value.
	 *
	 * Resolution order: stored value (flat field, then deep nested traversal) →
	 * registered default for the full key → caller-supplied default.
	 *
	 * @param string $key     Dot-notation key, e.g. 'booking.cancellation_window_hours'
	 *                        or a nested 'email.templates.booking_confirmed.subject'.
	 * @param mixed  $default Returned when no stored value or registered default exists.
	 * @return mixed
	 */
	public function get( string $key, mixed $default = null ): mixed {
		[ $group, $field ] = $this->parse_key( $key );

		if ( '' === $group ) {
			return $this->defaults[ $key ] ?? $default;
		}

		$options = $this->load_group( $group );

		// Direct flat-key lookup (covers values written by set(), which stores the
		// possibly-dotted field as a flat key).
		if ( array_key_exists( $field, $options ) ) {
			return $options[ $field ];
		}

		// Walk deeper when the field portion contains dots, e.g.
		// email.templates.booking_confirmed.subject →
		// $options['templates']['booking_confirmed']['subject'] (real nested
		// arrays as written by the WP Settings API).
		if ( str_contains( $field, '.' ) ) {
			$cur = $options;
			foreach ( explode( '.', $field ) as $segment ) {
				if ( is_array( $cur ) && array_key_exists( $segment, $cur ) ) {
					$cur = $cur[ $segment ];
				} else {
					$cur = null;
					break;
				}
			}
			if ( null !== $cur ) {
				return $cur;
			}
		}

		// Fall back to a registered default, then the caller-supplied default.
		return $this->defaults[ $key ] ?? $default;
	}

	/**
	 * Persists a setting value.
	 *
	 * The field portion (which may contain dots) is stored as a flat key on the
	 * group option; {@see get()} reads it back flat-first, so set()/get() round-trip.
	 *
	 * @param string $key   Dot-notation key.
	 * @param mixed  $value Value to store.
	 */
	public function set( string $key, mixed $value ): void {
		[ $group, $field ] = $this->parse_key( $key );

		if ( '' === $group ) {
			return;
		}

		$options           = $this->load_group( $group );
		$options[ $field ] = $value;

		$this->cache[ $group ] = $options;

		update_option( $this->option_name( $group ), $options );
	}

	/**
	 * Removes a stored setting value (flat field key) from its group.
	 *
	 * No-op when the value is not present.
	 *
	 * @param string $key Dot-notation key.
	 */
	public function delete( string $key ): void {
		[ $group, $field ] = $this->parse_key( $key );

		if ( '' === $group ) {
			return;
		}

		$options = $this->load_group( $group );

		if ( ! array_key_exists( $field, $options ) ) {
			return;
		}

		unset( $options[ $field ] );

		$this->cache[ $group ] = $options;

		update_option( $this->option_name( $group ), $options );
	}

	/**
	 * Every stored field of a group, as one array (the raw `{prefix}_{group}`
	 * option). Registered defaults are not merged in.
	 *
	 * @param string $group Option group name (without prefix).
	 * @return array<string, mixed>
	 */
	public function group( string $group ): array {
		return '' === $group ? array() : $this->load_group( $group );
	}

	/**
	 * Replaces a whole group in ONE write (0.63.0).
	 *
	 * A settings screen that saves many fields at once would otherwise call
	 * {@see set()} / {@see delete()} per field — one `update_option()` each.
	 * The per-instance cache is updated too, so a read later in the same
	 * request sees the new values.
	 *
	 * @param string               $group  Option group name (without prefix).
	 * @param array<string, mixed> $values The complete new group contents.
	 */
	public function replace_group( string $group, array $values ): void {
		if ( '' === $group ) {
			return;
		}

		$this->cache[ $group ] = $values;

		update_option( $this->option_name( $group ), $values );
	}

	// ---------------------------------------------------------------------------
	// Private helpers
	// ---------------------------------------------------------------------------

	/**
	 * The wp_options name for a group under this instance's prefix.
	 *
	 * @param string $group Option group name (without prefix).
	 * @return string
	 */
	private function option_name( string $group ): string {
		return $this->prefix . '_' . $group;
	}

	/**
	 * Parses a dot-notation key into [ group, field ].
	 *
	 * @param string $key E.g. 'booking.cancellation_window_hours'.
	 * @return array{0: string, 1: string} [ group, field ]; [ '', $key ] when invalid.
	 */
	private function parse_key( string $key ): array {
		$parts = explode( '.', $key, 2 );

		if ( count( $parts ) !== 2 || '' === $parts[0] || '' === $parts[1] ) {
			_doing_it_wrong(
				__METHOD__,
				esc_html(
					sprintf(
						/* translators: %s: invalid settings key */
						__( 'Invalid settings key: "%s". Expected "group.field" format.', 'gather-grove-core' ),
						$key
					)
				),
				'0.18.0'
			);

			return array( '', $key );
		}

		return array( $parts[0], $parts[1] );
	}

	/**
	 * Loads (and caches) all settings for a given group.
	 *
	 * @param string $group Option group name (without prefix).
	 * @return array<string, mixed>
	 */
	private function load_group( string $group ): array {
		if ( ! isset( $this->cache[ $group ] ) ) {
			$stored                = get_option( $this->option_name( $group ), array() );
			$this->cache[ $group ] = is_array( $stored ) ? $stored : array();
		}

		return $this->cache[ $group ];
	}
}
