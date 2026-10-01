<?php
/**
 * Conventional WP_Error builders for REST responses.
 *
 * The canonical error shape for every Gather Grove plugin (ecosystem-conventions
 * §5): `WP_Error( 'gg_<plugin>_<code>', $message, [ 'status' => <http> , … ] )`.
 * Frontend clients key on the stable CODE, so the wire shape here must stay
 * byte-stable. Obtain a prefix-bound instance with {@see Errors::for()} — the
 * `gg_<plugin>` segment is the only per-plugin part.
 *
 * @package GatherGrove\Core\REST
 */

declare( strict_types=1 );

namespace GatherGrove\Core\REST;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Prefix-bound, stateless WP_Error factory. One instance per `gg_<plugin>`
 * code prefix, cached by {@see for()}.
 */
final class Errors {

	/**
	 * Cached instances keyed by code prefix.
	 *
	 * @var array<string, self>
	 */
	private static $instances = array();

	/**
	 * The `gg_<plugin>` code prefix every code this instance emits carries.
	 *
	 * @var string
	 */
	private $prefix;

	/**
	 * Private — obtain instances through {@see for()}.
	 *
	 * @param string $prefix The `gg_<plugin>` code prefix (no trailing underscore).
	 */
	private function __construct( string $prefix ) {
		$this->prefix = rtrim( $prefix, '_' );
	}

	/**
	 * The error factory bound to a plugin's code prefix.
	 *
	 * @param string $prefix The `gg_<plugin>` segment (e.g. `gg_forms`, `gg_booking`).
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
	 * Build a `<prefix>_<suffix>` code.
	 *
	 * @param string $suffix The error-code suffix (e.g. `not_found`).
	 * @return string
	 */
	public function code( string $suffix ): string {
		return $this->prefix . '_' . $suffix;
	}

	/**
	 * Generic 400 with a caller-named code suffix.
	 *
	 * @param string               $suffix  Code suffix → `<prefix>_<suffix>`.
	 * @param string               $message Human-readable message.
	 * @param array<string, mixed> $extra   Merged into the WP_Error data (root level).
	 * @return WP_Error
	 */
	public function bad_request( string $suffix, string $message, array $extra = array() ): WP_Error {
		return new WP_Error( $this->code( $suffix ), $message, array_merge( array( 'status' => 400 ), $extra ) );
	}

	/**
	 * 403 — authenticated but not permitted.
	 *
	 * @param string $message Optional override message.
	 * @return WP_Error
	 */
	public function forbidden( string $message = '' ): WP_Error {
		return new WP_Error(
			$this->code( 'forbidden' ),
			'' !== $message ? $message : __( 'You do not have permission to do that.', 'gather-grove-core' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * 401 — not authenticated.
	 *
	 * @param string $message Optional override message.
	 * @return WP_Error
	 */
	public function unauthorized( string $message = '' ): WP_Error {
		return new WP_Error(
			$this->code( 'unauthorized' ),
			'' !== $message ? $message : __( 'Authentication required.', 'gather-grove-core' ),
			array( 'status' => 401 )
		);
	}

	/**
	 * 404 — resource missing.
	 *
	 * @param string $resource_name Resource label (e.g. `form`, `entry`).
	 * @return WP_Error
	 */
	public function not_found( string $resource_name = 'resource' ): WP_Error {
		return new WP_Error(
			$this->code( 'not_found' ),
			sprintf(
				/* translators: %s: resource name (e.g., "form", "entry"). */
				__( '%s not found.', 'gather-grove-core' ),
				ucfirst( $resource_name )
			),
			array( 'status' => 404 )
		);
	}

	/**
	 * 500 — unexpected server-side failure.
	 *
	 * @param string $message Optional override message.
	 * @return WP_Error
	 */
	public function server_error( string $message = '' ): WP_Error {
		return new WP_Error(
			$this->code( 'server_error' ),
			'' !== $message ? $message : __( 'Something went wrong.', 'gather-grove-core' ),
			array( 'status' => 500 )
		);
	}

	/**
	 * 429 — rate limit exceeded.
	 *
	 * @param string $message Optional override message.
	 * @return WP_Error
	 */
	public function too_many_requests( string $message = '' ): WP_Error {
		return new WP_Error(
			$this->code( 'rate_limited' ),
			'' !== $message ? $message : __( 'Too many requests. Please wait a moment and try again.', 'gather-grove-core' ),
			array( 'status' => 429 )
		);
	}

	/**
	 * 422 — validation failure. `$field_errors` is a `field_id => WP_Error` map;
	 * surfaces as `data.errors` keyed by field.
	 *
	 * @param array<string, WP_Error> $field_errors Per-field WP_Error map.
	 * @return WP_Error
	 */
	public function validation_failed( array $field_errors ): WP_Error {
		$payload = array();
		foreach ( $field_errors as $field_id => $error ) {
			$payload[ $field_id ] = array(
				'code'    => $error->get_error_code(),
				'message' => $error->get_error_message(),
			);
		}
		return new WP_Error(
			$this->code( 'validation_failed' ),
			__( 'One or more fields are invalid.', 'gather-grove-core' ),
			array(
				'status' => 422,
				'errors' => $payload,
			)
		);
	}
}
