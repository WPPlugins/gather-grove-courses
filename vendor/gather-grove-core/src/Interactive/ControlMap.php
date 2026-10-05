<?php
/**
 * Between a widget's option schema and a page builder's controls.
 *
 * @package GatherGrove\Core\Interactive
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Interactive;

defined( 'ABSPATH' ) || exit;

/**
 * Spec §7.2 (decision 4). The Elementor widget shows one set of controls per
 * registered widget, each visible only while that widget is chosen, so every
 * control id carries the widget slug: `gts/saturation-explorer` + `drive` →
 * `gts_saturation_explorer__drive`.
 *
 * {@see self::config_from_settings()} turns the saved settings back into the
 * raw config a host stores, which {@see Config::sanitize()} then validates.
 * Pure, so the shape of the conversion is unit-tested without Elementor.
 */
final class ControlMap {

	private function __construct() {
	}

	/**
	 * The control id for one option of one widget.
	 */
	public static function control_id( string $slug, string $key ): string {
		return str_replace( array( '/', '-' ), '_', $slug ) . '__' . $key;
	}

	/**
	 * Saved builder settings → the raw config for one widget.
	 *
	 * Elementor stores a switcher as `'yes'` / `''`, media as
	 * `{ id, url }`, and a repeater as rows that also carry an `_id`.
	 *
	 * @param array<string, mixed>                $settings All the element's settings.
	 * @param array<string, array<string, mixed>> $options  The widget's normalised options.
	 * @return array<string, mixed>
	 */
	public static function config_from_settings( string $slug, array $settings, array $options ): array {
		$config = array();
		foreach ( $options as $key => $option ) {
			$id = self::control_id( $slug, $key );
			if ( ! array_key_exists( $id, $settings ) ) {
				continue;
			}
			$value = self::value( $settings[ $id ], $option );
			if ( null !== $value ) {
				$config[ $key ] = $value;
			}
		}
		return $config;
	}

	/**
	 * @param mixed                $raw
	 * @param array<string, mixed> $option
	 * @return mixed
	 */
	private static function value( $raw, array $option ) {
		switch ( $option['type'] ) {
			case 'bool':
				return 'yes' === $raw || true === $raw;

			case 'attachment':
				$id = is_array( $raw ) ? (int) ( $raw['id'] ?? 0 ) : (int) $raw;
				return $id > 0 ? $id : null;

			case 'number':
				if ( is_array( $raw ) ) {
					$raw = $raw['size'] ?? null; // A slider control.
				}
				return ( null === $raw || '' === $raw ) ? null : $raw;

			case 'items':
				if ( ! is_array( $raw ) ) {
					return null;
				}
				$rows = array();
				foreach ( $raw as $row ) {
					if ( ! is_array( $row ) ) {
						continue;
					}
					$clean = array();
					foreach ( $option['fields'] as $fkey => $field ) {
						if ( array_key_exists( $fkey, $row ) ) {
							$value = self::value( $row[ $fkey ], $field );
							if ( null !== $value ) {
								$clean[ $fkey ] = $value;
							}
						}
					}
					$rows[] = $clean;
				}
				return $rows;

			default:
				return is_scalar( $raw ) ? $raw : null;
		}
	}
}
