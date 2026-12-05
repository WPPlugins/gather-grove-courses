<?php
/**
 * Course settings meta box.
 *
 * @package GatherGrove\Courses\Admin
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Admin;

use GatherGrove\Courses\Discussion\DiscussionSettings;
use GatherGrove\Courses\Progress\StepChecks;
use GatherGrove\Courses\Enrollment\CohortRepository;
use GatherGrove\Courses\Enrollment\OpenEnrollment;
use GatherGrove\Courses\Frontend\CourseTypography;
use GatherGrove\Courses\Gating\ApplicationGate;
use GatherGrove\Courses\Gating\PrerequisiteRepository;
use GatherGrove\Courses\Lessons\LessonThumbnails;
use GatherGrove\Courses\PostTypes\CoursePostType;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * The editing UI for the Courses-owned, course-level settings that
 * {@see CoursePostType} registers as meta but ships no input for: instructor of
 * record, course-level prerequisites, and refund policy.
 *
 * Deliberately **not** a commerce panel. Price / sellability / which courses a
 * product grants live on the Booking `ggrove_package` (`gg_package_course_ids` +
 * `gg_package_course_access_tier`, ADR 0006 #2) and Booking's `ProductAccess`
 * assembles the `access_matrix` from there. Putting price on the course would
 * duplicate that and split the source of truth — so this box stays course
 * authoring, not selling.
 *
 * The `gg_course_refund_policy` field here is the one that closes the loop with
 * {@see \GatherGrove\Courses\Enrollment\RefundListener}, which reads exactly this
 * meta to decide revoke / purge when a purchase's access ends
 * (`gather_grove/product/access_ended`; `product_refunded` on older Booking).
 *
 * **Prerequisites are table-backed (ADR 0009).** They are stored in
 * `wp_gg_courses_prerequisites` via {@see PrerequisiteRepository} — the same table
 * the enrollment-eligibility gate ({@see \GatherGrove\Courses\Gating\EnrollmentEligibility})
 * reads. (The pre-0.6 box wrote a single `gg_course_prerequisite_course_id` post
 * meta that *nothing gated on*; Migration_005 backfills that orphaned value into
 * the table, and this box now reads/writes the table directly and supports N
 * prerequisites.)
 *
 * Renders as a classic meta box, which the block editor supports and saves via
 * `save_post` — so it works on both editing surfaces. Saves are nonce-verified
 * and `gg_manage_courses`-gated; values are sanitized here *and* again by the
 * registered meta `sanitize_callback` (defense in depth).
 */
final class CourseSettingsMetaBox {

	private const NONCE_ACTION = 'gather_grove_courses_save_settings';
	private const NONCE_FIELD  = 'gather_grove_courses_settings_nonce';

	public function __construct(
		private readonly PrerequisiteRepository $prerequisites,
		private readonly CohortRepository $cohorts,
		private readonly \GatherGrove\Courses\Support\FormsCatalog $forms,
		private readonly \GatherGrove\Courses\Support\SpacesCatalog $spaces
	) {}

	public function register_hooks(): void {
		add_action( 'add_meta_boxes_' . CoursePostType::POST_TYPE, array( $this, 'add_box' ) );
		add_action( 'save_post_' . CoursePostType::POST_TYPE, array( $this, 'save' ), 10, 2 );
	}

	public function add_box(): void {
		add_meta_box(
			'gg-course-settings',
			__( 'Course settings', 'gather-grove-courses' ),
			array( $this, 'render' ),
			CoursePostType::POST_TYPE,
			'side',
			'default'
		);
	}

	/**
	 * Render the settings fields for a course.
	 */
	public function render( WP_Post $post ): void {
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );

		$instructor_id = (int) get_post_meta( $post->ID, 'gg_course_instructor_user_id', true );
		$prereq_ids    = $this->prerequisites->required_course_ids( $post->ID );
		$refund_policy = (string) get_post_meta( $post->ID, 'gg_course_refund_policy', true );

		echo '<div class="gg-courses-settings">';

		$this->render_instructor_field( $instructor_id );
		$this->render_prerequisite_field( $post->ID, $prereq_ids );

		// 1.39.1: no "Status" select. `gg_course_status` defaulted to Draft on
		// published courses and nothing ever read it — WordPress's own Publish
		// box governs visibility. The meta stays registered (the LearnDash
		// importer still records it) and stored values are left untouched.

		$this->render_select(
			'gg_course_refund_policy',
			__( 'On refund', 'gather-grove-courses' ),
			array(
				'revoke_keep_progress' => __( 'Revoke access, keep progress (default)', 'gather-grove-courses' ),
				'revoke_all'           => __( 'Revoke access and delete progress', 'gather-grove-courses' ),
				'keep_access'          => __( 'Keep access', 'gather-grove-courses' ),
			),
			'' !== $refund_policy ? $refund_policy : 'revoke_keep_progress'
		);

		

		$this->render_enrollment_fields( $post->ID );
		
		$this->render_application_fields( $post->ID );
		$this->render_typography_fields( $post->ID );
		$this->render_discussion_fields( $post->ID );
		$this->render_step_fields( $post->ID );
		$this->render_thumbnail_fields( $post->ID );

		echo '</div>';
	}

	/**
	 * Open enrollment: the per-course switch that lets a logged-in member
	 * enroll themselves. Off by default — a course is only open when the
	 * studio says so.
	 */
	private function render_enrollment_fields( int $course_id ): void {
		Ui::panel_open( __( 'Enrollment', 'gather-grove-courses' ), null, true );

		$this->render_select(
			OpenEnrollment::META,
			__( 'Open enrollment', 'gather-grove-courses' ),
			array(
				''   => __( 'Off', 'gather-grove-courses' ),
				'on' => __( 'On — logged-in members can enroll themselves', 'gather-grove-courses' ),
			),
			OpenEnrollment::sanitize( get_post_meta( $course_id, OpenEnrollment::META, true ) )
		);
		echo '<p class="description">' . esc_html__( 'Adds an Enroll button to the course page. Visitors who are not logged in are asked to log in first. When this is on, the button enrolls for free even if the course is also sold or needs an application; course prerequisites still apply.', 'gather-grove-courses' ) . '</p>';

		Ui::panel_close();
	}

	/**
	 * Typography (1.23.0): the heading and body fonts the lesson player uses
	 * for this course. '' inherits the studio default from Settings, which in
	 * turn inherits the brand / Elementor cascade — so a fresh course looks
	 * exactly as it always did until someone chooses otherwise.
	 */
	private function render_typography_fields( int $course_id ): void {
		// 🔑 A panel, not an `<hr />` and a bolded paragraph. `<details>`
		// makes a long meta box scannable with no JS at all — the reason
		// the player's nav modules use it (CLAUDE.md, 1.18.0) — and it
		// renders `open`, so nothing a studio could previously see is
		// now hidden behind a click.
		Ui::panel_open( __( 'Typography', 'gather-grove-courses' ), null, true );
		echo '<p class="description">' . esc_html__( 'Fonts for the lesson player. Pick an Elementor global font to match the rest of your site, or choose a face just for this course.', 'gather-grove-courses' ) . '</p>';

		$groups = CourseTypography::grouped_choices( __( '— Studio default —', 'gather-grove-courses' ) );

		$this->render_grouped_select(
			CourseTypography::META_HEADING,
			__( 'Heading font', 'gather-grove-courses' ),
			$groups,
			CourseTypography::sanitize( get_post_meta( $course_id, CourseTypography::META_HEADING, true ) )
		);
		$this->render_grouped_select(
			CourseTypography::META_BODY,
			__( 'Body font', 'gather-grove-courses' ),
			$groups,
			CourseTypography::sanitize( get_post_meta( $course_id, CourseTypography::META_BODY, true ) )
		);

		Ui::panel_close();
	}

	/**
	 * Reflections & discussion (1.24.0): the per-course switch, and the
	 * Space that members WITHOUT a cohort share into. Cohort members always
	 * share into their cohort's own Space, whatever this is set to. The
	 * select lists Communities' active open/members-only spaces; without
	 * Communities it is just "none", and the block degrades to a private
	 * journal.
	 */
	private function render_discussion_fields( int $course_id ): void {
		// 🔑 A panel, not an `<hr />` and a bolded paragraph. `<details>`
		// makes a long meta box scannable with no JS at all — the reason
		// the player's nav modules use it (CLAUDE.md, 1.18.0) — and it
		// renders `open`, so nothing a studio could previously see is
		// now hidden behind a click.
		Ui::panel_open( __( 'Reflections & discussion', 'gather-grove-courses' ), null, true );
		echo '<p class="description">' . esc_html__( 'Adds a note box under every lesson. Notes save privately (visible to the member and to you); members can also choose to share a note with their cohort, or — for members without a cohort — with the space chosen below.', 'gather-grove-courses' ) . '</p>';

		$this->render_select(
			DiscussionSettings::META_ENABLED,
			__( 'Lesson reflections', 'gather-grove-courses' ),
			array(
				''   => __( 'Off', 'gather-grove-courses' ),
				'on' => __( 'On', 'gather-grove-courses' ),
			),
			DiscussionSettings::sanitize_enabled( get_post_meta( $course_id, DiscussionSettings::META_ENABLED, true ) )
		);

		$options = array( '0' => __( '— None (cohort members only) —', 'gather-grove-courses' ) );
		foreach ( $this->spaces->options() as $space_id => $label ) {
			$options[ (string) $space_id ] = $label;
		}
		$this->render_select(
			DiscussionSettings::META_SPACE_ID,
			__( 'Discussion space for members without a cohort', 'gather-grove-courses' ),
			$options,
			(string) DiscussionSettings::sanitize_space_id( get_post_meta( $course_id, DiscussionSettings::META_SPACE_ID, true ) )
		);

		Ui::panel_close();
	}

	/**
	 * Step check-offs: a Done toggle under each video of a multi-video
	 * lesson, each one moving the course percentage a little. Off by
	 * default; "Each video" leaves audio out because a lesson often pairs a
	 * practice video with the same practice as audio.
	 */
	private function render_step_fields( int $course_id ): void {
		Ui::panel_open( __( 'Video check-offs', 'gather-grove-courses' ), null, true );
		echo '<p class="description">' . esc_html__( 'In a lesson with several videos, members can tick each one off as they finish it. Their progress percentage moves with every tick, and ticking the last one completes the lesson.', 'gather-grove-courses' ) . '</p>';

		$this->render_select(
			StepChecks::META,
			__( 'Check off each video', 'gather-grove-courses' ),
			array(
				StepChecks::MODE_OFF   => __( 'Off', 'gather-grove-courses' ),
				StepChecks::MODE_VIDEO => __( 'Each video', 'gather-grove-courses' ),
				StepChecks::MODE_MEDIA => __( 'Each video and audio', 'gather-grove-courses' ),
			),
			StepChecks::sanitize_mode( get_post_meta( $course_id, StepChecks::META, true ) )
		);

		Ui::panel_close();
	}

	/**
	 * Lesson thumbnails: the course nav and the Curriculum widget show a
	 * picture per lesson. Off by default — a long course reads better as the
	 * compact list.
	 */
	private function render_thumbnail_fields( int $course_id ): void {
		Ui::panel_open( __( 'Lesson list', 'gather-grove-courses' ), null, true );
		echo '<p class="description">' . esc_html__( "Show a picture beside each lesson in the course menu and the Curriculum widget. Each lesson uses its own image if it has one, otherwise its first video's poster. Best for shorter courses; long courses read better as the compact list.", 'gather-grove-courses' ) . '</p>';

		$this->render_select(
			LessonThumbnails::META,
			__( 'Lesson list style', 'gather-grove-courses' ),
			array(
				''                   => __( 'Compact list', 'gather-grove-courses' ),
				LessonThumbnails::ON => __( 'With thumbnails', 'gather-grove-courses' ),
			),
			LessonThumbnails::sanitize_mode( get_post_meta( $course_id, LessonThumbnails::META, true ) )
		);

		Ui::panel_close();
	}

	/**
	 * A labelled select with `<optgroup>`s. A group keyed '' renders its
	 * options ungrouped at the top (the inherit option).
	 *
	 * @param array<string, array<string, string>> $groups group label => ( value => label ).
	 */
	private function render_grouped_select( string $name, string $label, array $groups, string $current ): void {
		echo '<p class="gg-courses-settings__field">';
		echo '<label for="' . esc_attr( $name ) . '"><strong>' . esc_html( $label ) . '</strong></label>';
		echo '<select id="' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" class="widefat">';
		foreach ( $groups as $group_label => $options ) {
			if ( '' !== $group_label ) {
				echo '<optgroup label="' . esc_attr( $group_label ) . '">';
			}
			foreach ( $options as $value => $option_label ) {
				echo '<option value="' . esc_attr( (string) $value ) . '"' . selected( $current, (string) $value, false ) . '>' . esc_html( $option_label ) . '</option>';
			}
			if ( '' !== $group_label ) {
				echo '</optgroup>';
			}
		}
		echo '</select>';
		echo '</p>';
	}

	/**
	 * The application-gate fields (workspace spec §5.2): the gating form, the
	 * Forms-absent fallback, the Apply-CTA page, and per-cohort overrides.
	 */
	private function render_application_fields( int $course_id ): void {
		$form_options = $this->application_form_options();
		$form_uuid    = (string) get_post_meta( $course_id, ApplicationGate::META_FORM_UUID, true );
		$fallback     = (string) get_post_meta( $course_id, ApplicationGate::META_FALLBACK, true );
		$page_url     = (string) get_post_meta( $course_id, ApplicationGate::META_PAGE_URL, true );

		// 🔑 A panel, not an `<hr />` and a bolded paragraph. `<details>`
		// makes a long meta box scannable with no JS at all — the reason
		// the player's nav modules use it (CLAUDE.md, 1.18.0) — and it
		// renders `open`, so nothing a studio could previously see is
		// now hidden behind a click.
		Ui::panel_open( __( 'Application gate', 'gather-grove-courses' ), null, true );
		echo '<p class="description">' . esc_html__( 'Require an approved application (a Gather Grove Forms form) before members can enroll.', 'gather-grove-courses' ) . '</p>';

		$this->render_form_uuid_field(
			ApplicationGate::META_FORM_UUID,
			__( 'Application form', 'gather-grove-courses' ),
			$form_uuid,
			$form_options,
			array( '' => __( '— No application required —', 'gather-grove-courses' ) )
		);

		if ( '' !== $form_uuid || array() !== $this->cohorts->list_for_course( $course_id ) ) {
			$this->render_cohort_override_fields( $course_id, $form_options );
		}

		$this->render_select(
			ApplicationGate::META_FALLBACK,
			__( 'If Forms is unavailable', 'gather-grove-courses' ),
			array(
				ApplicationGate::FALLBACK_BLOCK => __( 'Block enrollment (default)', 'gather-grove-courses' ),
				ApplicationGate::FALLBACK_OPEN  => __( 'Open enrollment', 'gather-grove-courses' ),
			),
			'' !== $fallback ? $fallback : ApplicationGate::FALLBACK_BLOCK
		);

		echo '<p class="gg-courses-settings__field">';
		echo '<label for="' . esc_attr( ApplicationGate::META_PAGE_URL ) . '"><strong>' . esc_html__( 'Application page URL', 'gather-grove-courses' ) . '</strong></label>';
		echo '<input type="url" id="' . esc_attr( ApplicationGate::META_PAGE_URL ) . '" name="' . esc_attr( ApplicationGate::META_PAGE_URL ) . '" value="' . esc_attr( $page_url ) . '" class="widefat" placeholder="https://" />';
		echo '<span class="description">' . esc_html__( 'The page embedding the application form — where the Apply button sends visitors. Add course_id (and cohort_id) to the form shortcode on that page.', 'gather-grove-courses' ) . '</span>';
		echo '</p>';
	}

	/**
	 * Per-cohort application-form overrides: inherit (default), a different
	 * form, or no application for that cohort (workspace spec §5.2).
	 *
	 * @param array<string, string> $form_options uuid => title ('' = Forms absent).
	 */
	private function render_cohort_override_fields( int $course_id, array $form_options ): void {
		$cohorts = $this->cohorts->list_for_course( $course_id );
		if ( array() === $cohorts ) {
			return;
		}

		$overrides = get_post_meta( $course_id, ApplicationGate::META_COHORT_FORM_UUIDS, true );
		$overrides = is_array( $overrides ) ? $overrides : array();

		foreach ( $cohorts as $cohort ) {
			$this->render_form_uuid_field(
				ApplicationGate::META_COHORT_FORM_UUIDS . '[' . $cohort['id'] . ']',
				sprintf(
					/* translators: %s: cohort name. */
					__( 'Cohort override — %s', 'gather-grove-courses' ),
					$cohort['name']
				),
				(string) ( $overrides[ $cohort['id'] ] ?? '' ),
				$form_options,
				array(
					''                              => __( '— Inherit course setting —', 'gather-grove-courses' ),
					ApplicationGate::COHORT_UNGATED => __( 'No application for this cohort', 'gather-grove-courses' ),
				)
			);
		}

		Ui::panel_close();
	}

	/**
	 * One form-uuid field: a select over the site's Forms when the Forms table
	 * is readable, a plain uuid input otherwise (Forms inactive — the stored
	 * value keeps working either way).
	 *
	 * @param array<string, string> $form_options  uuid => title (empty = no table).
	 * @param array<string, string> $special_first Leading value => label options.
	 */
	private function render_form_uuid_field( string $name, string $label, string $current, array $form_options, array $special_first ): void {
		$field_id = sanitize_key( str_replace( array( '[', ']' ), '_', $name ) );

		echo '<p class="gg-courses-settings__field">';
		echo '<label for="' . esc_attr( $field_id ) . '"><strong>' . esc_html( $label ) . '</strong></label>';

		if ( array() === $form_options ) {
			echo '<input type="text" id="' . esc_attr( $field_id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $current ) . '" class="widefat" placeholder="' . esc_attr__( 'Form uuid', 'gather-grove-courses' ) . '" />';
			echo '<span class="description">' . esc_html__( 'Gather Grove Forms is not active — paste the application form\'s uuid.', 'gather-grove-courses' ) . '</span>';
			echo '</p>';
			return;
		}

		echo '<select id="' . esc_attr( $field_id ) . '" name="' . esc_attr( $name ) . '" class="widefat">';
		foreach ( $special_first + $form_options as $value => $option_label ) {
			echo '<option value="' . esc_attr( (string) $value ) . '"' . selected( $current, (string) $value, false ) . '>' . esc_html( $option_label ) . '</option>';
		}
		echo '</select>';
		echo '</p>';
	}

	/**
	 * The site's Forms as `uuid => title`. Delegates to the shared
	 * {@see \GatherGrove\Courses\Support\FormsCatalog} — the one sanctioned Forms
	 * table read, now that the lesson builder's form block needs the same list.
	 *
	 * @return array<string, string>
	 */
	private function application_form_options(): array {
		return $this->forms->options();
	}

	/**
	 * Persist the settings on save. Guards: nonce, autosave, capability.
	 *
	 * @param int     $post_id The course post id.
	 * @param WP_Post $post    The course post.
	 */
	public function save( int $post_id, WP_Post $post ): void {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		$nonce = isset( $_POST[ self::NONCE_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ) : '';
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return;
		}
		if ( ! current_user_can( 'gg_manage_courses' ) || CoursePostType::POST_TYPE !== $post->post_type ) {
			return;
		}

		// Each value is sanitized here and again by the registered meta
		// sanitize_callback (CoursePostType) — granular, intent-revealing.
		$instructor_id = isset( $_POST['gg_course_instructor_user_id'] ) ? absint( wp_unslash( $_POST['gg_course_instructor_user_id'] ) ) : 0;
		$prereq_ids    = isset( $_POST['gg_course_prerequisite_course_ids'] ) && is_array( $_POST['gg_course_prerequisite_course_ids'] )
			? array_map( 'absint', wp_unslash( $_POST['gg_course_prerequisite_course_ids'] ) )
			: array();
		$refund_policy = isset( $_POST['gg_course_refund_policy'] ) ? sanitize_text_field( wp_unslash( $_POST['gg_course_refund_policy'] ) ) : 'revoke_keep_progress';

		

		// Application gate (workspace spec §5.2). Sanitized here and again by
		// the registered meta sanitize_callbacks (CoursePostType).
		$app_form_uuid = isset( $_POST[ ApplicationGate::META_FORM_UUID ] ) ? sanitize_text_field( wp_unslash( $_POST[ ApplicationGate::META_FORM_UUID ] ) ) : '';
		$app_fallback  = isset( $_POST[ ApplicationGate::META_FALLBACK ] ) ? sanitize_text_field( wp_unslash( $_POST[ ApplicationGate::META_FALLBACK ] ) ) : ApplicationGate::FALLBACK_BLOCK;
		$app_page_url  = isset( $_POST[ ApplicationGate::META_PAGE_URL ] ) ? esc_url_raw( wp_unslash( $_POST[ ApplicationGate::META_PAGE_URL ] ) ) : '';
		$app_overrides = isset( $_POST[ ApplicationGate::META_COHORT_FORM_UUIDS ] ) && is_array( $_POST[ ApplicationGate::META_COHORT_FORM_UUIDS ] )
			? array_map( 'sanitize_text_field', wp_unslash( $_POST[ ApplicationGate::META_COHORT_FORM_UUIDS ] ) )
			: array();

		update_post_meta( $post_id, 'gg_course_instructor_user_id', $instructor_id );
		update_post_meta( $post_id, 'gg_course_refund_policy', $refund_policy );
		update_post_meta( $post_id, ApplicationGate::META_FORM_UUID, $app_form_uuid );
		update_post_meta( $post_id, ApplicationGate::META_FALLBACK, $app_fallback );
		update_post_meta( $post_id, ApplicationGate::META_PAGE_URL, $app_page_url );
		update_post_meta( $post_id, ApplicationGate::META_COHORT_FORM_UUIDS, $app_overrides );

		// Typography (1.23.0) — whitelisted keys, never font strings.
		$font_heading = isset( $_POST[ CourseTypography::META_HEADING ] ) ? CourseTypography::sanitize( sanitize_text_field( wp_unslash( $_POST[ CourseTypography::META_HEADING ] ) ) ) : '';
		$font_body    = isset( $_POST[ CourseTypography::META_BODY ] ) ? CourseTypography::sanitize( sanitize_text_field( wp_unslash( $_POST[ CourseTypography::META_BODY ] ) ) ) : '';
		update_post_meta( $post_id, CourseTypography::META_HEADING, $font_heading );
		update_post_meta( $post_id, CourseTypography::META_BODY, $font_body );

		// Open enrollment.
		$open = isset( $_POST[ OpenEnrollment::META ] ) ? OpenEnrollment::sanitize( sanitize_key( wp_unslash( $_POST[ OpenEnrollment::META ] ) ) ) : '';
		update_post_meta( $post_id, OpenEnrollment::META, $open );

		// Reflections & discussion (1.24.0).
		$discussion_on = isset( $_POST[ DiscussionSettings::META_ENABLED ] ) ? DiscussionSettings::sanitize_enabled( sanitize_key( wp_unslash( $_POST[ DiscussionSettings::META_ENABLED ] ) ) ) : '';
		$discussion_sp = isset( $_POST[ DiscussionSettings::META_SPACE_ID ] ) ? DiscussionSettings::sanitize_space_id( absint( wp_unslash( $_POST[ DiscussionSettings::META_SPACE_ID ] ) ) ) : 0;
		update_post_meta( $post_id, DiscussionSettings::META_ENABLED, $discussion_on );
		update_post_meta( $post_id, DiscussionSettings::META_SPACE_ID, $discussion_sp );

		// Video check-offs.
		$step_mode = isset( $_POST[ StepChecks::META ] ) ? StepChecks::sanitize_mode( sanitize_key( wp_unslash( $_POST[ StepChecks::META ] ) ) ) : StepChecks::MODE_OFF;
		update_post_meta( $post_id, StepChecks::META, $step_mode );

		// Lesson thumbnails.
		$thumbs = isset( $_POST[ LessonThumbnails::META ] ) ? LessonThumbnails::sanitize_mode( sanitize_key( wp_unslash( $_POST[ LessonThumbnails::META ] ) ) ) : '';
		update_post_meta( $post_id, LessonThumbnails::META, $thumbs );

		// Prerequisites are table-backed (the gate reads the table, not post meta).
		// set() filters self-edges and syncs the full desired set in one call.
		$this->prerequisites->set( $post_id, $prereq_ids );
	}

	/**
	 * Instructor field — a select of WordPress users, populated through the
	 * `gather_grove/courses/instructor_options` filter so Courses does not couple
	 * to Booking's instructor schema directly.
	 *
	 * Courses now answers that filter itself via
	 * {@see \GatherGrove\Courses\Bridge\InstructorOptions}: Booking's
	 * instructors when Booking is present (labelled by their profile, valued by
	 * their linked user id), teaching-role users otherwise. Before 1.22.0 nothing
	 * implemented the filter, so this always fell through to a number box asking
	 * for a `wp_gg_booking_instructors` id — a table that does not exist.
	 */
	private function render_instructor_field( int $current ): void {
		/**
		 * Instructor options for the course-settings select, as `id => label`.
		 * Default empty → a numeric id input. A Booking-aware adapter populates
		 * this from `wp_gg_booking_instructors` without Courses reading that
		 * table's columns directly.
		 *
		 * @param array<int, string> $options Instructor id => display label.
		 */
		$options = (array) apply_filters( 'gather_grove/courses/instructor_options', array() );

		echo '<p class="gg-courses-settings__field">';
		echo '<label for="gg_course_instructor_user_id"><strong>' . esc_html__( 'Instructor', 'gather-grove-courses' ) . '</strong></label>';

		if ( array() === $options ) {
			// Nothing to choose from at all — no Booking instructors with logins
			// and no staff users. Say so plainly instead of rendering an empty
			// select or, as this field did until 1.22.0, a bare number box asking
			// for an id from a table that does not exist.
			echo '<span class="description">'
				. esc_html__( 'No one to choose yet. Instructors come from Gather Grove Booking, or from any user with a teaching role.', 'gather-grove-courses' )
				. '</span>';
			echo '</p>';
			return;
		}

		echo '<select id="gg_course_instructor_user_id" name="gg_course_instructor_user_id" class="widefat">';
		echo '<option value="0">' . esc_html__( '— None —', 'gather-grove-courses' ) . '</option>';
		foreach ( $options as $id => $label ) {
			echo '<option value="' . esc_attr( (string) (int) $id ) . '"' . selected( $current, (int) $id, false ) . '>' . esc_html( (string) $label ) . '</option>';
		}
		echo '</select>';

		/** Documented in {@see \GatherGrove\Courses\Bridge\InstructorOptions::NOTICE_FILTER}. */
		$notice = (string) apply_filters( 'gather_grove/courses/instructor_field_notice', '' );
		if ( '' !== $notice ) {
			echo '<span class="description">' . esc_html( $notice ) . '</span>';
		}

		echo '</p>';
	}

	/**
	 * Prerequisite-courses field — a multi-select of other published courses.
	 * Members must complete every selected course before they may enrol (ADR 0009;
	 * read by {@see \GatherGrove\Courses\Gating\EnrollmentEligibility}).
	 *
	 * @param list<int> $current Currently-required course ids.
	 */
	private function render_prerequisite_field( int $course_id, array $current ): void {
		$courses = get_posts(
			array(
				'post_type'        => CoursePostType::POST_TYPE,
				'post_status'      => 'publish',
				'numberposts'      => 100,
				'orderby'          => 'title',
				'order'            => 'ASC',
				'exclude'          => array( $course_id ),
				'suppress_filters' => false,
			)
		);

		$selected = array_fill_keys( $current, true );

		echo '<p class="gg-courses-settings__field">';
		echo '<label for="gg_course_prerequisite_course_ids"><strong>' . esc_html__( 'Prerequisite courses', 'gather-grove-courses' ) . '</strong></label>';

		if ( array() === $courses ) {
			echo '<span class="description">' . esc_html__( 'No other published courses to require yet.', 'gather-grove-courses' ) . '</span>';
			echo '</p>';
			return;
		}

		echo '<select id="gg_course_prerequisite_course_ids" name="gg_course_prerequisite_course_ids[]" class="widefat" multiple size="6">';
		foreach ( $courses as $course ) {
			echo '<option value="' . esc_attr( (string) $course->ID ) . '"' . ( isset( $selected[ $course->ID ] ) ? ' selected' : '' ) . '>' . esc_html( get_the_title( $course ) ) . '</option>';
		}
		echo '</select>';
		echo '<span class="description">' . esc_html__( 'Members must complete these courses before they can enroll. Hold Ctrl/⌘ to select more than one.', 'gather-grove-courses' ) . '</span>';
		echo '</p>';
	}

	/**
	 * A labelled select bound to a meta key.
	 *
	 * @param array<string, string> $options value => label.
	 */
	private function render_select( string $name, string $label, array $options, string $current ): void {
		echo '<p class="gg-courses-settings__field">';
		echo '<label for="' . esc_attr( $name ) . '"><strong>' . esc_html( $label ) . '</strong></label>';
		echo '<select id="' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" class="widefat">';
		foreach ( $options as $value => $option_label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $current, $value, false ) . '>' . esc_html( $option_label ) . '</option>';
		}
		echo '</select>';
		echo '</p>';
	}
}
