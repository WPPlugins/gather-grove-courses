<?php
/**
 * Where the suppression list keeps its rows.
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Consent;

defined( 'ABSPATH' ) || exit;

/**
 * Storage behind {@see Suppressions}: the database table on a site
 * ({@see DbSuppressionStore}), memory in a unit test
 * ({@see MemorySuppressionStore}). Every method takes an address HASH — the
 * store never sees an address.
 *
 * @since 0.84.0
 */
interface SuppressionStore {

	/**
	 * Adds a row. True when it is new, false when it was already there.
	 *
	 * @param string $hash    sha256 of the normalized address.
	 * @param string $channel A `Consent::CHANNEL_*` constant.
	 * @param string $reason  A `Suppressions::REASON_*` constant.
	 * @param string $source  Free-text provenance.
	 */
	public function insert( string $hash, string $channel, string $reason, string $source ): bool;

	/**
	 * Removes the rows with these reasons. Returns how many went.
	 *
	 * @param string            $hash    sha256 of the normalized address.
	 * @param string            $channel A `Consent::CHANNEL_*` constant.
	 * @param array<int,string> $reasons `Suppressions::REASON_*` constants.
	 */
	public function delete( string $hash, string $channel, array $reasons ): int;

	/**
	 * The reasons on file for this address and channel.
	 *
	 * @param string $hash    sha256 of the normalized address.
	 * @param string $channel A `Consent::CHANNEL_*` constant.
	 * @return array<int, string>
	 */
	public function reasons( string $hash, string $channel ): array;

	/**
	 * The source kept with one row, or null when there is no such row.
	 *
	 * @since core#245 (for {@see Suppressions::lift_operator_rows()}).
	 *
	 * @param string $hash    sha256 of the normalized address.
	 * @param string $channel A `Consent::CHANNEL_*` constant.
	 * @param string $reason  A `Suppressions::REASON_*` constant.
	 */
	public function source( string $hash, string $channel, string $reason ): ?string;
}
