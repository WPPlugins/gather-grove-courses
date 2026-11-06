<?php
/**
 * Registers the ggrove_course custom post type.
 *
 * @package GatherGrove\Courses\PostTypes
 */

declare(strict_types=1);

namespace GatherGrove\Courses\PostTypes;

defined( 'ABSPATH' ) || exit;

/**
 * The Course is the top-level container of the on-demand learning structure
 * (data-model.md §2.5). Open question §10.1 resolved Course → CPT (it gets
 * Elementor templating + the block editor for the course description for free),
 * while Lessons live in the custom `wp_gg_courses_lessons` table for the
 * progress hot path. Modules and the rest of the hierarchy hang off the CPT post
 * ID via that table's `course_id` column.
 *
 * `show_in_menu` is false: the course builder is reached through the Gather
 * Grove Courses admin shell (Admin\Menu / the unified Admin Shell), not the
 * default WP CPT UI — consistent with Booking's ggrove_class CPT.
 *
 * Hooks register from Plugin::boot() via init(); the CPT registers on `init`.
 */
final class CoursePostType {

	/**
	 * The registered post type key.
	 *
	 * `ggrove_`, not `gg_`: WordPress.org rejected the two-character `gg`
	 * prefix across Booking's review rounds, and this key is the same class of
	 * identifier. Booking moved its 8 post types and 4 taxonomies in 1.85.0;
	 * this is the one key Courses owns and it was missed then — the 2026-07-29
	 * sync commit updated a docblock referencing `gg_class` and left this
	 * untouched, so the rename read as done when it was not.
	 *
	 * Changing it moves `wp_posts.post_type` on every course a studio has
	 * created, so it is paired with
	 * {@see \GatherGrove\Courses\Support\Migrations\Migration_008_CoursePostTypeRename}.
	 * Never change this key without a migration.
	 */
	public const POST_TYPE = 'ggrove_course';

	/**
	 * Wire WordPress hooks. Called from Plugin::boot().
	 */
	public function init(): void {
		add_action( 'init', array( $this, 'register' ), 10 );
	}

	/**
	 * Register the post type and its meta.
	 */
	public function register(): void {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'          => $this->labels(),
				'public'          => true,
				'show_in_menu'    => false,
				'show_in_rest'    => true,
				'has_archive'     => true,
				'supports'        => array( 'title', 'editor', 'thumbnail', 'excerpt', 'custom-fields' ),
				'menu_icon'       => 'dashicons-welcome-learn-more',
				'rewrite'         => array(
					'slug'       => 'courses',
					'with_front' => false,
				),
				// 🚨 **The filter this used to promise was never written.**
				//
				// This said "route real authorization through map_meta_cap so
				// editing a course requires gg_manage_courses via the meta-cap
				// filter below" — and there was no filter below, here or in
				// core. With `capability_type => 'post'` the meta caps resolved
				// to WordPress's own `edit_posts` / `edit_others_posts` /
				// `delete_others_posts`, so authorization ran exactly backwards:
				// a WordPress Editor who holds none of Courses' capabilities
				// and sees no Gather Grove menu could edit, retitle, unpublish
				// or delete any course on the site (`ggrove_course` is
				// `show_in_rest`, so `POST /wp-json/wp/v2/ggrove_course/<id>`
				// did it too), while a studio's own gg_admin or gg_manager —
				// who hold `gg_manage_courses` and are the intended authority —
				// could not open the editor at all unless their Booking role
				// happened to also carry `edit_posts`.
				//
				// ⚠ `Activator::STAFF_ROLES` withholds `gg_manage_courses` from
				// `gg_instructor` and gives as its reason that "CoursePostType
				// maps it to full edit/delete on every course on the site" — a
				// security decision resting on this guard. It exists now.
				//
				// Its own cap set, with every primitive named explicitly rather
				// than derived, so nothing is guessed. `read` is deliberately
				// absent: courses are public posts and must stay readable by
				// anyone. `read_private_posts` is not — a private course is
				// staff-only by definition.
				'capability_type' => array( 'gg_course', 'gg_courses' ),
				'map_meta_cap'    => true,
				'capabilities'    => self::capabilities(),
			)
		);

		$this->register_meta();
	}

	/**
	 * Every post-type capability, mapped onto the one capability that means
	 * "may run this studio's courses".
	 *
	 * 🔑 One capability, not a parallel `edit_gg_courses` family. Courses
	 * already has a capability for this — `gg_manage_courses` gates the menu,
	 * every admin screen, every write REST route and the meta `auth_callback`
	 * — and inventing a second set to grant alongside it would mean two
	 * things a studio has to keep in agreement, with the CPT half invisible
	 * until someone tried to edit a course.
	 *
	 * 🚨 **The meta caps are deliberately absent, and adding them breaks the
	 * whole plugin.** `edit_post` / `delete_post` / `read_post` are the three
	 * keys `_post_type_meta_capabilities()` reads (`wp-includes/post.php`),
	 * and for each one it records the reverse mapping
	 * `$post_type_meta_caps[ <our value> ] = <meta cap>`. Point them at
	 * `gg_manage_courses` and `map_meta_cap()`'s default branch starts
	 * rewriting **every** bare `current_user_can( 'gg_manage_courses' )` in
	 * the plugin into `delete_post` — which, with no post to check against,
	 * emits an incorrect-usage notice and resolves to `do_not_allow`. The
	 * menu, every admin screen and every write REST route would go dark for
	 * everyone. Left out, they keep WordPress's derived
	 * `edit_gg_course` / `delete_gg_course` / `read_gg_course` names, which
	 * exist only as `map_meta_cap()` inputs and resolve through the primitives
	 * below. `CourseCapabilitiesTest` caught this.
	 *
	 * @return array<string, string>
	 */
	private static function capabilities(): array {
		$manage = 'gg_manage_courses';

		return array(
			'edit_posts'             => $manage,
			'edit_others_posts'      => $manage,
			'edit_published_posts'   => $manage,
			'edit_private_posts'     => $manage,
			'publish_posts'          => $manage,
			'read_private_posts'     => $manage,
			'delete_posts'           => $manage,
			'delete_others_posts'    => $manage,
			'delete_published_posts' => $manage,
			'delete_private_posts'   => $manage,
			'create_posts'           => $manage,
		);
	}

	/**
	 * Scalar course settings stored as post meta. Structural data (modules,
	 * lessons, enrollments, progress, cohorts) lives in the custom tables; only
	 * course-level configuration lives here so Elementor dynamic tags
	 * (courses-spec §5.5) can read it off the CPT context.
	 */
	private function register_meta(): void {
		$post_type = self::POST_TYPE;
		// ⚠ `show_in_rest` is FALSE, and `auth_callback` is not a substitute
		// for it. `auth_callback` gates writes; REST-exposed meta is readable
		// by anyone who can read the post, and a course is a public post — so
		// an anonymous `GET /wp-json/wp/v2/ggrove_course/<id>` returned the
		// instructor's WordPress user id, the application form's uuid, the
		// Forms-absent fallback and the application page for every published
		// course. None of it is read over REST: the meta box writes it by
		// POST and the Elementor dynamic tags read it server-side with
		// `get_post_meta()`. The two metas added most recently
		// (`gg_course_cohort_application_form_uuids`, `gg_course_resources`)
		// were already registered this way; the older ones had simply never
		// been revisited.
		$common = array(
			'single'        => true,
			'show_in_rest'  => false,
			'auth_callback' => array( $this, 'auth_callback' ),
		);

		register_post_meta(
			$post_type,
			'gg_course_instructor_user_id',
			array_merge(
				$common,
				array(
					'type'              => 'integer',
					// A WordPress user id, NOT a Booking id. The previous key
					// (`gg_course_instructor_id`) claimed to be a
					// `wp_gg_booking_instructors.id` — a table that has never
					// existed in this ecosystem — while its only reader resolved
					// it with get_userdata(). A user id is the one id space
					// present on every install, which matters because Courses
					
					// key and re-resolves existing values.
					'description'       => __( 'WordPress user id of the instructor of record for this course. 0 = none.', 'gather-grove-courses' ),
					'sanitize_callback' => 'absint',
				)
			)
		);

		register_post_meta(
			$post_type,
			'gg_course_status',
			array_merge(
				$common,
				array(
					'type'              => 'string',
					'description'       => __( 'Course status: draft, published, or archived.', 'gather-grove-courses' ),
					'sanitize_callback' => array( $this, 'sanitize_course_status' ),
				)
			)
		);

		// ⚠ `gg_course_prerequisite_course_id` is NOT registered. It was, with
		// `show_in_rest`, and nothing has written it since Migration 005 moved
		// prerequisites into `wp_gg_courses_prerequisites` — a many-to-many
		// table the course settings meta box writes directly. So it was a
		// visible, REST-exposed, documented field whose only reader was a
		// completed one-time backfill: a studio or integration that set it got
		// silent no-op behaviour, which is worse than the field not existing.
		// Migration 005 still reads the raw meta on upgrade, which needs no
		// registration.

		register_post_meta(
			$post_type,
			'gg_course_refund_policy',
			array_merge(
				$common,
				array(
					'type'              => 'string',
					'description'       => __( 'When a purchase that granted this course ends (refund, cancel, expiry): revoke_keep_progress (default), revoke_all, or keep_access.', 'gather-grove-courses' ),
					'sanitize_callback' => array( $this, 'sanitize_refund_policy' ),
				)
			)
		);

		// Open enrollment: logged-in members may enroll themselves ('on' / '').
		register_post_meta(
			$post_type,
			\GatherGrove\Courses\Enrollment\OpenEnrollment::META,
			array_merge(
				$common,
				array(
					'type'              => 'string',
					'description'       => __( "Open enrollment — logged-in members can enroll themselves: 'on' or '' (off).", 'gather-grove-courses' ),
					'sanitize_callback' => array( \GatherGrove\Courses\Enrollment\OpenEnrollment::class, 'sanitize' ),
				)
			)
		);

		// Lesson reflections & discussion (1.24.0): the per-course switch and
		// the Communities Space members without a cohort share into.
		register_post_meta(
			$post_type,
			\GatherGrove\Courses\Discussion\DiscussionSettings::META_ENABLED,
			array_merge(
				$common,
				array(
					'type'              => 'string',
					'description'       => __( "Lesson reflections & discussion: 'on' or '' (off).", 'gather-grove-courses' ),
					'sanitize_callback' => array( \GatherGrove\Courses\Discussion\DiscussionSettings::class, 'sanitize_enabled' ),
				)
			)
		);
		register_post_meta(
			$post_type,
			\GatherGrove\Courses\Discussion\DiscussionSettings::META_SPACE_ID,
			array_merge(
				$common,
				array(
					'type'              => 'integer',
					'description'       => __( 'Communities Space id members without a cohort share reflections into (0 = none).', 'gather-grove-courses' ),
					'sanitize_callback' => array( \GatherGrove\Courses\Discussion\DiscussionSettings::class, 'sanitize_space_id' ),
				)
			)
		);

		// Video check-offs: '' (off), 'video' or 'media' — read by
		// Progress\StepChecks.
		register_post_meta(
			$post_type,
			\GatherGrove\Courses\Progress\StepChecks::META,
			array_merge(
				$common,
				array(
					'type'              => 'string',
					'description'       => __( "Video check-offs inside lessons: 'video', 'media' (video and audio) or '' (off).", 'gather-grove-courses' ),
					'sanitize_callback' => array( \GatherGrove\Courses\Progress\StepChecks::class, 'sanitize_mode' ),
				)
			)
		);

		// Lesson thumbnails in the nav + Curriculum widget: '' (compact list,
		// the default) or 'on' — read by Lessons\LessonThumbnails.
		register_post_meta(
			$post_type,
			\GatherGrove\Courses\Lessons\LessonThumbnails::META,
			array_merge(
				$common,
				array(
					'type'              => 'string',
					'description'       => __( "Lesson thumbnails in the course nav: 'on', or '' for the compact list.", 'gather-grove-courses' ),
					'sanitize_callback' => array( \GatherGrove\Courses\Lessons\LessonThumbnails::class, 'sanitize_mode' ),
				)
			)
		);

		// Typography (1.23.0): heading + body font keys, read by
		// Frontend\CourseTypography. '' = the studio default.
		foreach ( array( \GatherGrove\Courses\Frontend\CourseTypography::META_HEADING, \GatherGrove\Courses\Frontend\CourseTypography::META_BODY ) as $font_meta ) {
			register_post_meta(
				$post_type,
				$font_meta,
				array_merge(
					$common,
					array(
						'type'              => 'string',
						'description'       => __( 'Font key for the lesson player (elementor:<id>, google:<Family>, system:sans|serif). Empty = studio default.', 'gather-grove-courses' ),
						'sanitize_callback' => array( \GatherGrove\Courses\Frontend\CourseTypography::class, 'sanitize' ),
					)
				)
			);
		}

		// Application gate (workspace spec §5.2, read by Gating\ApplicationGate).
		register_post_meta(
			$post_type,
			'gg_course_application_form_uuid',
			array_merge(
				$common,
				array(
					'type'              => 'string',
					'description'       => __( 'GG Forms form uuid gating enrollment behind an approved application. Empty = no gate.', 'gather-grove-courses' ),
					'sanitize_callback' => array( $this, 'sanitize_form_uuid' ),
				)
			)
		);

		register_post_meta(
			$post_type,
			'gg_course_application_fallback',
			array_merge(
				$common,
				array(
					'type'              => 'string',
					'description'       => __( 'Gate behavior when Forms cannot answer: block (default) or open.', 'gather-grove-courses' ),
					'sanitize_callback' => array( $this, 'sanitize_application_fallback' ),
				)
			)
		);

		register_post_meta(
			$post_type,
			'gg_course_application_page_url',
			array_merge(
				$common,
				array(
					'type'              => 'string',
					'description'       => __( 'The page embedding the application form — the Apply CTA destination. Empty = notice without a link.', 'gather-grove-courses' ),
					'sanitize_callback' => 'esc_url_raw',
				)
			)
		);

		// Per-cohort form overrides: { cohort_id => uuid | 'none' }. Not exposed
		// over REST (nested map; edited via the course-settings meta box only).
		register_post_meta(
			$post_type,
			'gg_course_cohort_application_form_uuids',
			array(
				'single'            => true,
				'show_in_rest'      => false,
				'auth_callback'     => array( $this, 'auth_callback' ),
				'type'              => 'object',
				'description'       => __( 'Per-cohort application-form overrides, keyed by cohort id. Value "none" drops the gate for that cohort.', 'gather-grove-courses' ),
				'sanitize_callback' => array( $this, 'sanitize_cohort_form_uuids' ),
			)
		);
	}

	/**
	 * Validates course status against the allowed enum values.
	 *
	 * @param mixed $value Raw input.
	 */
	public function sanitize_course_status( mixed $value ): string {
		$allowed = array( 'draft', 'published', 'archived' );
		$value   = sanitize_text_field( (string) $value );
		return in_array( $value, $allowed, true ) ? $value : 'draft';
	}

	/**
	 * Validates the per-course refund handling (courses-spec §10 Q7).
	 *
	 * @param mixed $value Raw input.
	 */
	public function sanitize_refund_policy( mixed $value ): string {
		$allowed = array( 'revoke_keep_progress', 'revoke_all', 'keep_access' );
		$value   = sanitize_text_field( (string) $value );
		return in_array( $value, $allowed, true ) ? $value : 'revoke_keep_progress';
	}

	/**
	 * Normalizes a GG Forms form uuid: lowercased hex-and-dashes, or ''.
	 *
	 * @param mixed $value Raw input.
	 */
	public function sanitize_form_uuid( mixed $value ): string {
		$value = strtolower( trim( sanitize_text_field( (string) $value ) ) );

		return 1 === preg_match( '/^[0-9a-f-]{8,64}$/', $value ) ? $value : '';
	}

	/**
	 * Validates the Forms-absent fallback (workspace spec §6.4).
	 *
	 * @param mixed $value Raw input.
	 */
	public function sanitize_application_fallback( mixed $value ): string {
		$value = sanitize_text_field( (string) $value );

		return 'open' === $value ? 'open' : 'block';
	}

	/**
	 * Cleans the per-cohort override map: positive-int keys; values are a form
	 * uuid or the literal 'none' (drop the gate for that cohort). Anything else
	 * is removed — an empty entry means "inherit the course-level setting".
	 *
	 * @param mixed $value Raw input.
	 * @return array<int, string>
	 */
	public function sanitize_cohort_form_uuids( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$clean = array();
		foreach ( $value as $cohort_id => $uuid ) {
			$cohort_id = absint( $cohort_id );
			if ( $cohort_id <= 0 || ! is_scalar( $uuid ) ) {
				continue;
			}
			$uuid = 'none' === $uuid ? 'none' : $this->sanitize_form_uuid( $uuid );
			if ( '' !== $uuid ) {
				$clean[ $cohort_id ] = $uuid;
			}
		}

		return $clean;
	}

	/**
	 * Meta auth callback — gate edits on the studio's own capability.
	 *
	 * @param bool   $allowed  Whether the user can edit meta.
	 * @param string $meta_key The meta key being checked.
	 * @param int    $post_id  The post ID.
	 */
	public function auth_callback( bool $allowed, string $meta_key, int $post_id ): bool {
		return current_user_can( 'gg_manage_courses' );
	}

	/**
	 * @return array<string, string>
	 */
	private function labels(): array {
		return array(
			'name'               => esc_html_x( 'Courses', 'post type general name', 'gather-grove-courses' ),
			'singular_name'      => esc_html_x( 'Course', 'post type singular name', 'gather-grove-courses' ),
			'add_new'            => esc_html__( 'Add New', 'gather-grove-courses' ),
			'add_new_item'       => esc_html__( 'Add New Course', 'gather-grove-courses' ),
			'edit_item'          => esc_html__( 'Edit Course', 'gather-grove-courses' ),
			'new_item'           => esc_html__( 'New Course', 'gather-grove-courses' ),
			'view_item'          => esc_html__( 'View Course', 'gather-grove-courses' ),
			'search_items'       => esc_html__( 'Search Courses', 'gather-grove-courses' ),
			'not_found'          => esc_html__( 'No courses found.', 'gather-grove-courses' ),
			'not_found_in_trash' => esc_html__( 'No courses found in Trash.', 'gather-grove-courses' ),
			'all_items'          => esc_html__( 'All Courses', 'gather-grove-courses' ),
			'menu_name'          => esc_html__( 'Courses', 'gather-grove-courses' ),
			'name_admin_bar'     => esc_html__( 'Course', 'gather-grove-courses' ),
		);
	}
}
