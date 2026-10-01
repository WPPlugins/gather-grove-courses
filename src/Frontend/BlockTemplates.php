<?php
/**
 * Plugin block templates for courses on block themes.
 *
 * @package GatherGrove\Courses\Frontend
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Frontend;

use GatherGrove\Courses\PostTypes\CoursePostType;

defined( 'ABSPATH' ) || exit;

/**
 * Registers `single-ggrove_course` and `archive-ggrove_course` block templates
 * (1.39.1), so a course on a block theme stops borrowing the theme's generic
 * blog templates. On Twenty Twenty-Five that meant an empty "Written by … in"
 * byline, post navigation to the neighbouring course, a comments area, and a
 * "More posts" list of blog posts under the lesson player; the archive listed
 * every course's full content with a post date.
 *
 * The single template is the theme's own header and footer template parts, the
 * title, the featured image and **post content** — the player is injected
 * through `the_content` ({@see PlayerController::render_into_content()}), so
 * post content is load-bearing and must stay.
 *
 * Precedence is WordPress's, not ours: a theme that ships its own
 * `single-ggrove_course.html` / `archive-ggrove_course.html` wins (core's
 * `get_block_templates()` drops a registered template whose slug a theme file
 * provides), and a copy the studio customised in the Site Editor wins over
 * both. Classic themes are left alone — the templates are only registered when
 * the active theme is a block theme, so a classic theme that opted into
 * `block-templates` support keeps its PHP templates. Elementor Pro's Theme
 * Builder takes over `template_include` itself and is unaffected.
 */
final class BlockTemplates {

	/**
	 * Template-name namespace: the plugin slug.
	 */
	public const PLUGIN_NAMESPACE = 'gather-grove-courses';

	/**
	 * Hook the registration.
	 */
	public function register_hooks(): void {
		add_action( 'init', array( $this, 'register' ), 20 );
	}

	/**
	 * Register both templates, on block themes only.
	 */
	public function register(): void {
		if ( ! function_exists( 'register_block_template' ) || ! function_exists( 'wp_is_block_theme' ) || ! wp_is_block_theme() ) {
			return;
		}

		$registry = \WP_Block_Templates_Registry::get_instance();

		$single = self::PLUGIN_NAMESPACE . '//single-' . CoursePostType::POST_TYPE;
		if ( ! $registry->is_registered( $single ) ) {
			register_block_template(
				$single,
				array(
					'title'       => __( 'Single course', 'gather-grove-courses' ),
					'description' => __( 'A course page: the course title, its featured image and the lesson player, inside your theme’s header and footer.', 'gather-grove-courses' ),
					'content'     => self::single_content(),
					'post_types'  => array( CoursePostType::POST_TYPE ),
				)
			);
		}

		$archive = self::PLUGIN_NAMESPACE . '//archive-' . CoursePostType::POST_TYPE;
		if ( ! $registry->is_registered( $archive ) ) {
			register_block_template(
				$archive,
				array(
					'title'       => __( 'Course catalogue', 'gather-grove-courses' ),
					'description' => __( 'The list of all courses: each course’s image, title and summary, inside your theme’s header and footer.', 'gather-grove-courses' ),
					'content'     => self::archive_content(),
				)
			);
		}
	}

	/**
	 * Block markup for a single course.
	 */
	public static function single_content(): string {
		return '<!-- wp:template-part {"slug":"header"} /-->

<!-- wp:group {"tagName":"main","style":{"spacing":{"margin":{"top":"var:preset|spacing|60"}}},"layout":{"type":"constrained"}} -->
<main class="wp-block-group" style="margin-top:var(--wp--preset--spacing--60)">
	<!-- wp:group {"align":"full","style":{"spacing":{"padding":{"top":"var:preset|spacing|60","bottom":"var:preset|spacing|60"}}},"layout":{"type":"constrained"}} -->
	<div class="wp-block-group alignfull" style="padding-top:var(--wp--preset--spacing--60);padding-bottom:var(--wp--preset--spacing--60)">
		<!-- wp:post-title {"level":1} /-->
		<!-- wp:post-featured-image {"aspectRatio":"21/9"} /-->
		<!-- wp:post-content {"align":"full","layout":{"type":"constrained"}} /-->
	</div>
	<!-- /wp:group -->
</main>
<!-- /wp:group -->

<!-- wp:template-part {"slug":"footer"} /-->';
	}

	/**
	 * Block markup for the course archive: a three-column grid of cards.
	 */
	public static function archive_content(): string {
		$no_results = esc_html__( 'No courses yet.', 'gather-grove-courses' );

		return '<!-- wp:template-part {"slug":"header"} /-->

<!-- wp:group {"tagName":"main","style":{"spacing":{"margin":{"top":"var:preset|spacing|60"},"padding":{"bottom":"var:preset|spacing|60"}}},"layout":{"type":"constrained"}} -->
<main class="wp-block-group" style="margin-top:var(--wp--preset--spacing--60);padding-bottom:var(--wp--preset--spacing--60)">
	<!-- wp:query-title {"type":"archive","showPrefix":false,"align":"wide"} /-->
	<!-- wp:query {"query":{"perPage":12,"pages":0,"offset":0,"postType":"' . CoursePostType::POST_TYPE . '","order":"desc","orderBy":"date","inherit":true},"align":"wide","layout":{"type":"default"}} -->
	<div class="wp-block-query alignwide">
		<!-- wp:post-template {"style":{"spacing":{"blockGap":"var:preset|spacing|50"}},"layout":{"type":"grid","columnCount":3}} -->
			<!-- wp:post-featured-image {"isLink":true,"aspectRatio":"16/9"} /-->
			<!-- wp:post-title {"level":2,"isLink":true,"fontSize":"large"} /-->
			<!-- wp:post-excerpt {"moreText":"","showMoreOnNewLine":false} /-->
		<!-- /wp:post-template -->
		<!-- wp:query-no-results -->
		<!-- wp:paragraph -->
		<p>' . $no_results . '</p>
		<!-- /wp:paragraph -->
		<!-- /wp:query-no-results -->
		<!-- wp:query-pagination {"paginationArrow":"arrow","layout":{"type":"flex","justifyContent":"space-between"}} -->
			<!-- wp:query-pagination-previous /-->
			<!-- wp:query-pagination-numbers /-->
			<!-- wp:query-pagination-next /-->
		<!-- /wp:query-pagination -->
	</div>
	<!-- /wp:query -->
</main>
<!-- /wp:group -->

<!-- wp:template-part {"slug":"footer"} /-->';
	}
}
