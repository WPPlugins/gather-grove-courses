<?php
/**
 * The suppression list in memory — for unit tests, core's and the plugins'.
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Consent;

defined( 'ABSPATH' ) || exit;

/**
 * `Suppressions::use_store( new MemorySuppressionStore() )` in a test's setUp,
 * `Suppressions::use_store( null )` in its tearDown.
 *
 * @since 0.84.0
 */
final class MemorySuppressionStore implements SuppressionStore {

	/**
	 * Rows, keyed "hash|channel|reason".
	 *
	 * @var array<string, array{hash:string, channel:string, reason:string, source:string}>
	 */
	public array $rows = array();

	public function insert( string $hash, string $channel, string $reason, string $source ): bool {
		$key = $hash . '|' . $channel . '|' . $reason;
		if ( isset( $this->rows[ $key ] ) ) {
			return false;
		}
		$this->rows[ $key ] = array(
			'hash'    => $hash,
			'channel' => $channel,
			'reason'  => $reason,
			'source'  => $source,
		);
		return true;
	}

	public function delete( string $hash, string $channel, array $reasons ): int {
		$gone = 0;
		foreach ( $reasons as $reason ) {
			$key = $hash . '|' . $channel . '|' . $reason;
			if ( isset( $this->rows[ $key ] ) ) {
				unset( $this->rows[ $key ] );
				++$gone;
			}
		}
		return $gone;
	}

	public function reasons( string $hash, string $channel ): array {
		$out = array();
		foreach ( $this->rows as $row ) {
			if ( $row['hash'] === $hash && $row['channel'] === $channel ) {
				$out[] = $row['reason'];
			}
		}
		sort( $out );
		return $out;
	}

	public function source( string $hash, string $channel, string $reason ): ?string {
		$key = $hash . '|' . $channel . '|' . $reason;
		return isset( $this->rows[ $key ] ) ? (string) $this->rows[ $key ]['source'] : null;
	}
}
