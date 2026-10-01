<?php
/**
 * Front-end chrome for importer-created starter pages and course templates.
 *
 * @package GatherGrove\Courses\Frontend
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Frontend;

use GatherGrove\Courses\Admin\StarterPageImporter;
use GatherGrove\Courses\PostTypes\CoursePostType;

defined( 'ABSPATH' ) || exit;

/**
 * Stamps the body classes the starter scaffold's CSS hangs off, and loads that
 * stylesheet only where it can matter.
 *
 * **Why a body class rather than the container's own class.** The importer does
 * set `css_classes` on each container, but Elementor's front-end renderer has not
 * honoured that reliably on nested containers across versions — the class is
 * silently dropped and the page renders unstyled, which reads as a CSS bug and
 * gets hunted for in the wrong file. A `body_class` filter is computed by us on
 * every render and cannot be dropped by the builder, so the scaffold selectors
 * are anchored to something that is always there.
 *
 * Two scopes, deliberately separate:
 *   - `gg-courses-starter-page` (+ a per-page modifier) on pages carrying the
 *     importer's meta key.
 *   - `gg-courses-starter-template` on any singular course, because the single
 *     template's hero is scoped to that rather than to a page meta the CPT never
 *     carries.
 */
final class StarterPages {

	/**
	 * Stylesheet handle for the starter scaffold.
	 */
	public const STYLE_HANDLE = 'gather-grove-courses-starter';

	public function __construct( private readonly FrontendAssets $assets ) {}

	public function register_hooks(): void {
		add_filter( 'body_class', array( $this, 'add_body_classes' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'maybe_enqueue' ) );
	}

	/**
	 * The starter-page key for the current request, or '' when this is not one.
	 */
	private function current_page_key(): string {
		if ( ! is_page() ) {
			return '';
		}

		$post_id = (int) get_queried_object_id();
		if ( $post_id <= 0 ) {
			return '';
		}

		return (string) get_post_meta( $post_id, StarterPageImporter::PAGE_KEY_META, true );
	}

	/**
	 * Adds the scaffold body classes.
	 *
	 * @param string[] $classes Classes assembled by WordPress.
	 * @return string[]
	 */
	public function add_body_classes( array $classes ): array {
		$key = $this->current_page_key();
		if ( '' !== $key ) {
			$classes[] = 'gg-courses-starter-page';
			$classes[] = 'gg-courses-starter-page--' . sanitize_html_class( $key );
		}

		if ( is_singular( CoursePostType::POST_TYPE ) ) {
			$classes[] = 'gg-courses-starter-template';
		}

		return $classes;
	}

	/**
	 * Loads the scaffold stylesheet on starter pages and course singles only.
	 *
	 * Depends on the token handle so the scaffold's `var(--gg-color-*)` references
	 * resolve against the studio's palette rather than falling back to the
	 * literals baked into the sheet.
	 */
	public function maybe_enqueue(): void {
		if ( '' === $this->current_page_key() && ! is_singular( CoursePostType::POST_TYPE ) ) {
			return;
		}

		wp_enqueue_style(
			self::STYLE_HANDLE,
			GATHER_GROVE_COURSES_URL . 'assets/css/frontend/starter.css',
			array( $this->assets->ensure_tokens() ),
			GATHER_GROVE_COURSES_VERSION
		);
	}
}
