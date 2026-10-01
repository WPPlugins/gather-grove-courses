<?php
/**
 * The sending providers a studio can connect.
 *
 * @package GatherGrove\Core\Mail
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Mail;

use GatherGrove\Core\Mail\Provider\PostmarkProvider;
use GatherGrove\Core\Mail\Provider\Provider;
use GatherGrove\Core\Mail\Provider\ProviderClient;
use GatherGrove\Core\Mail\Provider\WpHttpClient;

defined( 'ABSPATH' ) || exit;

/**
 * Provider id → adapter, all sharing one HTTP client.
 *
 * 🔑 **Postmark only, on purpose (ADR 0017: P1 is Postmark end to end).** Pulse
 * already ships SES and Brevo adapters; they join here in P2, once the whole
 * path is proven on one provider. Until then, a studio on SES or Brevo keeps
 * using Pulse's own transport, unchanged.
 *
 * ⚠ The client is injected so every adapter is testable without a live
 * account — the same seam Pulse's `TransportRegistry` uses.
 *
 * @since 0.64.0
 */
final class ProviderRegistry {

	private ProviderClient $client;

	/** @var array<string, Provider>|null */
	private ?array $providers = null;

	public function __construct( ?ProviderClient $client = null ) {
		$this->client = $client ?? new WpHttpClient();
	}

	/**
	 * @return array<string, Provider> Keyed by `Provider::id()`, in display order.
	 */
	public function all(): array {
		if ( null === $this->providers ) {
			$this->providers = array();

			foreach ( array( new PostmarkProvider( $this->client ) ) as $provider ) {
				$this->providers[ $provider->id() ] = $provider;
			}
		}

		return $this->providers;
	}

	public function get( string $id ): ?Provider {
		return $this->all()[ $id ] ?? null;
	}

	/**
	 * The provider this site's connection names, or null when none is set or
	 * it names one core does not (yet) offer.
	 */
	public function for_connection( Connection $connection ): ?Provider {
		return $this->get( $connection->provider_id() );
	}
}
