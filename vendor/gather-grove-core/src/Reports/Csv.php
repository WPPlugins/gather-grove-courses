<?php
/**
 * CSV streaming with the formula-injection guard, shared by every export.
 *
 * @package GatherGrove\Core\Reports
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Reports;

defined( 'ABSPATH' ) || exit;

/**
 * Booking's `Utilities\Csv` (audit B20), moved to core so every exporter on
 * the hub shares one loop and the neutralisation cannot be skipped by a new
 * screen (reports-hub spec §4.7).
 *
 * Every export writes member-controlled text (names, phones, tags) with
 * fputcsv, which quotes but does not neutralise. A value beginning with
 * = + - @ runs as a formula the moment the studio opens the file in Excel,
 * Sheets or Numbers, and a leading tab or carriage return is the classic way
 * to hide one from a naive check.
 */
final class Csv {

	private function __construct() {
	}

	/**
	 * A value safe to hand to fputcsv: a leading formula trigger is prefixed
	 * with an apostrophe, which spreadsheets show as literal text. Numbers
	 * and empty values pass through; anything else is cast.
	 *
	 * @param mixed $value Any scalar.
	 */
	public static function cell( $value ): string {
		$value = (string) ( is_scalar( $value ) || null === $value ? $value : '' );
		if ( '' === $value || is_numeric( $value ) ) {
			return $value; // A number, even a negative one, is data.
		}

		// Look past the whitespace a formula can hide behind.
		$lead = ltrim( $value, " \t\r\n" );
		if ( '' !== $lead && false !== strpos( "=+-@\t\r", $lead[0] ) ) {
			return "'" . $value;
		}

		return $value;
	}

	/**
	 * Neutralise every cell of a row.
	 *
	 * @param array<int|string, mixed> $row A row.
	 * @return array<int|string, string>
	 */
	public static function row( array $row ): array {
		return array_map( array( self::class, 'cell' ), $row );
	}

	/**
	 * Write a header row and data rows to a stream, neutralised.
	 *
	 * @param resource                           $out    An open stream.
	 * @param array<int, string>                 $header Heading row; empty to omit.
	 * @param iterable<array<int|string, mixed>> $rows   Data rows.
	 */
	public static function write( $out, array $header, iterable $rows ): void {
		if ( array() !== $header ) {
			fputcsv( $out, self::row( $header ), ',', '"', '\\' );
		}

		foreach ( $rows as $row ) {
			fputcsv( $out, self::row( (array) $row ), ',', '"', '\\' );
		}
	}

	/**
	 * Stream a CSV download and exit.
	 *
	 * The php://output stream is the response, not a file on disk, so
	 * WP_Filesystem does not apply.
	 *
	 * @param string                             $filename Attachment filename.
	 * @param array<int, string>                 $header   Heading row; empty to omit.
	 * @param iterable<array<int|string, mixed>> $rows     Data rows.
	 */
	public static function stream( string $filename, array $header, iterable $rows ): void {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=' . sanitize_file_name( $filename ) );

		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- response stream, not a file.
		if ( false === $out ) {
			exit;
		}

		self::write( $out, $header, $rows );

		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- response stream, not a file.
		exit;
	}
}
