<?php
/**
 * Sanitizing a widget's stored config — the one entry point hosts call.
 *
 * @package GatherGrove\Core\Interactive
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Interactive;

defined( 'ABSPATH' ) || exit;

/**
 * Spec §1.2. A host (Courses' lesson sanitizer, the shortcode) hands this the
 * slug and whatever config arrived, and stores what comes back.
 *
 * - **Registered widget:** every key is checked against the widget's options;
 *   unknown keys are dropped.
 * - **Unregistered widget** (its plugin is deactivated): only the shape and
 *   size rules apply and the config is otherwise kept, so reactivating the
 *   plugin restores the block intact. Strings go through `wp_kses_post`, the
 *   widest rule any option type allows, so an `html` value survives and a
 *   `text` value is narrowed again on the next save after reactivation.
 *
 * 🚨 `sanitize()` returns **null** when the config is over the size cap. The
 * host drops the block rather than storing a truncated config that would
 * render as something the author never wrote.
 */
final class Config {

	public const MAX_KEYS  = 32;
	public const MAX_BYTES = 32768;

	private function __construct() {
	}

	/**
	 * `vendor/name` or `name`: lowercase letters, digits and hyphens.
	 */
	public static function valid_slug( string $slug ): bool {
		return 1 === preg_match( '/^[a-z0-9][a-z0-9-]{1,62}(\/[a-z0-9][a-z0-9-]{1,62})?$/', $slug );
	}

	/**
	 * @param mixed $raw The incoming config (array or JSON-decoded object).
	 * @return array<string, mixed>|null Null when over the size cap.
	 */
	public static function sanitize( string $slug, $raw ): ?array {
		if ( is_object( $raw ) ) {
			$raw = json_decode( (string) wp_json_encode( $raw ), true );
		}
		if ( ! is_array( $raw ) ) {
			$raw = array();
		}

		$widget = WidgetRegistry::get( $slug );
		$clean  = null !== $widget
			? self::sanitize_registered( $raw, $widget['options'] )
			: self::sanitize_unregistered( $raw );

		return self::fits( $clean ) ? $clean : null;
	}

	/**
	 * @param array<mixed>                        $raw
	 * @param array<string, array<string, mixed>> $options
	 * @return array<string, mixed>
	 */
	public static function sanitize_registered( array $raw, array $options ): array {
		$out = array();
		foreach ( $options as $key => $option ) {
			if ( ! array_key_exists( $key, $raw ) ) {
				continue;
			}
			$value = OptionSchema::sanitize_value( $raw[ $key ], $option );
			if ( null !== $value ) {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}

	/**
	 * Shape rules only: ≤ 32 keys; scalars, flat lists of scalars, or lists of
	 * flat rows of scalars.
	 *
	 * @param array<mixed> $raw
	 * @return array<string, mixed>
	 */
	public static function sanitize_unregistered( array $raw ): array {
		$out = array();
		foreach ( $raw as $key => $value ) {
			if ( count( $out ) >= self::MAX_KEYS ) {
				break;
			}
			if ( ! is_string( $key ) || ! OptionSchema::valid_key( $key ) ) {
				continue;
			}
			if ( is_array( $value ) ) {
				$list = array();
				foreach ( array_values( $value ) as $item ) {
					if ( count( $list ) >= OptionSchema::MAX_ITEMS ) {
						break;
					}
					if ( is_array( $item ) ) {
						$row = array();
						foreach ( $item as $fkey => $fval ) {
							if ( is_string( $fkey ) && OptionSchema::valid_key( $fkey ) && ( is_scalar( $fval ) ) ) {
								$row[ $fkey ] = self::scalar( $fval );
							}
						}
						$list[] = $row;
					} elseif ( is_scalar( $item ) ) {
						$list[] = self::scalar( $item );
					}
				}
				$out[ $key ] = $list;
			} elseif ( is_scalar( $value ) ) {
				$out[ $key ] = self::scalar( $value );
			}
		}
		return $out;
	}

	/**
	 * The registered defaults under the stored config, for rendering.
	 *
	 * @param array<string, mixed>                $config
	 * @param array<string, array<string, mixed>> $options
	 * @return array<string, mixed>
	 */
	public static function with_defaults( array $config, array $options ): array {
		foreach ( $options as $key => $option ) {
			if ( ! array_key_exists( $key, $config ) && array_key_exists( 'default', $option ) ) {
				$config[ $key ] = $option['default'];
			}
		}
		return $config;
	}

	/**
	 * @param array<string, mixed> $config
	 */
	public static function fits( array $config ): bool {
		return strlen( (string) wp_json_encode( $config ) ) <= self::MAX_BYTES;
	}

	/**
	 * @param bool|int|float|string $value
	 * @return bool|int|float|string
	 */
	private static function scalar( $value ) {
		if ( is_string( $value ) ) {
			return wp_kses_post( $value );
		}
		if ( is_float( $value ) && ! is_finite( $value ) ) {
			return 0;
		}
		return $value;
	}
}
