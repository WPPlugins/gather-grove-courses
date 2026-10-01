<?php
/**
 * The HTTP seam every provider adapter talks through.
 *
 * @package GatherGrove\Core\Mail\Provider
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Mail\Provider;

defined( 'ABSPATH' ) || exit;

/**
 * One outbound HTTP call, isolated so the adapters are testable.
 *
 * 🔑 A seam for the fourth time in this plugin — after `HistorySource`,
 * `CohortSource` and `HouseholdSource` — and here it is doing the most work.
 * Provider onboarding is *entirely* HTTP: create a sending server, register a
 * domain, read back DKIM records, poll verification. Without this interface
 * none of it is verifiable without live accounts at three vendors, and the whole
 * milestone becomes untestable until somebody pastes a real key.
 *
 * ⚠ `parity-arc-2026.md` names this milestone the one that could prove the
 * in-house decision wrong — *"if the transport onboarding measurably fails in
 * the field."* That risk is about the flow, not the plumbing, and the flow can
 * only be examined if the plumbing is fakeable.
 *
 * @since 0.64.0 (Pulse 0.10.0)
 */
interface ProviderClient {

	/**
	 * Performs a request and returns the decoded body.
	 *
	 * @param string                $method  GET / POST / PUT.
	 * @param string                $url     Absolute endpoint.
	 * @param array<string, mixed>  $body    Request payload; ignored for GET.
	 * @param array<string, string> $headers Extra headers.
	 * @return array{status:int, body:array<string, mixed>, error:string}
	 */
	public function request( string $method, string $url, array $body = array(), array $headers = array() ): array;
}
