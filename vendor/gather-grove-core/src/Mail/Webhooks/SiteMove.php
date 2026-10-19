<?php
/**
 * Re-points core's Postmark webhook when the site moves to a new address.
 *
 * @package GatherGrove\Core\Mail\Webhooks
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Mail\Webhooks;

use GatherGrove\Core\Mail\Admin\EmailDeliveryPage;
use GatherGrove\Core\Mail\Connection;
use GatherGrove\Core\Mail\Onboarding;
use GatherGrove\Core\Site\Identity;

defined( 'ABSPATH' ) || exit;

/**
 * The `site/url_changed` subscriber for Email delivery (site identity spec §4,
 * D4; audit URL-3).
 *
 * Postmark keeps calling the address it was given. After a move that is the
 * old host: bounces and complaints land there, the new site never hears of
 * them, and the suppression list stops growing. On "This is the live site
 * now" this runs {@see Onboarding::repair_webhooks()} with the receiver's OLD
 * address, so the existing webhook on each stream is re-pointed rather than a
 * second one added beside it, and reports the outcome on the move report.
 *
 * Never throws into the admin-post request: a failure is stored and shown.
 *
 * @since 0.85.0
 */
final class SiteMove {

	/** The last move's outcome (not autoloaded). */
	public const OPTION = 'gather_grove_mail_site_move';

	private function __construct() {}

	/**
	 * @return void
	 */
	public static function register_hooks(): void {
		add_action( Identity::EVENT_URL_CHANGED, array( self::class, 'on_url_changed' ), 10, 2 );
		add_filter( Identity::FILTER_URL_DEPENDENTS, array( self::class, 'report' ), 5, 1 );
	}

	/**
	 * `gather_grove/site/url_changed`.
	 *
	 * @param string          $old_home The previous address (normalized).
	 * @param string          $new_home The new address (normalized).
	 * @param Onboarding|null $onboarding Test seam.
	 * @param Connection|null $connection Test seam.
	 * @return void
	 */
	public static function on_url_changed( $old_home, $new_home, ?Onboarding $onboarding = null, ?Connection $connection = null ): void {
		$connection = $connection ?? new Connection();

		if ( 'postmark' !== $connection->provider_id() ) {
			delete_option( self::OPTION );
			return;
		}

		$outcome = array(
			'at'      => gmdate( 'Y-m-d H:i:s' ),
			'streams' => array(),
			'error'   => '',
		);

		if ( null === $connection->key() ) {
			$outcome['error'] = __( 'The Postmark key can’t be read on this site, so the webhook couldn’t be moved. Copy the old site’s security keys into wp-config.php, or enter the key again.', 'gather-grove-core' );
		} else {
			$new_url  = Receiver::url( 'postmark' );
			$previous = self::old_address( $new_url, (string) $old_home, (string) $new_home );

			try {
				$outcome['streams'] = ( $onboarding ?? new Onboarding( $connection ) )->repair_webhooks( '' === $previous ? array() : array( $previous ) );
			} catch ( \Throwable $e ) {
				$outcome['error'] = $e->getMessage();
			}
		}

		update_option( self::OPTION, $outcome, false );
	}

	/**
	 * `gather_grove/site/url_dependents`: the stored outcome as one row.
	 *
	 * @param mixed $rows Rows so far.
	 * @return array<int, array<string, string>>
	 */
	public static function report( $rows ): array {
		$rows    = is_array( $rows ) ? $rows : array();
		$outcome = get_option( self::OPTION, false );

		if ( ! is_array( $outcome ) ) {
			return $rows;
		}

		$label  = __( 'Email delivery: Postmark’s delivery and bounce reports', 'gather-grove-core' );
		$failed = array_filter(
			(array) ( $outcome['streams'] ?? array() ),
			static fn( $s ): bool => ! is_array( $s ) || PostmarkWebhooks::STATE_FAILED === ( $s['state'] ?? '' )
		);

		if ( '' !== (string) ( $outcome['error'] ?? '' ) || array() !== $failed || array() === (array) ( $outcome['streams'] ?? array() ) ) {
			$first  = array() !== $failed ? (array) reset( $failed ) : array();
			$detail = (string) ( $outcome['error'] ?? '' );
			$detail = '' !== $detail ? $detail : (string) ( $first['message'] ?? '' );
			$rows[] = array(
				'label'   => $label,
				'status'  => Identity::STATUS_FAILED,
				'detail'  => '' !== $detail ? $detail : __( 'Open Email delivery and click Repair.', 'gather-grove-core' ),
				'fix_url' => EmailDeliveryPage::url(),
			);
			return $rows;
		}

		$rows[] = array(
			'label'   => $label,
			'status'  => Identity::STATUS_DONE,
			'detail'  => __( 'Postmark now sends them to this address.', 'gather-grove-core' ),
			'fix_url' => EmailDeliveryPage::url(),
		);

		return $rows;
	}

	/**
	 * The receiver's address on the old site: the new one with the new home
	 * swapped for the old. Empty when the new address does not start with the
	 * new home (a filtered rest_url(); nothing safe to guess).
	 *
	 * @param string $new_url  The receiver URL now.
	 * @param string $old_home The old home (normalized).
	 * @param string $new_home The new home (normalized).
	 * @return string
	 */
	public static function old_address( string $new_url, string $old_home, string $new_home ): string {
		if ( '' === $old_home || '' === $new_home || 0 !== stripos( $new_url, $new_home ) ) {
			return '';
		}

		return $old_home . substr( $new_url, strlen( $new_home ) );
	}
}
