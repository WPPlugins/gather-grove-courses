<?php
/**
 * Read-only listing of the site's GG Forms forms.
 *
 * @package GatherGrove\Courses\Support
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Support;

use wpdb;

/**
 * The **one sanctioned Forms table read** (CLAUDE.md — Forms traffic is hook
 * payloads and shortcodes only, never Forms classes; the single exception is
 * listing forms for an authoring picker). Centralised here so that exception
 * stays literally one place, now that two surfaces need it: the course-settings
 * application-form select and the lesson builder's form block.
 *
 * Returns an empty list when Forms is absent — the table-existence probe means a
 * site without Forms degrades to "no forms to choose from" rather than a DB error.
 */
final class FormsCatalog {

	public function __construct( private readonly wpdb $wpdb ) {}

	/**
	 * The site's forms as `uuid => title`, alphabetical. Empty when the Forms
	 * table doesn't exist.
	 *
	 * @return array<string, string>
	 */
	public function options(): array {
		$wpdb  = $this->wpdb;
		$table = $wpdb->prefix . 'gg_forms_forms';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cross-plugin table presence probe (conventions: table reads only).
		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read-only listing off the Forms-owned table; table from prefix.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT uuid, title FROM %i ORDER BY title ASC', $table ), ARRAY_A );

		$options = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$options[ (string) $row['uuid'] ] = (string) $row['title'];
		}

		return $options;
	}
}
