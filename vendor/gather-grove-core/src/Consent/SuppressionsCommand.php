<?php
/**
 * WP-CLI: `wp gather-grove consent lift-operator-suppressions` — takes back
 * the `unsubscribed` rows an operator's import wrote before core#245.
 *
 * Registered only when WP-CLI is running (see Consent::register_hooks()).
 *
 * @package GatherGrove\Core
 * @since core#245
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Consent;

use WP_CLI;

defined( 'ABSPATH' ) || exit;

final class SuppressionsCommand {

	/**
	 * Registers the command. Inert outside WP-CLI.
	 */
	public static function register(): void {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( WP_CLI::class ) ) {
			return;
		}

		WP_CLI::add_command( 'gather-grove consent', self::class );
	}

	/**
	 * Lifts the "unsubscribed" rows one import wrote for people who never
	 * unsubscribed (core#245). Their accounts stay withdrawn from marketing;
	 * only the address-level block goes, so their own later "yes" works.
	 *
	 * A row is lifted only when it carries this source AND the account's
	 * marketing record is still that import's withdrawal AND there is no
	 * global stop. Anyone who unsubscribed, opted out or said yes since is
	 * left alone. Rows from before core 0.84.0 carry the source "backfill"
	 * and cannot be told apart, so they are never lifted.
	 *
	 * ## OPTIONS
	 *
	 * --source=<source>
	 * : The import's source, exactly as recorded (the member's consent history shows it).
	 *
	 * [--dry-run]
	 * : List what would be lifted; change nothing.
	 *
	 * ## EXAMPLES
	 *
	 *     wp gather-grove consent lift-operator-suppressions --source="Notion client import" --dry-run
	 *
	 * @subcommand lift-operator-suppressions
	 *
	 * @param string[]             $args       Positional args (unused).
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function lift_operator_suppressions( array $args, array $assoc_args ): void {
		unset( $args );

		$source  = trim( (string) ( $assoc_args['source'] ?? '' ) );
		$dry_run = ! empty( $assoc_args['dry-run'] );

		if ( ! Suppressions::is_operator_source( $source ) ) {
			WP_CLI::error( sprintf( '"%s" is not an import source this can lift: it is empty, core bookkeeping, or a person\'s own act.', $source ) );
		}

		$ids = get_users(
			array(
				'meta_key' => Consent::record_meta_key( Consent::CHANNEL_EMAIL, Consent::PURPOSE_MARKETING ), // phpcs:ignore WordPress.DB.SlowDBQuery
				'fields'   => 'ID',
				'blog_id'  => 0,
			)
		);

		$result = Suppressions::lift_operator_rows( $source, array_map( 'intval', (array) $ids ), $dry_run );

		foreach ( $result['skipped'] as $member_id => $why ) {
			WP_CLI::log( sprintf( 'Kept #%d (%s).', $member_id, $why ) );
		}

		$count = count( $result['lifted'] );
		WP_CLI::success(
			$dry_run
				? sprintf( 'Would lift %d row(s): members %s.', $count, $count ? implode( ', ', $result['lifted'] ) : '-' )
				: sprintf( 'Lifted %d row(s). Kept %d.', $count, count( $result['skipped'] ) )
		);
	}
}
