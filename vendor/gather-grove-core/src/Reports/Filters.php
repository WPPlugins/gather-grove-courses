<?php
/**
 * Validation for a section's own filters (reports-hub spec §4.5).
 *
 * @package GatherGrove\Core\Reports
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Reports;

defined( 'ABSPATH' ) || exit;

/**
 * A section declares `[ key, label, type, options ]`; this checks a request's
 * values against that declaration so a `data` callback only ever sees a value
 * it offered. An unknown key, or a value outside the options, is refused.
 */
final class Filters {

	private function __construct() {
	}

	/**
	 * The options a select or multiselect filter offers: value => label.
	 * A callable that throws or returns garbage offers nothing.
	 *
	 * @param array<string, mixed> $filter A normalised filter declaration.
	 * @return array<string, string>
	 */
	public static function options( array $filter ): array {
		$callback = $filter['options'] ?? null;
		if ( ! is_callable( $callback ) ) {
			return array();
		}

		try {
			$options = call_user_func( $callback );
		} catch ( \Throwable $e ) {
			unset( $e );
			return array();
		}

		if ( ! is_array( $options ) ) {
			return array();
		}

		$out = array();
		foreach ( $options as $value => $label ) {
			if ( is_scalar( $label ) ) {
				$out[ (string) $value ] = (string) $label;
			}
		}

		return $out;
	}

	/**
	 * Validate raw values against declarations.
	 *
	 * Empty values (an unset select, an empty multiselect) are simply absent.
	 *
	 * @param array<string, array<string, mixed>> $declared The section's filters.
	 * @param mixed                               $raw      The request's `filters` value.
	 * @return array{0: array<string, mixed>, 1: list<string>} [ clean, problems ].
	 */
	public static function validate( array $declared, $raw ): array {
		if ( null === $raw || '' === $raw ) {
			return array( array(), array() );
		}
		if ( ! is_array( $raw ) ) {
			return array( array(), array( 'filters' ) );
		}

		$clean  = array();
		$errors = array();

		foreach ( $raw as $key => $value ) {
			$key = (string) $key;
			if ( ! isset( $declared[ $key ] ) ) {
				$errors[] = 'filters.' . $key;
				continue;
			}

			$filter = $declared[ $key ];

			if ( 'boolean' === $filter['type'] ) {
				$bool = self::boolean( $value );
				if ( null === $bool ) {
					$errors[] = 'filters.' . $key;
				} elseif ( $bool ) {
					$clean[ $key ] = true;
				}
				continue;
			}

			$options = self::options( $filter );

			if ( 'multiselect' === $filter['type'] ) {
				$values = is_array( $value ) ? $value : ( '' === $value ? array() : array( $value ) );
				$kept   = array();
				foreach ( $values as $one ) {
					if ( is_scalar( $one ) && array_key_exists( (string) $one, $options ) ) {
						$kept[] = (string) $one;
					} else {
						$errors[] = 'filters.' . $key;
					}
				}
				if ( array() !== $kept ) {
					$kept = array_values( array_unique( $kept ) );
					sort( $kept );
					$clean[ $key ] = $kept;
				}
				continue;
			}

			// select.
			if ( '' === $value || null === $value ) {
				continue;
			}
			if ( is_scalar( $value ) && array_key_exists( (string) $value, $options ) ) {
				$clean[ $key ] = (string) $value;
			} else {
				$errors[] = 'filters.' . $key;
			}
		}

		ksort( $clean );

		return array( $clean, array_values( array_unique( $errors ) ) );
	}

	/**
	 * A request boolean: true / false, or null when it is neither.
	 *
	 * @param mixed $value The raw value.
	 */
	private static function boolean( $value ): ?bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( in_array( $value, array( 1, '1', 'true', 'on', 'yes' ), true ) ) {
			return true;
		}
		if ( in_array( $value, array( 0, '0', 'false', 'off', 'no', '' ), true ) ) {
			return false;
		}

		return null;
	}
}
