<?php
/**
 * Course builder admin page.
 *
 * @package GatherGrove\Courses\Admin
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Admin;

use GatherGrove\Courses\Lessons\InteractiveGate;
use GatherGrove\Courses\Lessons\LessonContentSanitizer;
use GatherGrove\Courses\Lessons\WatchGate;
use GatherGrove\Courses\PostTypes\CoursePostType;
use GatherGrove\Courses\Preview\PreviewAccess;
use GatherGrove\Courses\Support\Wording;

defined( 'ABSPATH' ) || exit;

/**
 * The two-pane course builder (courses-spec-draft.md §4.1 "Admin builder UX":
 * outline tree on the left, lesson content on the right).
 *
 * Two views off one menu page:
 *   - **No `?course`** → a course picker (the studio's courses + "Add New").
 *   - **`?course=<id>`** → the builder shell; `builder.js` hydrates it from the
 *     `gather-grove/courses/v1` builder REST routes (BuilderController).
 *
 * A plain render target with no business logic — all reads/writes go through
 * REST so the standalone and modular admin paths can both point here.
 */
final class CourseBuilderPage {

	private const HANDLE = 'gather-grove-courses-builder';

	public function __construct( private readonly \GatherGrove\Courses\Support\FormsCatalog $forms ) {}

	/**
	 * Render the page body. Capability is enforced by the menu registration
	 * (`gg_manage_courses`); this re-checks defensively.
	 */
	public function render(): void {
		if ( ! current_user_can( 'gg_manage_courses' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage courses.', 'gather-grove-courses' ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view selector (which course to edit); no state change.
		$course_id = isset( $_GET['course'] ) ? absint( wp_unslash( $_GET['course'] ) ) : 0;

		if ( $course_id > 0 && CoursePostType::POST_TYPE === get_post_type( $course_id ) ) {
			$this->render_builder( $course_id );
			return;
		}

		$this->render_picker();
	}

	/**
	 * The Members-only screen (`Menu::SLUG_MEMBERS`) for a role that may
	 * manage enrollments but not courses. The same two views as the builder —
	 * a course list, then one course — but the course view is the Members
	 * panel alone: no outline, no lesson editor, no course settings or
	 * preview links, and none of the authoring REST routes it could not call
	 * anyway.
	 */
	public function render_members_page(): void {
		if ( ! current_user_can( 'gg_manage_enrollments' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage enrollments.', 'gather-grove-courses' ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view selector (which course's members to show); no state change.
		$course_id = isset( $_GET['course'] ) ? absint( wp_unslash( $_GET['course'] ) ) : 0;

		if ( $course_id > 0 && CoursePostType::POST_TYPE === get_post_type( $course_id ) ) {
			$this->render_members_only( $course_id );
			return;
		}

		$this->render_picker( true );
	}

	/**
	 * One course's Members panel on its own — a mount builder.js hydrates in
	 * its members-only mode.
	 */
	private function render_members_only( int $course_id ): void {
		$this->enqueue_style();
		$this->enqueue_members_only_assets( $course_id );

		echo '<div class="wrap gg-admin gg-courses-builder gg-courses-builder--members-only">';
		echo '<h1 class="wp-heading-inline">' . esc_html( get_the_title( $course_id ) ) . '</h1>';
		echo '<a href="' . esc_url( $this->members_page_url() ) . '" class="page-title-action">'
			. esc_html__( 'All Courses', 'gather-grove-courses' ) . '</a>';
		echo '<hr class="wp-header-end" />';

		echo '<div id="gg-courses-builder-app" class="gg-courses-builder__app" data-course-id="' . esc_attr( (string) $course_id ) . '">';
		echo '<p class="gg-courses-builder__loading">' . esc_html__( 'Loading members…', 'gather-grove-courses' ) . '</p>';
		echo '</div>';

		echo '</div>';
	}

	/**
	 * The Members-only screen's base URL.
	 */
	private function members_page_url(): string {
		return add_query_arg( 'page', Menu::SLUG_MEMBERS, admin_url( 'admin.php' ) );
	}

	/**
	 * The builder shell — a mount point hydrated by builder.js.
	 */
	private function render_builder( int $course_id ): void {
		$this->enqueue_style();
		$this->enqueue_assets( $course_id );

		echo '<div class="wrap gg-admin gg-courses-builder">';
		echo '<h1 class="wp-heading-inline">' . esc_html( get_the_title( $course_id ) ) . '</h1>';
		echo '<a href="' . esc_url( menu_page_url( 'gather-grove-courses', false ) ) . '" class="page-title-action">'
			. esc_html__( 'All Courses', 'gather-grove-courses' ) . '</a>';

		// The course-level settings (status, instructor, fonts, resource
		// library…) live in the meta box on the course edit screen. Link it
		// from here so an author building lessons can reach them in one click.
		$edit_url = get_edit_post_link( $course_id, 'raw' );
		if ( is_string( $edit_url ) && '' !== $edit_url ) {
			echo '<a href="' . esc_url( $edit_url ) . '" class="page-title-action">'
				. esc_html__( 'Course settings', 'gather-grove-courses' ) . '</a>';
		}

		// Open the real player in a new tab, without enrolling. Two modes,
		// because authors ask two different questions: "is all my content
		// there?" and "what does a student actually see in week one?".
		$preview_url = PreviewAccess::url( $course_id );
		if ( '' !== $preview_url ) {
			echo '<a href="' . esc_url( $preview_url ) . '" class="page-title-action" target="_blank" rel="noopener">'
				. esc_html__( 'Live preview', 'gather-grove-courses' ) . '</a>';
			echo '<a href="' . esc_url( PreviewAccess::url( $course_id, 0, PreviewAccess::MODE_MEMBER ) ) . '" class="page-title-action" target="_blank" rel="noopener">'
				. esc_html__( 'Preview as member', 'gather-grove-courses' ) . '</a>';
		}

		echo '<hr class="wp-header-end" />';

		// Hydration target. builder.js renders the two panes inside this node.
		echo '<div id="gg-courses-builder-app" class="gg-courses-builder__app" data-course-id="' . esc_attr( (string) $course_id ) . '">';
		echo '<p class="gg-courses-builder__loading">' . esc_html__( 'Loading course…', 'gather-grove-courses' ) . '</p>';
		echo '</div>';

		echo '</div>';
	}

	/**
	 * The course picker — the studio's courses with edit links + an add button.
	 */
	private function render_picker( bool $members_only = false ): void {
		// The picker is the FIRST thing an author sees on this menu page, and it
		// needs the same stylesheet as the builder — without it the list renders
		// as unstyled inline text, with the title, status and button running
		// together on one line.
		$this->enqueue_style();

		$courses = get_posts(
			array(
				'post_type'        => CoursePostType::POST_TYPE,
				'post_status'      => array( 'publish', 'draft', 'pending', 'private' ),
				'numberposts'      => 100,
				'orderby'          => 'modified',
				'order'            => 'DESC',
				'suppress_filters' => false,
			)
		);

		echo '<div class="wrap gg-admin gg-courses-builder">';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Courses', 'gather-grove-courses' ) . '</h1>';
		if ( ! $members_only ) {
			echo '<a href="' . esc_url( admin_url( 'post-new.php?post_type=' . CoursePostType::POST_TYPE ) ) . '" class="page-title-action">'
				. esc_html__( 'Add New Course', 'gather-grove-courses' ) . '</a>';
		}
		echo '<hr class="wp-header-end" />';

		if ( $members_only && array() === $courses ) {
			Ui::empty_state(
				__( 'No courses yet', 'gather-grove-courses' ),
				__( 'Once a course has been created, you can add and remove its members here.', 'gather-grove-courses' )
			);
			echo '</div>';
			return;
		}

		if ( array() === $courses ) {
			Ui::empty_state(
				__( 'No courses yet', 'gather-grove-courses' ),
				__( 'Create your first course, then build out its modules and lessons here.', 'gather-grove-courses' ),
				sprintf(
					'<a class="button button-primary" href="%s">%s</a>',
					esc_url( admin_url( 'post-new.php?post_type=' . CoursePostType::POST_TYPE ) ),
					esc_html__( 'Add New Course', 'gather-grove-courses' )
				)
			);
			echo '</div>';
			return;
		}

		Ui::card_open(
			__( 'Your courses', 'gather-grove-courses' ),
			$members_only
				? __( 'Most recently edited first. Open one to see, add, remove or restore its members.', 'gather-grove-courses' )
				: __( 'Most recently edited first. Open one to build its modules and lessons.', 'gather-grove-courses' ),
			'',
			'gg-card--table'
		);

		Ui::table_open(
			array(
				__( 'Course', 'gather-grove-courses' ),
				__( 'Status', 'gather-grove-courses' ),
				'',
			)
		);

		foreach ( $courses as $course ) {
			$edit_url = add_query_arg(
				array(
					'page'   => $members_only ? Menu::SLUG_MEMBERS : 'gather-grove-courses',
					'course' => $course->ID,
				),
				admin_url( 'admin.php' )
			);

			echo '<tr>';

			echo '<td><a class="gg-courses-builder__picker-title" href="' . esc_url( $edit_url ) . '">' . esc_html( get_the_title( $course ) ) . '</a></td>';

			echo '<td>';
			Ui::badge( $this->status_label( $course ), $this->status_tone( $course ) );
			echo '</td>';

			echo '<td><a class="button" href="' . esc_url( $edit_url ) . '">'
				. ( $members_only ? esc_html( Wording::plural( 'member' ) ) : esc_html__( 'Build', 'gather-grove-courses' ) )
				. '</a></td>';

			echo '</tr>';
		}

		Ui::table_close();
		Ui::card_close();

		echo '</div>';
	}

	/**
	 * The page stylesheet. Shared by BOTH views — the picker needs it as much as
	 * the builder does, so it is separate from the builder's script payload.
	 */
	private function enqueue_style(): void {
		wp_enqueue_style(
			self::HANDLE,
			GATHER_GROVE_COURSES_URL . 'assets/css/admin/builder.css',
			array_merge( array( Menu::HANDLE_TOKENS, Menu::HANDLE_ADMIN ), Menu::component_handles() ),
			GATHER_GROVE_COURSES_VERSION
		);
	}

	/**
	 * The human-readable status of a course ("Published", "Draft"), not the raw
	 * `publish`/`draft` database slug. Falls back to the slug for any status
	 * without a registered object.
	 */
	private function status_label( \WP_Post $course ): string {
		$status = (string) get_post_status( $course );
		$object = get_post_status_object( $status );

		return ( null !== $object && '' !== $object->label ) ? (string) $object->label : $status;
	}

	/**
	 * The badge tone for a course's post status.
	 *
	 * Published is the state an author is working toward, so it is the only
	 * `success`; everything else is a shade of not-yet-live rather than an
	 * error, because a draft course is not a problem.
	 */
	private function status_tone( \WP_Post $course ): string {
		return match ( (string) get_post_status( $course ) ) {
			'publish' => 'success',
			'draft'   => 'muted',
			'pending' => 'warning',
			'private' => 'violet',
			default   => 'neutral',
		};
	}

	/**
	 * Enqueue the builder app + its config (REST base, nonce, course id, strings).
	 */
	private function enqueue_assets( int $course_id ): void {
		// The Media Library frame (wp.media) behind every "Choose file" button,
		// and the TinyMCE/Quicktags stack behind rich-text authoring. Both are
		// core bundles the builder only *uses* — it never ships an editor of its
		// own, so an author gets exactly the toolbar they know from post editing.
		wp_enqueue_media();
		wp_enqueue_editor();

		$deps = array();
		

		wp_enqueue_script(
			self::HANDLE,
			GATHER_GROVE_COURSES_URL . 'assets/js/builder.js',
			$deps,
			GATHER_GROVE_COURSES_VERSION,
			true
		);

		// The author's "Authoring format" preference: the format NEW text blocks
		// default to (per-author user meta; the builder persists changes via REST).
		$authoring_format = get_user_meta( get_current_user_id(), 'gg_courses_authoring_format', true );

		wp_localize_script(
			self::HANDLE,
			'gatherGroveCoursesBuilder',
			array(
				'restBase'             => esc_url_raw( rest_url( 'gather-grove/courses/v1' ) ),
				'nonce'                => wp_create_nonce( 'wp_rest' ),
				'courseId'             => $course_id,
				// The Members panel is member data: the builder only shows it to
				// holders of the enrollments capability.
				'canManageEnrollments' => current_user_can( 'gg_manage_enrollments' ),
				// Per-lesson preview: builder.js appends the lesson id, so the
				// nonce is minted once here rather than per lesson.
				'previewUrl'           => PreviewAccess::url( $course_id ),
				'lessonQueryVar'       => \GatherGrove\Courses\Frontend\PlayerView::LESSON_QUERY_VAR,
				'authoringFormat'      => 'md' === $authoring_format ? 'md' : 'html',
				// Where a captured video frame is uploaded (core media endpoint).
				// The author already holds `upload_files` to be here at all —
				// the endpoint re-checks it, and the upload is an ordinary
				// attachment in the Media Library.
				'mediaUploadUrl'       => esc_url_raw( rest_url( 'wp/v2/media' ) ),
				// Choices for the form block's picker. Empty when Forms is absent —
				// the block then renders a "no forms available" note instead of a select.
				'formOptions'          => $this->form_options(),
				// File extensions the watch gate can track, so the builder's
				// "is this gate-able?" check reads the same list the server's
				// Lessons\WatchGate does (which stays the authority on save).
				'trackableExtensions'  => WatchGate::media_extensions(),
				// The server's per-lesson block cap, so "Add block" stops
				// exactly where a save would start truncating.
				'blocksMax'            => LessonContentSanitizer::BLOCKS_MAX,
				'listeningMaxBytes'    => $this->listening_max_bytes(),
				'i18n'                 => $this->strings(),
			)
		);
	}

	/**
	 * Enqueue builder.js in its members-only mode: the Members panel and nothing
	 * else. No media frame, no editor, no interactive or loudness scripts —
	 * there is no lesson to author — and only the config that panel reads.
	 */
	private function enqueue_members_only_assets( int $course_id ): void {
		wp_enqueue_script(
			self::HANDLE,
			GATHER_GROVE_COURSES_URL . 'assets/js/builder.js',
			array(),
			GATHER_GROVE_COURSES_VERSION,
			true
		);

		wp_localize_script(
			self::HANDLE,
			'gatherGroveCoursesBuilder',
			array(
				'restBase'             => esc_url_raw( rest_url( 'gather-grove/courses/v1' ) ),
				'nonce'                => wp_create_nonce( 'wp_rest' ),
				'courseId'             => $course_id,
				'membersOnly'          => true,
				'canManageEnrollments' => true,
				'i18n'                 => $this->strings(),
			)
		);
	}

	/**
	 * The site's forms as a `[{ uuid, title }]` list for the form block's picker,
	 * via the shared {@see \GatherGrove\Courses\Support\FormsCatalog}. A list (not
	 * a map) so the JS keeps the catalog's alphabetical order.
	 *
	 * @return list<array{uuid:string, title:string}>
	 */
	private function form_options(): array {
		$options = array();
		foreach ( $this->forms->options() as $uuid => $title ) {
			$options[] = array(
				'uuid'  => (string) $uuid,
				'title' => (string) $title,
			);
		}

		return $options;
	}

	/**
	 * Translatable strings handed to the JS app (so all copy stays in PHP gettext).
	 *
	 * @return array<string, string>
	 */
	private function strings(): array {
		$strings = array(
			'addModule'               => __( 'Add module', 'gather-grove-courses' ),
			'addLesson'               => __( 'Add lesson', 'gather-grove-courses' ),
			'deleteModule'            => __( 'Delete module', 'gather-grove-courses' ),
			'deleteLesson'            => __( 'Delete lesson', 'gather-grove-courses' ),
			'confirmModule'           => __( 'Delete this module and all its lessons?', 'gather-grove-courses' ),
			'confirmLesson'           => __( 'Delete this lesson?', 'gather-grove-courses' ),
			'untitled'                => __( 'Untitled', 'gather-grove-courses' ),
			'title'                   => __( 'Title', 'gather-grove-courses' ),
			'body'                    => __( 'Body', 'gather-grove-courses' ),
			'videoUrl'                => __( 'Video URL', 'gather-grove-courses' ),
			'audioUrl'                => __( 'Audio URL', 'gather-grove-courses' ),
			'fileUrl'                 => __( 'File URL', 'gather-grove-courses' ),
			'fileLabel'               => __( 'File label', 'gather-grove-courses' ),
			'transcript'              => __( 'Transcript', 'gather-grove-courses' ),
			// Content blocks (ordered multi-block lesson content).
			'lessonContent'           => __( 'Lesson content', 'gather-grove-courses' ),
			'addBlock'                => __( 'Add block', 'gather-grove-courses' ),
			'removeBlock'             => __( 'Remove block', 'gather-grove-courses' ),
			'confirmBlock'            => __( 'Remove this block?', 'gather-grove-courses' ),
			'noBlocks'                => __( 'No content yet. Add a block below — text, video, audio, gallery, file, materials, or form — and arrange them in any order.', 'gather-grove-courses' ),
			'typeForm'                => __( 'Form', 'gather-grove-courses' ),
			'typeInteractive'         => __( 'Interactive', 'gather-grove-courses' ),
			'blockKept'               => __( 'This block can\'t be edited on this site. It is kept exactly as it is.', 'gather-grove-courses' ),
			'formSelect'              => __( 'Form', 'gather-grove-courses' ),
			'formChoose'              => __( '— Choose a form —', 'gather-grove-courses' ),
			'formNone'                => __( 'No forms available. Create one in Gather Grove Forms first.', 'gather-grove-courses' ),
			'formCompletes'           => __( 'Submitting this form completes the lesson', 'gather-grove-courses' ),
			'formCompletesHelp'       => __( 'Use for a closing survey or reflection you want to count as finishing the lesson. Leave off for a mid-lesson prompt. Never applies to lessons completed by live attendance.', 'gather-grove-courses' ),
			'watchGate'               => __( 'Require watching this to complete the lesson', 'gather-grove-courses' ),
			'watchGateUnavailable'    => __( 'Available for video and audio files you upload or host yourself. YouTube, Vimeo, Spotify and other embedded players cannot report how much was watched, so they cannot require watching.', 'gather-grove-courses' ),
			'watchGateHelp'           => __( 'How much of it a member must actually watch. Skipping ahead does not count. The lesson completes on its own once they get there, and the manual button stays off until then. Only applies to video and audio you host yourself — YouTube and Vimeo cannot report this.', 'gather-grove-courses' ),
			// "Also show in Resources" — per video / audio / file / materials block.
			'inResources'             => __( 'Also show in Resources', 'gather-grove-courses' ),
			'inResourcesMediaHelp'    => __( 'Members can come back to it from the course’s Resources tab, grouped under this lesson. Playing it there does not count toward completing the lesson.', 'gather-grove-courses' ),
			'inResourcesFilesHelp'    => __( 'Lists it in the course’s Resources tab, grouped under this lesson. While “Include files attached to lessons” is on, every lesson file is listed there anyway — this keeps it listed if you turn that off.', 'gather-grove-courses' ),
			'blocksMax'               => __( 'This lesson has reached the maximum number of blocks.', 'gather-grove-courses' ),
			'format'                  => __( 'Format', 'gather-grove-courses' ),
			'formatHtml'              => __( 'Rich text', 'gather-grove-courses' ),
			'formatMarkdown'          => __( 'Markdown', 'gather-grove-courses' ),
			'mdHelp'                  => __( 'Markdown — converted on save.', 'gather-grove-courses' ),
			// Media Library picker (wp.media) — one button per URL-bearing field.
			'chooseMedia'             => __( 'Choose file', 'gather-grove-courses' ),
			'chooseVideo'             => __( 'Choose video', 'gather-grove-courses' ),
			'chooseAudio'             => __( 'Choose audio', 'gather-grove-courses' ),
			'chooseImages'            => __( 'Add images', 'gather-grove-courses' ),
			'mediaTitleVideo'         => __( 'Choose a video', 'gather-grove-courses' ),
			'mediaTitleAudio'         => __( 'Choose an audio file', 'gather-grove-courses' ),
			'mediaTitleFile'          => __( 'Choose a file', 'gather-grove-courses' ),
			'mediaTitleImages'        => __( 'Add images to the gallery', 'gather-grove-courses' ),
			'mediaUse'                => __( 'Use this file', 'gather-grove-courses' ),
			'videoUrlHelp'            => __( 'Paste a YouTube or Vimeo link, or choose a video from your Media Library. YouTube videos must be Public or Unlisted — Private videos cannot be embedded.', 'gather-grove-courses' ),
			// Drag and drop reordering.
			'dragHandle'              => __( 'Drag to reorder', 'gather-grove-courses' ),
			'previewLesson'           => __( 'Preview this lesson', 'gather-grove-courses' ),
			'authoringFormat'         => __( 'Authoring format', 'gather-grove-courses' ),
			'authoringFormatHelp'     => __( 'The default format for new text blocks you add. Each text block keeps its own toggle.', 'gather-grove-courses' ),
			// Materials (a downloads block; any lesson can carry one).
			'materials'               => __( 'Materials (downloads)', 'gather-grove-courses' ),
			'materialsHelp'           => __( 'Downloadable files offered with this lesson — worksheets, PDFs, audio downloads. Shown as a titled "Materials" list wherever this block sits.', 'gather-grove-courses' ),
			'addMaterial'             => __( 'Add material', 'gather-grove-courses' ),
			'removeMaterial'          => __( 'Remove material', 'gather-grove-courses' ),
			'materialLabel'           => __( 'Label', 'gather-grove-courses' ),
			'materialUrl'             => __( 'File URL', 'gather-grove-courses' ),
			'isPreview'               => __( 'Free preview (viewable without enrolling)', 'gather-grove-courses' ),
			'save'                    => __( 'Save lesson', 'gather-grove-courses' ),
			'saved'                   => __( 'Saved', 'gather-grove-courses' ),
			'saving'                  => __( 'Saving…', 'gather-grove-courses' ),
			'selectLesson'            => __( 'Select a lesson to edit, or add one.', 'gather-grove-courses' ),
			'error'                   => __( 'Something went wrong. Please try again.', 'gather-grove-courses' ),
			// Block type labels (the add-block menu + each block card's tag).
			'typeText'                => __( 'Text', 'gather-grove-courses' ),
			'typeVideo'               => __( 'Video (embed)', 'gather-grove-courses' ),
			'typeAudio'               => __( 'Audio (embed)', 'gather-grove-courses' ),
			'typeGallery'             => __( 'Image gallery', 'gather-grove-courses' ),
			'typeFile'                => __( 'Downloadable file', 'gather-grove-courses' ),
			// Layout blocks: the author's own rhythm (every other gap is uniform).
			'typeSpacer'              => __( 'Spacer', 'gather-grove-courses' ),
			'typeDivider'             => __( 'Divider', 'gather-grove-courses' ),
			'spacerSize'              => __( 'Space', 'gather-grove-courses' ),
			'spacerHelp'              => __( 'Extra breathing room before the next block. Blocks are otherwise evenly spaced.', 'gather-grove-courses' ),
			'sizeSmall'               => __( 'Small', 'gather-grove-courses' ),
			'sizeMedium'              => __( 'Medium', 'gather-grove-courses' ),
			'sizeLarge'               => __( 'Large', 'gather-grove-courses' ),
			'sizeXLarge'              => __( 'Extra large', 'gather-grove-courses' ),
			// The rich-text "Text size" menu (TinyMCE styleselect) — class-based.
			// Video poster (the frame shown before play on self-hosted video).
			'posterImage'             => __( 'Poster image', 'gather-grove-courses' ),
			'posterHelp'              => __( 'The still shown before the video plays. Captured from the video automatically when you choose one from the Media Library — or pick a moment and capture again, or choose any image. YouTube and Vimeo use their own thumbnail.', 'gather-grove-courses' ),
			'choosePoster'            => __( 'Choose image', 'gather-grove-courses' ),
			'captureFrame'            => __( 'Capture frame', 'gather-grove-courses' ),
			'captureAt'               => __( 'at second', 'gather-grove-courses' ),
			'capturing'               => __( 'Capturing…', 'gather-grove-courses' ),
			'captureFailed'           => __( 'Could not capture a frame from this video (it may be on another site). Choose an image instead.', 'gather-grove-courses' ),
			'addMissingPosters'       => __( 'Add missing posters', 'gather-grove-courses' ),
			/* translators: %d: how many videos got a poster. */
			'postersAdded'            => __( 'Added %d poster(s). Save the lesson to keep them.', 'gather-grove-courses' ),
			'postersNone'             => __( 'Every video file here already has a poster.', 'gather-grove-courses' ),
			'mediaTitlePoster'        => __( 'Choose a poster image', 'gather-grove-courses' ),
			'mediaTitleCover'         => __( 'Choose cover art', 'gather-grove-courses' ),
			'audioCard'               => __( 'Practice card (optional)', 'gather-grove-courses' ),
			'audioCardHelp'           => __( 'Add any of these and members see this audio as a card: square cover art, the title, who is teaching, the player and a short description. Leave them all empty for the plain player.', 'gather-grove-courses' ),
			'audioCover'              => __( 'Cover art', 'gather-grove-courses' ),
			'audioCoverHelp'          => __( 'A square image works best. It is shown beside the title.', 'gather-grove-courses' ),
			'audioTitle'              => __( 'Title', 'gather-grove-courses' ),
			'audioTeacher'            => __( 'Teacher line', 'gather-grove-courses' ),
			'audioTeacherPlaceholder' => __( 'e.g. with Jordan Lee', 'gather-grove-courses' ),
			'audioDescription'        => __( 'Description', 'gather-grove-courses' ),
			'mediaTitleLessonImage'   => __( 'Choose the lesson image', 'gather-grove-courses' ),
			'lessonImage'             => __( 'Lesson image (optional)', 'gather-grove-courses' ),
			'lessonImageHelp'         => __( "The picture beside this lesson in the course menu, when the course shows thumbnails (Course settings › Lesson list). Leave empty to use the lesson's first video poster.", 'gather-grove-courses' ),
			'sizeNormal'              => __( 'Normal text', 'gather-grove-courses' ),
			'sizeLead'                => __( 'Lead (largest)', 'gather-grove-courses' ),
			'dividerStyle'            => __( 'Style', 'gather-grove-courses' ),
			'dividerLine'             => __( 'Line', 'gather-grove-courses' ),
			'dividerDots'             => __( 'Dots', 'gather-grove-courses' ),
			'dividerShort'            => __( 'Short accent line', 'gather-grove-courses' ),
			'galleryUrls'             => __( 'Image URLs (one per line)', 'gather-grove-courses' ),
			'galleryHelp'             => __( 'One image URL per line.', 'gather-grove-courses' ),
			'moveUp'                  => __( 'Move up', 'gather-grove-courses' ),
			'moveDown'                => __( 'Move down', 'gather-grove-courses' ),
			'newModuleTitle'          => __( 'New module', 'gather-grove-courses' ),
			'newLessonTitle'          => __( 'New lesson', 'gather-grove-courses' ),
			// Gate config (ADR 0009): module prerequisite.
			'unlocksAfter'            => __( 'Unlocks after', 'gather-grove-courses' ),
			'noPrereq'                => __( '— Available immediately —', 'gather-grove-courses' ),
			// Lesson metadata.
			'duration'                => __( 'Estimated duration (minutes)', 'gather-grove-courses' ),
			'durationHelp'            => __( 'Shown as a "~N min" badge next to the lesson in the player. Leave blank for none.', 'gather-grove-courses' ),
			// Resource Library (1.23.0): course-wide sections + lesson sourcing.
			'resourcesTitle'          => __( 'Resource Library', 'gather-grove-courses' ),
			'resourcesIntro'          => __( 'A "Resources" tab in the player listing every download in one place. Add course-wide sections here (a syllabus, a welcome pack); files attached to lessons are gathered in automatically, by module. To add a lesson’s video or audio too, tick "Also show in Resources" on that block — the library is then grouped by lesson.', 'gather-grove-courses' ),
			'resourcesFollowGate'     => __( 'Lesson files follow prerequisite locks', 'gather-grove-courses' ),
			'resourcesFollowHelp'     => __( 'On: a lesson’s files, video and audio only appear once that lesson has unlocked for the member. Off: everything is listed from day one. Course-wide sections are always open to enrolled members.', 'gather-grove-courses' ),
			'resourcesIncludeLessons' => __( 'Include files attached to lessons', 'gather-grove-courses' ),
			'addSection'              => __( 'Add section', 'gather-grove-courses' ),
			'sectionTitle'            => __( 'Section title', 'gather-grove-courses' ),
			'removeSection'           => __( 'Remove section', 'gather-grove-courses' ),
			'confirmSection'          => __( 'Remove this section and its resources?', 'gather-grove-courses' ),
			'addResource'             => __( 'Add resource', 'gather-grove-courses' ),
			'removeResource'          => __( 'Remove resource', 'gather-grove-courses' ),
			'resourceLabel'           => __( 'Label', 'gather-grove-courses' ),
			'resourceUrl'             => __( 'File URL', 'gather-grove-courses' ),
			'noSections'              => __( 'No course-wide sections yet. Lesson files still appear in the Resources tab on their own.', 'gather-grove-courses' ),
			'saveResources'           => __( 'Save resources', 'gather-grove-courses' ),
			// Members panel (add / remove people).
			'membersTitle'            => Wording::plural( 'member' ),
			'membersIntro'            => sprintf( /* translators: 1: the studio's word for members (plural, lowercase), 2: its word for a course (lowercase). */ __( 'Everyone enrolled in this %2$s. Add %1$s by name or email, or remove someone — their progress is kept if you add them back.', 'gather-grove-courses' ), Wording::lower( 'member', true ), Wording::lower( 'course' ) ),
			'noMembers'               => __( 'Nobody is enrolled yet.', 'gather-grove-courses' ),
			'addPerson'               => __( 'Add a person', 'gather-grove-courses' ),
			'searchPeople'            => __( 'Search by name or email', 'gather-grove-courses' ),
			'noPeopleFound'           => __( 'No one matches that search.', 'gather-grove-courses' ),
			'alreadyEnrolled'         => __( 'Already enrolled', 'gather-grove-courses' ),
			'addToCourse'             => __( 'Add', 'gather-grove-courses' ),
			'removeMember'            => __( 'Remove', 'gather-grove-courses' ),
			'confirmRemoveMember'     => __( 'Remove this person from the course? Their progress is kept.', 'gather-grove-courses' ),
			'membersViewActive'       => __( 'Enrolled', 'gather-grove-courses' ),
			'membersViewRemoved'      => __( 'Removed', 'gather-grove-courses' ),
			'removedIntro'            => __( 'People removed from this course, by hand or by a refund. Restore brings them back with their progress.', 'gather-grove-courses' ),
			'noRemoved'               => __( 'Nobody has been removed.', 'gather-grove-courses' ),
			/* translators: %s: the date the person was removed. */
			'removedOn'               => __( 'Removed %s', 'gather-grove-courses' ),
			'restoreMember'           => __( 'Restore', 'gather-grove-courses' ),
		);

		

		return $strings;
	}

	/**
	 * The largest listening clip a question will keep, in bytes, so the
	 * builder can warn before a save drops it. 0 where quizzes aren't offered.
	 */
	private function listening_max_bytes(): int {
		$bytes = 0;
		

		return $bytes;
	}
}
