<?php
/**
 * One-time move of stored names onto the plugin's full prefix.
 *
 * @package GatherGrove\Courses\Support
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Support;

use GatherGrove\Courses\Admin\GeneralSettings;
use GatherGrove\Courses\Import\LearnDash\ImportJobs;
use GatherGrove\Courses\Plugin;

/**
 * Courses' options, scheduled events, shortcodes and URL parameters were named
 * `gg_courses_*` (and `gg_*`). WordPress.org asks for a distinctive prefix of
 * four or more characters, so they are `gather_grove_courses_*` now. This
 * carries an existing site across exactly once, on the first request after the
 * update:
 *
 *   - each option is copied to its new name and the old one deleted — the
 *     three settings rows, the caps version, the uninstall switch and every
 *     LearnDash import-run record;
 *   - each scheduled event under an old name is cleared;
 *   - `[gg_courses_library]` / `[gg_courses_certificates]` are rewritten to
 *     the new tags in post content, Elementor data and text widgets — the old
 *     tags are no longer registered, so content left alone would print the
 *     raw tag;
 *   - the rewrite rules are dropped, so the certificate routes regenerate
 *     against the renamed query vars;
 *   - the schema version is copied LAST, so an interrupted run simply runs
 *     again — and a site whose schema version was not carried across can never
 *     re-run every migration from zero.
 *
 * Database tables, capabilities, post and user meta keys, the post type,
 * Elementor widget names, the REST namespace and WP_Error codes keep their
 * names: they hold data or are external contracts.
 *
 * Old names are derived from the new ones rather than listed, so the mapping
 * cannot drift. Old URLs keep working through {@see \GatherGrove\Courses\Frontend\LegacyUrlRedirect}.
 */
final class PrefixMigration {

	public const NEW_PREFIX = 'gather_grove_courses_';


	/**
	 * Options carried across. The schema version is handled separately (last).
	 *
	 * The three `gather_grove_courses_{group}` rows are the SettingsManager
	 * groups (`general.*`, `typography.*`, `certificates.*`).
	 *
	 * @var list<string>
	 */
	private const OPTIONS = array(
		Plugin::CAPS_VERSION_OPTION,
		GeneralSettings::OPTION_UNINSTALL_DATA,
		'gather_grove_courses_general',
		'gather_grove_courses_typography',
		'gather_grove_courses_certificates',
	);

	/**
	 * Option-name prefixes whose every row is carried across (records keyed by
	 * a run id).
	 *
	 * @var list<string>
	 */
	private const OPTION_PREFIXES = array(
		'gather_grove_courses_ld_import_',
	);

	/**
	 * Scheduled events whose old names must not keep firing.
	 *
	 * @var list<string>
	 */
	private const CRON_HOOKS = array(
		'gather_grove_courses_generate_pending_certificates',
	);

	/**
	 * Shortcode tags whose old spelling is rewritten in stored content.
	 *
	 * @var list<string>
	 */
	public const SHORTCODES = array(
		'gather_grove_courses_library',
		'gather_grove_courses_certificates',
	);

	/**
	 * Options holding text widgets that may carry a shortcode.
	 *
	 * @var list<string>
	 */
	private const WIDGET_OPTIONS = array( 'widget_text', 'widget_block', 'widget_custom_html' );

	/**
	 * Move a site onto the new names. A no-op on a fresh install and on every
	 * request once done — the first check is one autoloaded option read.
	 */
	public static function run(): void {
		if ( false !== get_option( Migrations::VERSION_OPTION, false ) ) {
			return;
		}

		$old_version = get_option( self::legacy( Migrations::VERSION_OPTION ), false );
		if ( false === $old_version ) {
			return;
		}

		foreach ( self::OPTIONS as $option ) {
			self::move_option( self::legacy( $option ), $option );
		}

		foreach ( self::OPTION_PREFIXES as $prefix ) {
			foreach ( self::option_names_with_prefix( self::legacy( $prefix ) ) as $old ) {
				self::move_option( $old, $prefix . substr( $old, strlen( self::legacy( $prefix ) ) ) );
			}
		}

		

		foreach ( self::CRON_HOOKS as $hook ) {
			wp_clear_scheduled_hook( self::legacy( $hook ) );
		}

		// A LearnDash import queued under the old hook has no handler any more.
		// This runs from maybe_upgrade() before `init`, when Action Scheduler's
		// store is not ready yet — calling it then writes a _doing_it_wrong
		// notice to debug.log on the upgrade request — so wait for it.
		$legacy_import_hook = self::legacy( ImportJobs::HOOK );
		$unschedule_import  = static function () use ( $legacy_import_hook ): void {
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( $legacy_import_hook );
			}
		};
		if ( did_action( 'action_scheduler_init' ) ) {
			$unschedule_import();
		} else {
			add_action( 'action_scheduler_init', $unschedule_import );
		}

		self::rewrite_stored_shortcodes();

		// The certificate routes map onto renamed query vars.
		delete_option( 'rewrite_rules' );

		update_option( Migrations::VERSION_OPTION, $old_version );
		delete_option( self::legacy( Migrations::VERSION_OPTION ) );
	}

	/**
	 * The old name for a current one.
	 *
	 * @param string $name A `gather_grove_courses_*` name.
	 */
	public static function legacy( string $name ): string {
		return 'gg_courses_' . substr( $name, strlen( self::NEW_PREFIX ) );
	}

	/**
	 * The old `gg_*` name for a current URL parameter (`gg_lesson`, `gg_view`).
	 *
	 * @param string $name A `gather_grove_courses_*` name.
	 */
	public static function legacy_short( string $name ): string {
		return 'gg_' . substr( $name, strlen( self::NEW_PREFIX ) );
	}

	/**
	 * Rewrite the old shortcode tags in a piece of stored text.
	 *
	 * Matches `[old`, `[/old` and — inside Elementor's JSON — `[\/old`, only
	 * where the tag name ends (whitespace, `]`, `/` or a JSON escape follows),
	 * so no longer name that merely starts with an old tag is touched. Nothing
	 * in a tag name needs JSON escaping, so the replacement is safe inside an
	 * encoded string too.
	 *
	 * @param string $text Post content, JSON or widget text.
	 */
	public static function rewrite_shortcodes( string $text ): string {
		$map = array();
		foreach ( self::SHORTCODES as $tag ) {
			$map[ self::legacy( $tag ) ] = $tag;
		}

		$pattern = '/\[((?:\\\\)?\/)?(' . implode( '|', array_map( static fn ( string $old ): string => preg_quote( $old, '/' ), array_keys( $map ) ) ) . ')(?=[\s\]\/\\\\])/';

		$result = preg_replace_callback(
			$pattern,
			static fn ( array $m ): string => '[' . $m[1] . $map[ $m[2] ],
			$text
		);

		return is_string( $result ) ? $result : $text;
	}

	/**
	 * Copy one option to its new name and delete the old one.
	 *
	 * @param string $from Old option name.
	 * @param string $to   New option name.
	 */
	private static function move_option( string $from, string $to ): void {
		$value = get_option( $from, null );
		if ( null === $value ) {
			return;
		}
		update_option( $to, $value );
		delete_option( $from );
	}

	/**
	 * Every option name that starts with a prefix.
	 *
	 * @param string $prefix Option-name prefix.
	 * @return list<string>
	 */
	private static function option_names_with_prefix( string $prefix ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off migration read.
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( $prefix ) . '%'
			)
		);

		return array_values( array_map( 'strval', (array) $names ) );
	}

	/**
	 * Rewrite the old shortcode tags wherever a site is likely to have typed
	 * or generated them: post content (pages, block templates, reusable
	 * blocks), Elementor data (the starter pages place them in shortcode
	 * widgets) and classic/block text widgets.
	 */
	private static function rewrite_stored_shortcodes(): void {
		global $wpdb;

		foreach ( self::SHORTCODES as $tag ) {
			$like = '%' . $wpdb->esc_like( '[' . self::legacy( $tag ) ) . '%';

			// Post content.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off migration read.
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_content LIKE %s", $like ) );
			foreach ( (array) $ids as $id ) {
				$id = (int) $id;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off migration read.
				$content = (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $id ) );
				$updated = self::rewrite_shortcodes( $content );
				if ( $updated !== $content ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off migration write; leaves post_modified alone.
					$wpdb->update( $wpdb->posts, array( 'post_content' => $updated ), array( 'ID' => $id ) );
					clean_post_cache( $id );
				}
			}

			// Elementor data — stored as JSON, where a closing tag may read
			// `[\/tag`; so match on the tag name, then let rewrite_shortcodes()
			// decide. Written back raw (by meta_id) so no slashing layer can
			// alter the encoding.
			$name_like = '%' . $wpdb->esc_like( self::legacy( $tag ) ) . '%';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off migration read.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_elementor_data' AND meta_value LIKE %s", $name_like ) );
			foreach ( (array) $rows as $row ) {
				$json    = (string) $row->meta_value;
				$updated = self::rewrite_shortcodes( $json );
				if ( $updated === $json ) {
					continue;
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- one-off migration write, by primary key.
				$wpdb->update( $wpdb->postmeta, array( 'meta_value' => $updated ), array( 'meta_id' => (int) $row->meta_id ) );
				wp_cache_delete( (int) $row->post_id, 'post_meta' );
				// Elementor caches each element's rendered HTML; drop it so the
				// shortcode widget renders again with the new tag.
				delete_post_meta( (int) $row->post_id, '_elementor_element_cache' );
			}
		}

		// Text widgets.
		foreach ( self::WIDGET_OPTIONS as $option ) {
			$value = get_option( $option, null );
			if ( ! is_array( $value ) ) {
				continue;
			}
			$updated = self::rewrite_in_array( $value );
			if ( $updated !== $value ) {
				update_option( $option, $updated );
			}
		}
	}

	/**
	 * Rewrite shortcodes in every string of a (nested) array.
	 *
	 * @param array<mixed> $value Widget instances.
	 * @return array<mixed>
	 */
	private static function rewrite_in_array( array $value ): array {
		foreach ( $value as $key => $item ) {
			if ( is_string( $item ) ) {
				$value[ $key ] = self::rewrite_shortcodes( $item );
			} elseif ( is_array( $item ) ) {
				$value[ $key ] = self::rewrite_in_array( $item );
			}
		}
		return $value;
	}
}
