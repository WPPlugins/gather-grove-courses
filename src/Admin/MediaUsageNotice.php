<?php
/**
 * Media Library guard: show where a file is used before anyone deletes it.
 *
 * @package GatherGrove\Courses\Admin
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Admin;

use GatherGrove\Courses\Lessons\MediaUsage;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Two lessons from chakrabreathing.org, where a helper deleted sixteen lesson
 * videos across two afternoons (2026-09-14, 2026-09-25):
 *
 * 1. **Nothing said the files were in use.** Lessons reference media by URL,
 *    so WordPress's delete prompt was the generic one. Now the Attachment
 *    Details panel lists the lessons ("Used in lessons"), the list view gets a
 *    Lessons column, and every permanent-delete confirm names the lessons that
 *    will break ({@see MediaUsage}, `assets/js/media-usage.js`).
 * 2. **The upload limit read like a storage limit.** Core's "exceeds the
 *    maximum upload size for this site" sent them to delete old files to make
 *    room. The limit is per file; deleting frees nothing. The message and the
 *    uploader's "Maximum upload file size" line now say so.
 *
 * Nothing here blocks a delete — an author who means it can still remove a
 * file. It only makes sure they know what it is attached to first.
 */
final class MediaUsageNotice {

	public const HANDLE = 'gather-grove-courses-media-usage';

	/**
	 * The list view's delete-confirm listener (Media → Library in list mode,
	 * where core does not load the media modal and so not HANDLE either).
	 */
	public const ROW_CONFIRM_HANDLE = 'gather-grove-courses-media-row-confirm';

	private const COLUMN = 'gather_grove_courses_usage';

	/**
	 * Core's plupload message, matched exactly (default text domain).
	 */
	private const CORE_SIZE_MESSAGE = '%s exceeds the maximum upload size for this site.';

	public function __construct( private readonly MediaUsage $usage ) {}

	public function register_hooks(): void {
		add_filter( 'attachment_fields_to_edit', array( $this, 'add_usage_field' ), 10, 2 );
		add_filter( 'wp_prepare_attachment_for_js', array( $this, 'add_usage_to_js' ), 10, 2 );
		add_filter( 'manage_media_columns', array( $this, 'add_column' ) );
		add_action( 'manage_media_custom_column', array( $this, 'render_column' ), 10, 2 );
		add_filter( 'media_row_actions', array( $this, 'confirm_row_delete' ), 10, 2 );
		add_action( 'wp_enqueue_media', array( $this, 'enqueue' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_row_confirm' ) );
		add_action( 'post-upload-ui', array( $this, 'render_upload_hint' ) );
		add_filter( 'gettext_default', array( $this, 'explain_size_limit' ), 10, 2 );
	}

	/**
	 * "Used in lessons" row in the Attachment Details panel — the panel with
	 * the "Delete permanently" link in it.
	 *
	 * @param array<string,mixed> $fields
	 * @return array<string,mixed>
	 */
	public function add_usage_field( $fields, $post ) {
		if ( ! is_array( $fields ) || ! $post instanceof WP_Post || ! current_user_can( 'upload_files' ) ) {
			return $fields;
		}
		$usage = $this->usage->for_attachment( (int) $post->ID );
		if ( array() === $usage ) {
			return $fields;
		}

		$items = '';
		foreach ( $usage as $row ) {
			$items .= '<li>' . $this->link( $row ) . '</li>';
		}

		$fields[ self::COLUMN ] = array(
			'label'         => __( 'Used in lessons', 'gather-grove-courses' ),
			'input'         => 'html',
			'html'          => '<div class="gg-courses-media-usage" style="border-left:4px solid #dba617;padding:4px 8px;background:#fcf9e8">'
				. '<ul style="margin:0 0 6px">' . $items . '</ul>'
				. '<strong>' . esc_html__( 'Deleting this file breaks these lessons for students.', 'gather-grove-courses' ) . '</strong>'
				. '</div>',
			'show_in_edit'  => true,
			'show_in_modal' => true,
		);

		return $fields;
	}

	/**
	 * `gatherGroveCoursesUsage` on each attachment the media grid loads — plain
	 * "Course › Lesson" labels for the delete confirms.
	 *
	 * @param array<string,mixed> $response
	 * @return array<string,mixed>
	 */
	public function add_usage_to_js( $response, $attachment ) {
		if ( ! is_array( $response ) || ! $attachment instanceof WP_Post || ! current_user_can( 'upload_files' ) ) {
			return $response;
		}

		$response['gatherGroveCoursesUsage'] = array_map( array( $this, 'label' ), $this->usage->for_attachment( (int) $attachment->ID ) );

		return $response;
	}

	/**
	 * @param array<string,string> $columns
	 * @return array<string,string>
	 */
	public function add_column( $columns ) {
		if ( ! is_array( $columns ) ) {
			return $columns;
		}
		$columns[ self::COLUMN ] = __( 'Lessons', 'gather-grove-courses' );

		return $columns;
	}

	public function render_column( $column, $post_id ): void {
		if ( self::COLUMN !== $column ) {
			return;
		}
		$usage = $this->usage->for_attachment( (int) $post_id );
		if ( array() === $usage ) {
			echo '<span aria-hidden="true">—</span>';
			return;
		}

		$links = array_map( array( $this, 'link' ), $usage );
		echo wp_kses_post( implode( '<br>', $links ) );
	}

	/**
	 * List view's "Delete Permanently" row link: core confirms with a generic
	 * prompt (or, in the Trash, not at all). Name the lessons instead.
	 *
	 * @param array<string,string> $actions
	 * @return array<string,string>
	 */
	public function confirm_row_delete( $actions, $post ) {
		if ( ! is_array( $actions ) || empty( $actions['delete'] ) || ! $post instanceof WP_Post ) {
			return $actions;
		}
		$usage = $this->usage->for_attachment( (int) $post->ID );
		if ( array() === $usage ) {
			return $actions;
		}

		// The message rides as a data attribute; assets/js/media-row-confirm.js
		// asks it (no inline handler). Core's own generic onclick is dropped so
		// the member sees exactly one confirm, and it names the lessons.
		$message = $this->single_message( (string) basename( (string) get_attached_file( $post->ID ) ), $usage );
		$confirm = ' data-gather-grove-courses-delete-confirm="' . esc_attr( $message ) . '"';

		$link = (string) preg_replace( "/\s+onclick='[^']*'/", '', $actions['delete'] );
		$link = (string) preg_replace( '/^<a\b/', '<a' . $confirm, $link, 1 );

		$actions['delete'] = $link;

		return $actions;
	}

	public function enqueue(): void {
		if ( ! current_user_can( 'upload_files' ) ) {
			return;
		}

		wp_enqueue_script(
			self::HANDLE,
			GATHER_GROVE_COURSES_URL . 'assets/js/media-usage.js',
			array( 'jquery', 'media-views' ),
			GATHER_GROVE_COURSES_VERSION,
			true
		);
		wp_localize_script(
			self::HANDLE,
			'gatherGroveCoursesMediaUsage',
			array(
				'i18n' => array(
					'single' => $this->single_template(),
					/* translators: %s: file names, each followed by its bulleted lessons. */
					'bulk'   => __( "Some of these files are used in lessons:\n\n%s\n\nDeleting them breaks those lessons for students. The site is not short on storage — deleting files never makes room for a bigger upload.\n\nDelete them permanently anyway?", 'gather-grove-courses' ),
				),
			)
		);
	}

	/**
	 * Media → Library (list mode): the listener behind the row links'
	 * `data-gather-grove-courses-delete-confirm` message.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public function enqueue_row_confirm( $hook_suffix ): void {
		if ( 'upload.php' !== $hook_suffix || ! current_user_can( 'upload_files' ) ) {
			return;
		}

		wp_enqueue_script(
			self::ROW_CONFIRM_HANDLE,
			GATHER_GROVE_COURSES_URL . 'assets/js/media-row-confirm.js',
			array(),
			GATHER_GROVE_COURSES_VERSION,
			true
		);
	}

	public function render_upload_hint(): void {
		echo '<p class="gg-courses-upload-hint">'
			. esc_html__( 'That limit is per file, not a storage limit — deleting other files will not make room. For a bigger video, compress it first or add it to the lesson as a YouTube or Vimeo link.', 'gather-grove-courses' )
			. '</p>';
	}

	/**
	 * Replace core's "exceeds the maximum upload size for this site", which
	 * reads like the site is full.
	 */
	public function explain_size_limit( $translation, $text ) {
		if ( self::CORE_SIZE_MESSAGE !== $text ) {
			return $translation;
		}

		return sprintf(
			/* translators: 1: placeholder for the file name (keep as %s), 2: the per-file limit, e.g. "100 MB". */
			__( '%1$s is larger than the %2$s per-file upload limit. The site has plenty of storage — please compress the file, or add it to the lesson as a YouTube or Vimeo link.', 'gather-grove-courses' ),
			'%s',
			size_format( wp_max_upload_size() )
		);
	}

	/**
	 * @param list<array<string,mixed>> $usage
	 */
	private function single_message( string $file, array $usage ): string {
		$lines = array_map(
			fn ( array $row ): string => '  • ' . $this->label( $row ),
			$usage
		);

		return str_replace( array( '%1$s', '%2$s' ), array( $file, implode( "\n", $lines ) ), $this->single_template() );
	}

	private function single_template(): string {
		/* translators: 1: file name, 2: bulleted list of "Course › Lesson" entries. */
		return __( "“%1\$s” is used in these lessons:\n\n%2\$s\n\nIf you delete it, students will find a broken video or file there. The site is not short on storage — deleting files never makes room for a bigger upload.\n\nDelete it permanently anyway?", 'gather-grove-courses' );
	}

	/**
	 * @param array<string,mixed> $row
	 */
	private function label( array $row ): string {
		$label = (string) $row['course_title'] . ' › ' . (string) $row['lesson_title'];
		if ( ! empty( $row['is_draft'] ) ) {
			$label .= ' ' . __( '(draft)', 'gather-grove-courses' );
		}

		return $label;
	}

	/**
	 * @param array<string,mixed> $row
	 */
	private function link( array $row ): string {
		return '<a href="' . esc_url( (string) $row['edit_url'] ) . '">' . esc_html( $this->label( $row ) ) . '</a>';
	}
}
