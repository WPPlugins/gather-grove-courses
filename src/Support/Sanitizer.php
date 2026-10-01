<?php
/**
 * Type-aware sanitization helpers.
 *
 * @package GatherGrove\Courses\Support
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Support;

use InvalidArgumentException;

/**
 * Convenience wrappers around WordPress's `sanitize_*` family with sensible
 * defaults per field type, plus a single dispatch method `sanitize($type, $value)`.
 *
 * Per ecosystem-conventions.md §6: granular, intent-revealing sanitization.
 * Never blanket-sanitize; call the type-specific method that matches the field.
 * The dispatch method exists for cases where the type is dynamic (e.g., REST
 * controllers iterating over a lesson's content map).
 */
final class Sanitizer {

	public const TYPE_TEXT     = 'text';
	public const TYPE_EMAIL    = 'email';
	public const TYPE_TEXTAREA = 'textarea';
	public const TYPE_URL      = 'url';
	public const TYPE_INTEGER  = 'integer';
	public const TYPE_DECIMAL  = 'decimal';
	public const TYPE_JSON     = 'json';

	/**
	 * Dispatch sanitization by type identifier.
	 *
	 * @param string $type  One of the TYPE_* constants.
	 * @param mixed  $value Untrusted input.
	 *
	 * @throws InvalidArgumentException When $type is not a known sanitizer type.
	 */
	public function sanitize( string $type, mixed $value ): mixed {
		return match ( $type ) {
			self::TYPE_TEXT     => $this->text( (string) $value ),
			self::TYPE_EMAIL    => $this->email( (string) $value ),
			self::TYPE_TEXTAREA => $this->textarea( (string) $value ),
			self::TYPE_URL      => $this->url( (string) $value ),
			self::TYPE_INTEGER  => $this->integer( $value ),
			self::TYPE_DECIMAL  => $this->decimal( $value ),
			self::TYPE_JSON     => $this->json( (string) $value ),
			default             => throw new InvalidArgumentException(
				sprintf( 'Unknown sanitizer type: %s', esc_html( $type ) )
			),
		};
	}

	/**
	 * Single-line text (strips tags, normalizes whitespace).
	 */
	public function text( string $value ): string {
		return sanitize_text_field( $value );
	}

	/**
	 * Email address. Returns empty string if invalid.
	 */
	public function email( string $value ): string {
		return sanitize_email( $value );
	}

	/**
	 * Multi-line text (preserves newlines, strips disallowed chars).
	 */
	public function textarea( string $value ): string {
		return sanitize_textarea_field( $value );
	}

	/**
	 * URL — safe for database storage. Use `esc_url()` at output time.
	 */
	public function url( string $value ): string {
		return esc_url_raw( $value );
	}

	/**
	 * Integer. Accepts numeric strings, casts through (int).
	 *
	 * @param mixed $value
	 */
	public function integer( mixed $value ): int {
		return (int) $value;
	}


	/**
	 * Floating-point number.
	 *
	 * @param mixed $value
	 */
	public function decimal( mixed $value ): float {
		return (float) $value;
	}

	/**
	 * Parse a JSON string into an associative array. Returns null on decode
	 * failure (callers must handle null — it means malformed input).
	 *
	 * @return array<int|string, mixed>|null
	 */
	public function json( string $value ): ?array {
		if ( '' === trim( $value ) ) {
			return null;
		}
		$decoded = json_decode( $value, true );
		return is_array( $decoded ) ? $decoded : null;
	}
}
