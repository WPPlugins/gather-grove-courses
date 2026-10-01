<?php
/**
 * One-click starter page + Theme Builder template importer.
 *
 * @package GatherGrove\Courses\Admin
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Admin;

use GatherGrove\Core\Settings\SettingsManager;
use GatherGrove\Courses\Library\ClassroomSection;
use GatherGrove\Courses\PostTypes\CoursePostType;

defined( 'ABSPATH' ) || exit;

/**
 * Creates the pages a studio needs to actually reach Courses — the Classroom
 * page first among them — plus the Elementor Theme Builder templates (single /
 * loop item / archive) bound to `ggrove_course`.
 * The Classroom page's URL is written back into settings so the suite's shared
 * member shell grows its Classroom tab automatically.
 *
 * **Why this exists.** Courses already shipped a `general.classroom_page_url`
 * setting and a `[gather_grove_courses_library]` shortcode, and
 * {@see \GatherGrove\Courses\Library\LibraryController} documents the Classroom
 * page as "an ordinary theme-owned page holding [gather_grove_courses_library]" — but
 * nothing ever created that page. That is the exact failure
 * {@see SettingsPage::render_classroom_row()} warns about in its own docblock:
 * a capability with no surface a real person reaches it through. This is the
 * surface.
 *
 * Existing pages/templates (matched by our own meta key, then by slug) are reused
 * rather than duplicated — a re-run backfills missing settings URLs and never
 * clobbers a studio's edits.
 *
 * Theme Builder templates require Elementor Pro. Without it the posts would be
 * created but never render, so they are skipped with a note.
 */
final class StarterPageImporter {

	/**
	 * Option flag set by import() when Theme Builder templates were created, so
	 * the NEXT request rebuilds the conditions cache. See
	 * {@see maybe_flush_theme_conditions()} for why it cannot be done inline.
	 */
	private const CONDITIONS_FLUSH_FLAG = 'gather_grove_courses_starter_conditions_flush_pending';

	/**
	 * Meta key stamped on every page this importer creates. The dedup marker, and
	 * the hook {@see \GatherGrove\Courses\Frontend\StarterPages} keys its body
	 * class + scaffold stylesheet off.
	 */
	public const PAGE_KEY_META = '_gg_courses_starter_page_key';

	/**
	 * Meta key stamped on every Theme Builder template this importer creates.
	 * Keyed per TEMPLATE, not per CPT — one CPT backs three templates here, so a
	 * CPT-keyed lookup would collide.
	 */
	public const TEMPLATE_KEY_META = '_gg_courses_starter_template_key';

	/**
	 * Rebuilds the Theme Builder conditions cache on the request AFTER an import.
	 *
	 * ⚠ **This cannot be done in the request that creates the templates.**
	 * Elementor registers a CPT's archive sub-condition lazily, and that
	 * registration is not complete during the creation request — so an inline
	 * `regenerate()` drops the archive condition and keeps only the singular one.
	 * The symptom is a studio having to open each template and re-save its display
	 * conditions by hand before it binds. A fresh request registers the full tree
	 * cleanly, so the work happens here, on the next `wp_loaded`.
	 *
	 * No-op unless import() set the flag. Runs on the first admin OR front-end
	 * request after the import, then clears the flag.
	 */
	public static function maybe_flush_theme_conditions(): void {
		if ( ! get_option( self::CONDITIONS_FLUSH_FLAG ) ) {
			return;
		}

		// Clear FIRST so a fatal inside the (third-party) regenerate cannot wedge
		// every subsequent request into retrying it forever.
		delete_option( self::CONDITIONS_FLUSH_FLAG );

		if ( ! class_exists( '\\ElementorPro\\Modules\\ThemeBuilder\\Module' ) ) {
			return;
		}

		$module = \ElementorPro\Modules\ThemeBuilder\Module::instance();
		if ( ! $module || ! method_exists( $module, 'get_conditions_manager' ) ) {
			return;
		}

		$manager = $module->get_conditions_manager();
		if ( method_exists( $manager, 'register_conditions' ) ) {
			$manager->register_conditions();
		}
		if ( method_exists( $manager, 'get_cache' ) ) {
			$manager->get_cache()->regenerate();
		}
		// Drop the in-memory per-location memo so THIS request re-reads the
		// freshly-rebuilt cache, rather than the heal only landing next time.
		if ( method_exists( $manager, 'clear_location_cache' ) ) {
			$manager->clear_location_cache();
		}
	}

	/**
	 * True when the stored URL resolves to a currently-published page. Lets the
	 * settings screen tell "never imported" from "imported, then deleted".
	 */
	public static function url_points_to_published_page( string $url ): bool {
		if ( '' === trim( $url ) ) {
			return false;
		}

		$post_id = url_to_postid( $url );
		if ( $post_id <= 0 ) {
			return false;
		}

		return 'publish' === get_post_status( $post_id );
	}

	/**
	 * Runs the import.
	 *
	 * @param int  $parent_id    Optional parent page for the created pages. Does
	 *                           not apply to Theme Builder templates.
	 * @param bool $create_learn When true, also builds the optional landing page
	 *                           where one is available. Default false.
	 *
	 * @return array{success:bool, message:string, items:array<int,array<string,mixed>>}
	 */
	public static function import( int $parent_id = 0, bool $create_learn = false ): array {
		$items            = array();
		$skipped_messages = array();

		// ORDER MATTERS when more pages join the list: a page that links to
		// another by key must be built after the page it links to.
		$pages = array(
			array(
				'key'      => 'classroom',
				'title'    => __( 'Classroom', 'gather-grove-courses' ),
				'slug'     => 'classroom',
				'heading'  => __( 'Classroom', 'gather-grove-courses' ),
				'subtitle' => __( 'Everything you are learning, in one place.', 'gather-grove-courses' ),
			),
		);
		

		$page_ids_by_key = array();

		foreach ( $pages as $p ) {
			$elements = self::get_page_elements( $p['key'], $p['heading'], $p['subtitle'] );
			$result   = self::create_or_get_page( $p['key'], $p['title'], $p['slug'], $elements, $parent_id );

			if ( 0 === $result['id'] ) {
				continue;
			}

			$page_ids_by_key[ $p['key'] ] = $result['id'];
			update_post_meta( $result['id'], self::PAGE_KEY_META, $p['key'] );

			$items[] = array(
				'key'      => $p['key'],
				'type'     => 'page',
				'id'       => $result['id'],
				'title'    => $p['title'],
				'url'      => get_permalink( $result['id'] ),
				'edit_url' => get_edit_post_link( $result['id'], 'raw' ),
				'status'   => $result['created'] ? 'created' : 'existing',
			);
		}

		// The one settings write. Always attempted — a re-run backfills the URL
		// from an existing Classroom page, which is how a studio that deleted the
		// setting (but kept the page) gets its shell tab back.
		if ( isset( $page_ids_by_key['classroom'] ) ) {
			SettingsManager::for( 'gather_grove_courses' )->set(
				ClassroomSection::KEY_CLASSROOM_URL,
				(string) get_permalink( $page_ids_by_key['classroom'] )
			);
		}

		

		// ── Category B: Theme Builder templates ─────────────────────────────
		// Loop item FIRST — the archive's loop grid references it by post id.
		$templates = array(
			array(
				'key'   => 'course_loop_item',
				'title' => __( 'Course Card — Loop Item', 'gather-grove-courses' ),
				'slug'  => 'gg-courses-loop-course',
				'type'  => 'loop-item',
			),
			array(
				'key'   => 'course_template',
				'title' => __( 'Course — Default', 'gather-grove-courses' ),
				'slug'  => 'gg-courses-tmpl-course',
				'type'  => 'single',
			),
			array(
				'key'           => 'course_archive',
				'title'         => __( 'Courses — Archive', 'gather-grove-courses' ),
				'slug'          => 'gg-courses-tmpl-course-archive',
				'type'          => 'archive',
				'loop_item_key' => 'course_loop_item',
			),
		);

		$created_template_conditions = array();
		$template_ids_by_key         = array();

		foreach ( $templates as $t ) {
			if ( ! defined( 'ELEMENTOR_PRO_VERSION' ) ) {
				// Loop items are invisible plumbing — the archive's skipped line
				// already tells the studio what they are missing.
				if ( 'loop-item' !== $t['type'] ) {
					$items[]            = array(
						'key'    => $t['key'],
						'type'   => 'template',
						'title'  => $t['title'],
						'status' => 'skipped',
						'reason' => __( 'Elementor Pro is required for Theme Builder templates.', 'gather-grove-courses' ),
					);
					$skipped_messages[] = $t['title'];
				}
				continue;
			}

			if ( 'archive' === $t['type'] ) {
				$elements = self::get_archive_template_elements(
					(int) ( $template_ids_by_key[ $t['loop_item_key'] ] ?? 0 )
				);
			} elseif ( 'loop-item' === $t['type'] ) {
				$elements = self::get_loop_item_elements();
			} else {
				$elements = self::get_single_template_elements();
			}

			$result                           = self::create_or_get_template( $t['key'], $t['title'], $t['slug'], $t['type'], $elements );
			$template_ids_by_key[ $t['key'] ] = $result['id'];

			if ( 'loop-item' === $t['type'] || 0 === $result['id'] ) {
				continue;
			}

			if ( $result['created'] ) {
				$created_template_conditions[] = array(
					'id'   => $result['id'],
					'type' => $t['type'],
				);
			}

			$items[] = array(
				'key'      => $t['key'],
				'type'     => 'template',
				'id'       => $result['id'],
				'title'    => $t['title'],
				'edit_url' => get_edit_post_link( $result['id'], 'raw' ),
				'status'   => $result['created'] ? 'created' : 'existing',
			);
		}

		// Persist conditions through the Theme Builder's OWN manager so the
		// conditions-cache option is regenerated. A raw `_elementor_conditions`
		// meta write is invisible to the front-end location resolver.
		if ( ! empty( $created_template_conditions ) && class_exists( '\\ElementorPro\\Modules\\ThemeBuilder\\Module' ) ) {
			$module = \ElementorPro\Modules\ThemeBuilder\Module::instance();
			if ( $module && method_exists( $module, 'get_conditions_manager' ) ) {
				// So a CPT archive is routable and its archive sub-condition can
				// register at all.
				flush_rewrite_rules( false );

				$manager = $module->get_conditions_manager();
				foreach ( $created_template_conditions as $entry ) {
					$condition = ( 'archive' === $entry['type'] )
						? array( 'include', 'archive', CoursePostType::POST_TYPE . '_archive' )
						: array( 'include', 'singular', CoursePostType::POST_TYPE );
					$manager->save_conditions( $entry['id'], array( $condition ) );
				}

				// Authoritative rebuild is deferred to the next request — see
				// maybe_flush_theme_conditions().
				update_option( self::CONDITIONS_FLUSH_FLAG, 1, false );
			}
		}

		$created_count = count( array_filter( $items, static fn ( $i ) => 'created' === ( $i['status'] ?? '' ) ) );

		if ( 0 === $created_count ) {
			$message = __( 'Everything already exists. Any missing URLs have been written to Settings.', 'gather-grove-courses' );
		} else {
			$message = sprintf(
				/* translators: %d: number of created items. */
				_n( '%d item created.', '%d items created.', $created_count, 'gather-grove-courses' ),
				$created_count
			);
		}

		if ( ! empty( $skipped_messages ) ) {
			$message .= ' ' . sprintf(
				/* translators: %s: comma-separated list of skipped item titles. */
				__( 'Skipped: %s.', 'gather-grove-courses' ),
				implode( ', ', $skipped_messages )
			);
		}

		return array(
			'success' => true,
			'message' => $message,
			'items'   => $items,
		);
	}

	// -------------------------------------------------------------------------
	// Creation machinery
	// -------------------------------------------------------------------------

	/**
	 * Finds an existing starter page by our meta key, regardless of parent or
	 * slug. Trashed pages are excluded so a deliberately deleted starter page is
	 * recreated on the next run.
	 */
	private static function find_starter_page_by_key( string $key ): ?\WP_Post {
		$pages = get_posts(
			array(
				'post_type'   => 'page',
				'post_status' => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'meta_key'    => self::PAGE_KEY_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'  => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'numberposts' => 1,
				'orderby'     => 'ID',
				'order'       => 'ASC',
			)
		);

		return $pages[0] ?? null;
	}

	/**
	 * Finds an existing importer-created template by our meta key.
	 */
	private static function find_starter_template_by_key( string $key ): ?\WP_Post {
		$templates = get_posts(
			array(
				'post_type'   => 'elementor_library',
				'post_status' => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'meta_key'    => self::TEMPLATE_KEY_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'  => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'numberposts' => 1,
				'orderby'     => 'ID',
				'order'       => 'ASC',
			)
		);

		return $templates[0] ?? null;
	}

	/**
	 * Creates a page, or returns an existing one untouched.
	 *
	 * Resolution order is meta key FIRST, then bare slug. The meta lookup is
	 * parent-independent and slug-drift-proof; a slug-only lookup misses pages
	 * nested under a parent and happily creates `-2` duplicates on every re-run.
	 *
	 * @return array{id:int, created:bool}
	 */
	private static function create_or_get_page( string $key, string $title, string $slug, array $elements, int $parent_id ): array {
		$existing = self::find_starter_page_by_key( $key );
		if ( $existing instanceof \WP_Post ) {
			return array(
				'id'      => (int) $existing->ID,
				'created' => false,
			);
		}

		// Fallback: covers a page a studio hand-created at the canonical slug
		// before ever running the importer. Reused, never overwritten.
		$by_path = get_page_by_path( $slug, OBJECT, 'page' );
		if ( $by_path instanceof \WP_Post && 'trash' !== $by_path->post_status ) {
			return array(
				'id'      => (int) $by_path->ID,
				'created' => false,
			);
		}

		$post_id = wp_insert_post(
			array(
				'post_title'   => $title,
				'post_name'    => $slug,
				'post_status'  => 'publish',
				'post_type'    => 'page',
				'post_parent'  => $parent_id,
				'post_content' => '',
			)
		);

		if ( ! $post_id || is_wp_error( $post_id ) ) {
			return array(
				'id'      => 0,
				'created' => false,
			);
		}

		update_post_meta( (int) $post_id, '_wp_page_template', 'elementor_header_footer' );
		self::write_elementor_data( (int) $post_id, $elements, 'wp-page' );

		return array(
			'id'      => (int) $post_id,
			'created' => true,
		);
	}

	/**
	 * Maps our template `type` to the `_elementor_template_type` the document
	 * system expects.
	 */
	private static function elementor_template_type_for( string $type ): string {
		return match ( $type ) {
			'archive'   => 'archive',
			'loop-item' => 'loop-item',
			default     => 'single-post',
		};
	}

	/**
	 * Creates a Theme Builder template, or returns an existing one untouched.
	 *
	 * Only ever reuses templates THIS importer made (or one sitting at our exact
	 * slug) — a studio's own hand-built course template carries no marker and is
	 * never reused or clobbered.
	 *
	 * @return array{id:int, created:bool}
	 */
	private static function create_or_get_template( string $key, string $title, string $slug, string $type, array $elements ): array {
		$existing = self::find_starter_template_by_key( $key );
		if ( $existing instanceof \WP_Post ) {
			return array(
				'id'      => (int) $existing->ID,
				'created' => false,
			);
		}

		$by_path = get_page_by_path( $slug, OBJECT, 'elementor_library' );
		if ( $by_path instanceof \WP_Post && 'trash' !== $by_path->post_status ) {
			// Backfill the marker so the next run resolves by key directly.
			update_post_meta( (int) $by_path->ID, self::TEMPLATE_KEY_META, $key );

			return array(
				'id'      => (int) $by_path->ID,
				'created' => false,
			);
		}

		$post_id = wp_insert_post(
			array(
				'post_title'   => $title,
				'post_name'    => $slug,
				'post_status'  => 'publish',
				'post_type'    => 'elementor_library',
				'post_content' => '',
			)
		);

		if ( ! $post_id || is_wp_error( $post_id ) ) {
			return array(
				'id'      => 0,
				'created' => false,
			);
		}

		self::write_elementor_data( (int) $post_id, $elements, self::elementor_template_type_for( $type ) );
		update_post_meta( (int) $post_id, self::TEMPLATE_KEY_META, $key );

		return array(
			'id'      => (int) $post_id,
			'created' => true,
		);
	}

	/**
	 * Writes the Elementor meta required to render a page or template.
	 *
	 * ⚠ `_elementor_data` must be `wp_slash()`ed — `update_post_meta()` unslashes
	 * on the way in, and JSON is full of backslashes. Skipping it corrupts every
	 * escaped character in the tree.
	 */
	private static function write_elementor_data( int $post_id, array $elements, string $template_type ): void {
		update_post_meta( $post_id, '_elementor_edit_mode', 'builder' );
		update_post_meta( $post_id, '_elementor_template_type', $template_type );
		update_post_meta(
			$post_id,
			'_elementor_version',
			defined( 'ELEMENTOR_VERSION' ) ? ELEMENTOR_VERSION : '3.0.0'
		);
		update_post_meta(
			$post_id,
			'_elementor_data',
			wp_slash( (string) wp_json_encode( $elements ) )
		);
	}

	// -------------------------------------------------------------------------
	// Page element trees
	// -------------------------------------------------------------------------

	/**
	 * Permalink of an already-created starter page, or '' when it does not exist.
	 * Lets one starter page link to another without threading ids through every
	 * builder — and keeps working on a re-run, when the pages already exist.
	 */
	private static function page_url_for_key( string $key ): string {
		$page = self::find_starter_page_by_key( $key );

		return ( $page instanceof \WP_Post ) ? (string) get_permalink( $page ) : '';
	}

	/**
	 * The element tree for a functional page: a branded hero band over the
	 * surface itself, drawn by its shortcode.
	 */
	private static function get_page_elements( string $key, string $heading, string $subtitle ): array {
		$children = array( self::hero_section( $heading, $subtitle ) );

		$body = 'classroom' === $key ? array( self::shortcode_widget( '[gather_grove_courses_library]' ) ) : array();
		

		$children[] = self::widget_section( $body );

		return $children;
	}

	// -------------------------------------------------------------------------
	// Theme Builder element trees
	// -------------------------------------------------------------------------

	/**
	 * The single-course template: a dynamic hero band over the course's own
	 * content.
	 *
	 * ⚠ **`theme-post-content` is load-bearing, not decoration.** A Theme Builder
	 * single template replaces the theme's template entirely, so ONLY what is in
	 * this tree renders. The lesson player is injected by
	 * {@see \GatherGrove\Courses\Frontend\PlayerController} through the
	 * `the_content` filter — which fires when the Post Content widget renders.
	 * Remove that widget and the course page loses the player completely while
	 * still looking like a designed page.
	 *
	 * Deliberately lean below the hero: the player already draws its own sidebar
	 * with progress and lesson navigation, so adding the Curriculum or Progress
	 * Ring widgets here would render the same information twice.
	 */
	private static function get_single_template_elements(): array {
		return array(
			self::template_hero_section(
				self::dynamic_heading( 'gg_course_title', 'h1', __( 'Course title', 'gather-grove-courses' ), 'gg-courses-starter-hero__title' ),
				array(
					self::dynamic_heading( 'gg_course_lesson_count', 'div', __( '12 lessons', 'gather-grove-courses' ), 'gg-courses-starter-meta__item' ),
					self::dynamic_heading( 'gg_course_module_count', 'div', __( '4 modules', 'gather-grove-courses' ), 'gg-courses-starter-meta__item' ),
					self::dynamic_heading( 'gg_course_instructor', 'div', __( 'Instructor', 'gather-grove-courses' ), 'gg-courses-starter-meta__item' ),
				)
			),
			self::widget_section(
				array( self::widget( 'theme-post-content' ) ),
			),
		);
	}

	/**
	 * The loop-item card: one course, composed ENTIRELY from dynamic tags.
	 *
	 * ⚠ **Not built from `gg_course_card`, and that is the whole point.** Every
	 * Courses widget resolves its course via `AbstractCoursesWidget::resolve_course_id()`,
	 * which falls back to the queried object only on `is_singular( ggrove_course )`.
	 * Inside a loop item on an archive that is false, so the widget resolves course
	 * 0 — which draws a sample in the editor and renders NOTHING on the front end.
	 * A card built from the widget previews perfectly and ships blank. The dynamic
	 * tags lead with `get_the_ID()`, which reads the post the loop just set up, so
	 * they are the resolution that survives a loop.
	 */
	private static function get_loop_item_elements(): array {
		$card = self::container(
			'gg-courses-loop-card',
			array(
				self::dynamic_image( 'gg_course_image', 'gg-courses-loop-card__media' ),
				self::dynamic_heading(
					'gg_course_title',
					'h3',
					__( 'Course title', 'gather-grove-courses' ),
					'gg-courses-loop-card__title',
					'left',
					'gg_course_url'
				),
				self::container(
					'gg-courses-loop-card__meta',
					array(
						self::dynamic_heading( 'gg_course_lesson_count', 'div', __( '12 lessons', 'gather-grove-courses' ), 'gg-courses-starter-meta__item', 'left' ),
						self::dynamic_heading( 'gg_course_viewer_status', 'div', __( 'In progress', 'gather-grove-courses' ), 'gg-courses-loop-card__badge', 'left' ),
					),
					true
				),
				self::dynamic_text( 'gg_course_description', 'gg-courses-loop-card__excerpt' ),
				self::dynamic_button( __( 'View course', 'gather-grove-courses' ), 'gg_course_url', 'gg-courses-loop-card__cta' ),
			),
			true
		);

		return array( $card );
	}

	/**
	 * The course archive: a hero band over a loop grid bound to the loop item.
	 *
	 * A loop-item id of 0 means the loop item could not be created; the grid is
	 * still written (Elementor renders its own fallback skin) rather than leaving
	 * the archive empty.
	 */
	private static function get_archive_template_elements( int $loop_item_id ): array {
		return array(
			self::hero_section(
				__( 'Courses', 'gather-grove-courses' ),
				__( 'Everything on offer, all in one place.', 'gather-grove-courses' )
			),
			self::widget_section(
				array( self::loop_grid_widget( $loop_item_id ) )
			),
		);
	}

	// -------------------------------------------------------------------------
	// Low-level element builders
	// -------------------------------------------------------------------------

	/**
	 * A container element carrying a scaffold CSS class.
	 *
	 * ⚠ **Field-name trap:** Elementor CONTAINERS use `css_classes` (no leading
	 * underscore); WIDGETS use `_css_classes` (with one). They are not
	 * interchangeable, and the wrong one is silently dropped — the element renders
	 * with no class and the stylesheet appears broken.
	 */
	private static function container( string $css_class, array $children, bool $is_inner = false, string $content_width = 'boxed' ): array {
		return array(
			'id'       => wp_generate_uuid4(),
			'elType'   => 'container',
			'settings' => array(
				'content_width' => $content_width,
				'css_classes'   => $css_class,
			),
			'elements' => $children,
			'isInner'  => $is_inner,
		);
	}

	/**
	 * Boxed section holding a page's functional widget(s), with the top padding
	 * trimmed because a hero band always sits directly above.
	 */
	private static function widget_section( array $children ): array {
		$section                        = self::container( 'gg-courses-starter-section', $children );
		$section['settings']['padding'] = array(
			'top'      => '40',
			'right'    => '20',
			'bottom'   => '80',
			'left'     => '20',
			'unit'     => 'px',
			'isLinked' => false,
		);

		return $section;
	}

	/**
	 * Full-bleed hero band: a full-width outer container so the background runs
	 * edge to edge, holding a boxed inner container with an H1 and a subtitle.
	 * All colour and spacing lives in `starter.css`, token-driven, so the band
	 * inherits the studio brand rather than baking values in.
	 */
	private static function hero_section( string $title, string $subtitle ): array {
		$inner = self::container(
			'gg-courses-starter-hero__inner',
			array(
				self::widget(
					'heading',
					array(
						'title'       => $title,
						'header_size' => 'h1',
						'align'       => 'center',
					)
				),
				self::text_widget( '<p>' . esc_html( $subtitle ) . '</p>', 'gg-courses-starter-hero__sub' ),
			),
			true
		);

		return self::container( 'gg-courses-starter-hero', array( $inner ), false, 'full' );
	}

	/**
	 * Theme Builder hero band for the single-course template. Same shape as
	 * {@see hero_section()} but its children are dynamic-tag-bound widgets, and it
	 * carries the `--template` modifier so its CSS rides the CPT-single body class
	 * rather than the starter-page one.
	 *
	 * Each meta item is its own heading bound to one tag, so an empty value renders
	 * nothing and is collapsed by CSS — a course with no instructor set simply
	 * shows one fewer item instead of a stray separator.
	 *
	 * @param array            $title H1 heading widget (dynamic).
	 * @param array<int,array> $meta  Inline meta widgets (may be empty).
	 */
	private static function template_hero_section( array $title, array $meta ): array {
		$inner_children = array( $title );

		if ( ! empty( $meta ) ) {
			$inner_children[] = self::container( 'gg-courses-starter-meta', $meta, true, 'full' );
		}

		$inner = self::container( 'gg-courses-starter-hero__inner', $inner_children, true );

		return self::container(
			'gg-courses-starter-hero gg-courses-starter-hero--template',
			array( $inner ),
			false,
			'full'
		);
	}

	/**
	 * "How it works" strip — a heading over a row of equal steps, laid out as a
	 * responsive flex row by `starter.css`.
	 *
	 * @param array<int,array{0:string,1:string}> $steps [ [title, body], … ].
	 */
	private static function steps_strip( string $heading, array $steps ): array {
		$step_children = array();
		foreach ( $steps as $step ) {
			$step_children[] = self::container(
				'gg-courses-starter-step',
				array(
					self::widget(
						'heading',
						array(
							'title'       => $step[0],
							'header_size' => 'h3',
							'align'       => 'center',
						)
					),
					self::text_widget( '<p>' . esc_html( $step[1] ) . '</p>' ),
				),
				true,
				'full'
			);
		}

		$row = self::container( 'gg-courses-starter-steps__row', $step_children, true, 'full' );

		$row['settings']['flex_direction'] = 'row';

		return self::container(
			'gg-courses-starter-steps',
			array(
				self::widget(
					'heading',
					array(
						'title'       => $heading,
						'header_size' => 'h2',
						'align'       => 'center',
					)
				),
				$row,
			)
		);
	}

	/**
	 * Closing CTA band. An empty `$button_url` still renders the button (Elementor
	 * simply omits the href) rather than dropping the band — the copy is the point,
	 * and a studio fixes the link in the editor.
	 */
	private static function cta_band( string $heading, string $subline, string $button_text, string $button_url ): array {
		return self::container(
			'gg-courses-starter-cta',
			array(
				self::widget(
					'heading',
					array(
						'title'       => $heading,
						'header_size' => 'h2',
						'align'       => 'center',
					)
				),
				self::text_widget( '<p>' . esc_html( $subline ) . '</p>', 'gg-courses-starter-cta__sub' ),
				self::button_widget( $button_text, $button_url ),
			)
		);
	}

	/**
	 * A widget element.
	 */
	private static function widget( string $widget_type, array $settings = array() ): array {
		return array(
			'id'         => wp_generate_uuid4(),
			'elType'     => 'widget',
			'widgetType' => $widget_type,
			'settings'   => $settings,
			'elements'   => array(),
		);
	}

	/**
	 * Text-editor widget. Extra classes go through `_css_classes` — WIDGETS take
	 * the underscore-prefixed key (see {@see container()}).
	 */
	private static function text_widget( string $html, string $extra_classes = '' ): array {
		$settings = array( 'editor' => $html );
		if ( '' !== $extra_classes ) {
			$settings['_css_classes'] = $extra_classes;
		}

		return self::widget( 'text-editor', $settings );
	}

	/**
	 * Centred button. Styling inherits from the studio's Elementor kit — no colour
	 * override here, so the kit's `.elementor-kit-N a` rule never has to be fought.
	 */
	private static function button_widget( string $text, string $url ): array {
		return self::widget(
			'button',
			array(
				'text'  => $text,
				'align' => 'center',
				'link'  => array(
					'url'         => $url,
					'is_external' => '',
					'nofollow'    => '',
				),
			)
		);
	}

	/**
	 * Elementor's native Shortcode widget.
	 */
	private static function shortcode_widget( string $shortcode ): array {
		return self::widget( 'shortcode', array( 'shortcode' => $shortcode ) );
	}

	/**
	 */
	private static function loop_grid_widget( int $loop_item_id ): array {
		return self::widget(
			'loop-grid',
			array(
				'_skin'                => 'post',
				'template_id'          => (string) $loop_item_id,
				'columns'              => 3,
				'columns_tablet'       => 2,
				'columns_mobile'       => 1,
				'posts_per_page'       => 9,
				'post_query_post_type' => CoursePostType::POST_TYPE,
				'column_gap'           => array(
					'size' => 24,
					'unit' => 'px',
				),
				'row_gap'              => array(
					'size' => 24,
					'unit' => 'px',
				),
			)
		);
	}

	/**
	 * Builds the `[elementor-tag …]` shortcode string that binds a control to one
	 * of our dynamic tags via the `__dynamic__` settings key.
	 *
	 * None of the Courses tags take settings, so the payload is always an encoded
	 * empty object. The `%%7B%%7D` collapses to `%7B%7D` (url-encoded `{}`) after
	 * sprintf — doubling the percent signs is required, not a typo.
	 */
	private static function dynamic_tag( string $tag_name ): string {
		$id = substr( str_replace( '-', '', wp_generate_uuid4() ), 0, 7 );

		return sprintf( '[elementor-tag id="%s" name="%s" settings="%%7B%%7D"]', $id, $tag_name );
	}

	/**
	 * Native Heading widget bound to a dynamic tag. The static `title` stays as the
	 * editor-time fallback Elementor shows when the dynamic value is empty; the
	 * live front end renders the tag. A studio can detach the binding or restyle
	 * the heading from the panel — nothing here is bespoke.
	 *
	 * Passing `$link_tag` makes the heading a link with its href bound to a URL
	 * tag. The Heading widget's own `link` control is the reliable way to do that
	 * across Elementor versions — older builds do not expose a container `link`.
	 */
	private static function dynamic_heading( string $tag_name, string $header_size, string $fallback, string $css_class = '', string $align = 'center', string $link_tag = '' ): array {
		$settings = array(
			'title'       => $fallback,
			'header_size' => $header_size,
			'align'       => $align,
			'__dynamic__' => array(
				'title' => self::dynamic_tag( $tag_name ),
			),
		);

		if ( '' !== $link_tag ) {
			$settings['link']                = array(
				'url'         => '',
				'is_external' => '',
				'nofollow'    => '',
			);
			$settings['__dynamic__']['link'] = self::dynamic_tag( $link_tag );
		}

		if ( '' !== $css_class ) {
			$settings['_css_classes'] = $css_class;
		}

		return self::widget( 'heading', $settings );
	}

	/**
	 * Native Image widget bound to an IMAGE-category tag. The static image is
	 * empty so the editor shows Elementor's placeholder; a course with no featured
	 * image emits no `<img>` at all on the front end, which the card CSS treats as
	 * the designed empty state.
	 */
	private static function dynamic_image( string $tag_name, string $css_class = '' ): array {
		$settings = array(
			'image'       => array(
				'url' => '',
				'id'  => '',
			),
			'align'       => 'center',
			'__dynamic__' => array(
				'image' => self::dynamic_tag( $tag_name ),
			),
		);

		if ( '' !== $css_class ) {
			$settings['_css_classes'] = $css_class;
		}

		return self::widget( 'image', $settings );
	}

	/**
	 * Text-editor widget bound to a TEXT-category tag.
	 */
	private static function dynamic_text( string $tag_name, string $css_class = '' ): array {
		$settings = array(
			'editor'      => '',
			'__dynamic__' => array(
				'editor' => self::dynamic_tag( $tag_name ),
			),
		);

		if ( '' !== $css_class ) {
			$settings['_css_classes'] = $css_class;
		}

		return self::widget( 'text-editor', $settings );
	}

	/**
	 * Button whose href is bound to a URL-category tag. The label stays static.
	 */
	private static function dynamic_button( string $text, string $url_tag, string $css_class = '' ): array {
		$settings = array(
			'text'        => $text,
			'align'       => 'left',
			'link'        => array(
				'url'         => '',
				'is_external' => '',
				'nofollow'    => '',
			),
			'__dynamic__' => array(
				'link' => self::dynamic_tag( $url_tag ),
			),
		);

		if ( '' !== $css_class ) {
			$settings['_css_classes'] = $css_class;
		}

		return self::widget( 'button', $settings );
	}
}
