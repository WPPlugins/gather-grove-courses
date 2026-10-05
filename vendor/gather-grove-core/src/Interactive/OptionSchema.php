<?php
/**
 * The option types a widget may declare, and the one validator for each.
 *
 * @package GatherGrove\Core\Interactive
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Interactive;

defined( 'ABSPATH' ) || exit;

/**
 * `courses-interactive-and-listening-spec-draft.md` §1.2–§1.3.
 *
 * A widget's stored config is **data an author typed**, so every value is
 * validated against the option the widget declared before it is saved and
 * again before it is rendered. Nothing here ever produces markup; the renderer
 * escapes on the way out.
 *
 * ## Types
 *
 * `number` · `select` · `bool` · `text` · `html` · `note` · `list` ·
 * `attachment` · `items`. An `items` option is a repeater of flat rows whose
 * fields use any type except `list` and `items`, so config never nests deeper
 * than one level of rows.
 *
 * 🚨 An attachment is validated by **MIME family**, not by trusting the id: an
 * image option holding a PDF's id is dropped, so a widget never receives a
 * file it would render wrongly.
 */
final class OptionSchema {

	public const TYPES = array( 'number', 'select', 'bool', 'text', 'html', 'note', 'list', 'attachment', 'items' );

	/** Types an `items` row may hold. */
	public const ROW_TYPES = array( 'number', 'select', 'bool', 'text', 'html', 'note', 'attachment' );

	/** Types a `list` may hold. */
	public const LIST_TYPES = array( 'number', 'text', 'note' );

	public const MAX_TEXT  = 200;
	public const MAX_HTML  = 2000;
	public const MAX_LIST  = 16;
	public const MAX_ITEMS = 50;

	/**
	 * Test seam: `fn( int $id ): string` returning the attachment's MIME type,
	 * or '' when it does not exist.
	 *
	 * @var callable|null
	 */
	private static $mime_lookup = null;

	private function __construct() {
	}

	/**
	 * @param callable|null $lookup `fn( int $id ): string`, or null to restore WordPress.
	 */
	public static function set_mime_lookup( ?callable $lookup ): void {
		self::$mime_lookup = $lookup;
	}

	/**
	 * Validate a widget's declared options. Returns the normalised schema, or a
	 * string naming the first problem (for `_doing_it_wrong`).
	 *
	 * @param mixed $options The `options` array from a registration.
	 * @return array<string, array<string, mixed>>|string
	 */
	public static function normalise_options( $options ) {
		if ( ! is_array( $options ) ) {
			return 'options must be an array';
		}

		$out = array();
		foreach ( $options as $key => $option ) {
			if ( ! is_string( $key ) || ! self::valid_key( $key ) ) {
				return 'option keys are lowercase letters, digits and underscores';
			}
			$norm = self::normalise_option( $option, self::TYPES );
			if ( is_string( $norm ) ) {
				return $key . ': ' . $norm;
			}
			$out[ $key ] = $norm;
		}

		if ( count( $out ) > Config::MAX_KEYS ) {
			return 'a widget declares at most ' . Config::MAX_KEYS . ' options';
		}

		return $out;
	}

	/**
	 * @param mixed    $option
	 * @param string[] $allowed Types allowed at this level.
	 * @return array<string, mixed>|string
	 */
	private static function normalise_option( $option, array $allowed ) {
		if ( ! is_array( $option ) || ! isset( $option['type'] ) || ! in_array( $option['type'], $allowed, true ) ) {
			return 'unknown or missing type';
		}

		$type = $option['type'];
		$norm = array(
			'type'  => $type,
			'label' => isset( $option['label'] ) ? (string) $option['label'] : '',
		);
		if ( isset( $option['help'] ) ) {
			$norm['help'] = (string) $option['help'];
		}

		switch ( $type ) {
			case 'number':
				$norm['min']  = isset( $option['min'] ) ? (float) $option['min'] : null;
				$norm['max']  = isset( $option['max'] ) ? (float) $option['max'] : null;
				$norm['step'] = isset( $option['step'] ) ? (float) $option['step'] : null;
				if ( null !== $norm['min'] && null !== $norm['max'] && $norm['min'] > $norm['max'] ) {
					return 'min is above max';
				}
				break;

			case 'select':
				if ( empty( $option['choices'] ) || ! is_array( $option['choices'] ) ) {
					return 'a select needs choices';
				}
				$norm['choices'] = array();
				foreach ( $option['choices'] as $value => $label ) {
					$norm['choices'][ (string) $value ] = (string) $label;
				}
				break;

			case 'text':
				$norm['maxlength'] = min( self::MAX_TEXT, max( 1, (int) ( $option['maxlength'] ?? self::MAX_TEXT ) ) );
				break;

			case 'html':
				$norm['maxlength'] = min( self::MAX_HTML, max( 1, (int) ( $option['maxlength'] ?? 1000 ) ) );
				break;

			case 'list':
				$of = $option['of'] ?? 'text';
				if ( ! in_array( $of, self::LIST_TYPES, true ) ) {
					return 'a list holds number, text or note';
				}
				$norm['of']  = $of;
				$norm['max'] = min( self::MAX_LIST, max( 1, (int) ( $option['max'] ?? self::MAX_LIST ) ) );
				break;

			case 'attachment':
				$media = $option['media'] ?? '';
				if ( 'image' !== $media && 'audio' !== $media ) {
					return 'an attachment declares media image or audio';
				}
				$norm['media'] = $media;
				break;

			case 'items':
				if ( empty( $option['fields'] ) || ! is_array( $option['fields'] ) ) {
					return 'items need fields';
				}
				$norm['fields'] = array();
				foreach ( $option['fields'] as $fkey => $field ) {
					if ( ! is_string( $fkey ) || ! self::valid_key( $fkey ) ) {
						return 'item field keys are lowercase letters, digits and underscores';
					}
					$fnorm = self::normalise_option( $field, self::ROW_TYPES );
					if ( is_string( $fnorm ) ) {
						return $fkey . ': ' . $fnorm;
					}
					$norm['fields'][ $fkey ] = $fnorm;
				}
				$norm['max'] = min( self::MAX_ITEMS, max( 1, (int) ( $option['max'] ?? 20 ) ) );
				$norm['min'] = min( $norm['max'], max( 0, (int) ( $option['min'] ?? 0 ) ) );
				break;
		}

		if ( array_key_exists( 'default', $option ) ) {
			$default = self::sanitize_value( $option['default'], $norm );
			if ( null !== $default ) {
				$norm['default'] = $default;
			}
		}

		return $norm;
	}

	/**
	 * Sanitize one stored value against its normalised option. Returns null
	 * when the value can't be kept (the key is then dropped).
	 *
	 * @param mixed                $value
	 * @param array<string, mixed> $option A normalised option.
	 * @return mixed
	 */
	public static function sanitize_value( $value, array $option ) {
		switch ( $option['type'] ) {
			case 'number':
				return self::number( $value, $option );

			case 'select':
				if ( ! is_scalar( $value ) ) {
					return null;
				}
				$value = (string) $value;
				return array_key_exists( $value, $option['choices'] ) ? $value : null;

			case 'bool':
				return self::boolean( $value );

			case 'text':
				if ( ! is_scalar( $value ) ) {
					return null;
				}
				return mb_substr( sanitize_text_field( (string) $value ), 0, (int) $option['maxlength'] );

			case 'html':
				if ( ! is_scalar( $value ) ) {
					return null;
				}
				$html = trim( wp_kses_post( (string) $value ) );
				if ( mb_strlen( $html ) > (int) $option['maxlength'] ) {
					// Truncating markup mid-tag would break it; fall back to
					// its text, which is always safe to cut.
					$html = mb_substr( trim( wp_strip_all_tags( $html ) ), 0, (int) $option['maxlength'] );
				}
				return $html;

			case 'note':
				return ( is_string( $value ) && 1 === preg_match( '/^[A-G]#?-?\d$/', $value ) ) ? $value : null;

			case 'list':
				if ( is_string( $value ) ) {
					$value = '' === trim( $value ) ? array() : array_map( 'trim', explode( ',', $value ) );
				}
				if ( ! is_array( $value ) ) {
					return null;
				}
				$item_option = array(
					'type'      => $option['of'],
					'maxlength' => self::MAX_TEXT,
					'min'       => null,
					'max'       => null,
					'step'      => null,
				);
				$out         = array();
				foreach ( array_values( $value ) as $item ) {
					$clean = self::sanitize_value( $item, $item_option );
					if ( null !== $clean && '' !== $clean ) {
						$out[] = $clean;
					}
					if ( count( $out ) >= (int) $option['max'] ) {
						break;
					}
				}
				return $out;

			case 'attachment':
				return self::attachment( $value, (string) $option['media'] );

			case 'items':
				if ( ! is_array( $value ) ) {
					return null;
				}
				$rows = array();
				foreach ( array_values( $value ) as $row ) {
					if ( ! is_array( $row ) ) {
						continue;
					}
					$clean = array();
					foreach ( $option['fields'] as $fkey => $field ) {
						if ( ! array_key_exists( $fkey, $row ) ) {
							continue;
						}
						$fval = self::sanitize_value( $row[ $fkey ], $field );
						if ( null !== $fval ) {
							$clean[ $fkey ] = $fval;
						}
					}
					if ( array() === array_filter( $clean, static fn ( $v ): bool => '' !== $v && false !== $v ) ) {
						continue; // An empty row is the builder's blank line, not content.
					}
					$rows[] = $clean;
					if ( count( $rows ) >= (int) $option['max'] ) {
						break;
					}
				}
				return $rows;
		}

		return null;
	}

	/**
	 * @param mixed                $value
	 * @param array<string, mixed> $option
	 * @return int|float|null
	 */
	private static function number( $value, array $option ) {
		if ( is_bool( $value ) || ! is_numeric( $value ) ) {
			return null;
		}
		$n = (float) $value;
		if ( ! is_finite( $n ) ) {
			return null;
		}
		if ( null !== $option['min'] && $n < $option['min'] ) {
			$n = $option['min'];
		}
		if ( null !== $option['max'] && $n > $option['max'] ) {
			$n = $option['max'];
		}

		return floor( $n ) === $n && abs( $n ) < PHP_INT_MAX ? (int) $n : $n;
	}

	/**
	 * @param mixed $value
	 */
	private static function boolean( $value ): ?bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( 1 === $value || '1' === $value || 'true' === $value || 'yes' === $value || 'on' === $value ) {
			return true;
		}
		if ( 0 === $value || '0' === $value || 'false' === $value || 'no' === $value || 'off' === $value || '' === $value ) {
			return false;
		}
		return null;
	}

	/**
	 * @param mixed $value
	 */
	private static function attachment( $value, string $media ): ?int {
		if ( ! is_numeric( $value ) ) {
			return null;
		}
		$id = (int) $value;
		if ( $id <= 0 ) {
			return null;
		}

		$mime = null !== self::$mime_lookup
			? (string) ( self::$mime_lookup )( $id )
			: ( 'attachment' === get_post_type( $id ) ? (string) get_post_mime_type( $id ) : '' );

		return 0 === strpos( $mime, $media . '/' ) ? $id : null;
	}

	public static function valid_key( string $key ): bool {
		return 1 === preg_match( '/^[a-z][a-z0-9_]{0,39}$/', $key );
	}
}
