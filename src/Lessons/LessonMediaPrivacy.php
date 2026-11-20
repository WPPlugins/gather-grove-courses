<?php
/**
 * Lesson media stays out of WordPress's public media lists.
 *
 * @package GatherGrove\Courses\Lessons
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Lessons;

use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the files lessons use out of WordPress's public media surfaces.
 *
 * 🐛 Security audit 2026-11-19 (M6). Lesson videos, PDFs and practice audio
 * are ordinary Media Library attachments, and core serves those to anyone:
 * `GET /wp/v2/media?media_type=video` listed every lesson video with its
 * `source_url` to a logged-out visitor, and `/wp/v2/media/{id}` and the
 * attachment page opened them one by one. Communities closed the same doors
 * for room files in 1.80.3 (`RoomUploadPrivacy`); this is the Courses half.
 *
 * Lessons reference media by URL, never by id ({@see MediaReferences}), so
 * the set of lesson files is worked out from the lessons themselves:
 * {@see self::lesson_attachment_ids()} reads every lesson's `content_json`,
 * takes each path under `uploads/` (and an image's original behind a resized
 * name), and maps them to attachment ids in one query. Drafts count, as they
 * do for the "Used in lessons" guard. The set is cached until a lesson
 * changes.
 *
 * Who still sees them in those lists: anyone who may manage media
 * (`upload_files`) or courses (`gg_manage_courses`). Members don't need the
 * lists: the player loads each file by its URL.
 *
 * ⚠ Discovery, not the bytes: a file's `/wp-content/uploads/` URL still
 * serves it to whoever has the link (the same limit `RoomUploadPrivacy`
 * documents). Protected storage behind a gated download is a larger change.
 *
 * Denial answers like a missing id (404, `rest_post_invalid_id`), so it is no
 * existence oracle.
 */
final class LessonMediaPrivacy {

	private const SINGLE_ROUTE = '#^/wp/v2/media/(\d+)/?$#';

	private const CACHE_KEY = 'gather_grove_courses_lesson_media_ids';

	/** @var list<int>|null */
	private ?array $ids = null;

	public function __construct( private readonly LessonRepository $lessons ) {}

	public function register_hooks(): void {
		add_filter( 'rest_attachment_query', array( $this, 'filter_collection' ), 10, 2 );
		add_filter( 'rest_request_before_callbacks', array( $this, 'guard_single' ), 10, 3 );
		add_action( 'template_redirect', array( $this, 'guard_attachment_page' ), 1 );
	}

	/**
	 * May the current viewer see lesson files in WordPress's media surfaces?
	 */
	public static function viewer_may_list(): bool {
		return current_user_can( 'upload_files' ) || current_user_can( 'gg_manage_courses' );
	}

	/**
	 * `GET /wp/v2/media`: leave the lesson files out.
	 *
	 * @param mixed $args    WP_Query args.
	 * @param mixed $request The request (unused).
	 * @return array<string,mixed>
	 */
	public function filter_collection( $args, $request = null ): array {
		unset( $request );
		$args = is_array( $args ) ? $args : array();

		if ( self::viewer_may_list() ) {
			return $args;
		}

		$hidden = $this->lesson_attachment_ids();
		if ( array() !== $hidden ) {
			$existing             = isset( $args['post__not_in'] ) ? array_map( 'intval', (array) $args['post__not_in'] ) : array();
			$args['post__not_in'] = array_values( array_unique( array_merge( $existing, $hidden ) ) ); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- the rule has to be in the query or pagination totals leak the count.
		}

		return $args;
	}

	/**
	 * `GET /wp/v2/media/{id}`: a lesson file answers like an id that does not
	 * exist.
	 *
	 * @param mixed           $response Result so far.
	 * @param mixed           $handler  Route handler.
	 * @param WP_REST_Request $request  The request.
	 * @return mixed
	 */
	public function guard_single( $response, $handler, $request ) {
		unset( $handler );
		if ( ! $request instanceof WP_REST_Request || 'GET' !== $request->get_method() ) {
			return $response;
		}
		if ( ! preg_match( self::SINGLE_ROUTE, $request->get_route(), $m ) ) {
			return $response;
		}
		if ( self::viewer_may_list() || ! $this->is_lesson_file( (int) $m[1] ) ) {
			return $response;
		}

		return new WP_Error( 'rest_post_invalid_id', __( 'Invalid post ID.', 'gather-grove-courses' ), array( 'status' => 404 ) );
	}

	/**
	 * The attachment page of a lesson file is a 404 for everyone else.
	 */
	public function guard_attachment_page(): void {
		if ( ! is_attachment() || self::viewer_may_list() ) {
			return;
		}
		if ( ! $this->is_lesson_file( (int) get_queried_object_id() ) ) {
			return;
		}

		global $wp_query;
		$wp_query->set_404();
		status_header( 404 );
		nocache_headers();
	}

	/**
	 * Forget the per-request memo and the cached set (tests; a lesson changed
	 * outside the repository).
	 */
	public function reset(): void {
		$this->ids = null;
		delete_transient( self::CACHE_KEY );
	}

	public function is_lesson_file( int $attachment_id ): bool {
		return $attachment_id > 0 && in_array( $attachment_id, $this->lesson_attachment_ids(), true );
	}

	/**
	 * Attachment ids any lesson (draft or published) points at.
	 *
	 * @return list<int>
	 */
	public function lesson_attachment_ids(): array {
		if ( null !== $this->ids ) {
			return $this->ids;
		}

		$stamp  = $this->lessons->content_stamp();
		$cached = get_transient( self::CACHE_KEY );
		if ( is_array( $cached ) && ( $cached['stamp'] ?? null ) === $stamp && is_array( $cached['ids'] ?? null ) ) {
			$this->ids = array_map( 'intval', $cached['ids'] );
			return $this->ids;
		}

		$paths = array();
		foreach ( $this->lessons->media_scan_rows() as $row ) {
			foreach ( self::upload_paths( $row['content_json'] ) as $path ) {
				$paths[ $path ] = true;
			}
		}

		$ids = self::attachment_ids_for( array_keys( $paths ) );
		set_transient(
			self::CACHE_KEY,
			array(
				'stamp' => $stamp,
				'ids'   => $ids,
			),
			DAY_IN_SECONDS
		);

		$this->ids = $ids;

		return $ids;
	}

	/**
	 * The paths under `uploads/` a lesson body references, plus the original
	 * behind a resized image name (`photo-300x200.jpg` → `photo.jpg`).
	 *
	 * @return list<string>
	 */
	public static function upload_paths( string $content_json ): array {
		$body = str_replace( '\\/', '/', $content_json );
		if ( ! preg_match_all( '#/uploads/([^"\'\s?\#<>\\\\]+)#', $body, $m ) ) {
			return array();
		}

		$out = array();
		foreach ( $m[1] as $path ) {
			$path             = rawurldecode( $path );
			$out[ $path ]     = true;
			$original         = (string) preg_replace( '/-\d+x\d+(?=\.[A-Za-z0-9]+$)/', '', $path );
			$out[ $original ] = true;
		}

		return array_keys( $out );
	}

	/**
	 * @param list<string> $paths Paths relative to the uploads directory.
	 * @return list<int>
	 */
	private static function attachment_ids_for( array $paths ): array {
		global $wpdb;

		if ( array() === $paths ) {
			return array();
		}

		// One read of every attachment's stored path, matched here: no
		// interpolated IN-list, and the result is cached until a lesson
		// changes, so it runs about once a day.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one cached scan of core's postmeta.
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", '_wp_attached_file' ), ARRAY_A );
		$wanted = array_fill_keys( $paths, true );

		$ids = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$file = ltrim( str_replace( '\\', '/', (string) $row['meta_value'] ), '/' );
			$pos  = strpos( $file, 'uploads/' );
			if ( false !== $pos ) {
				$file = substr( $file, $pos + 8 );
			}
			if ( isset( $wanted[ $file ] ) ) {
				$ids[] = (int) $row['post_id'];
			}
		}

		$ids = array_values( array_unique( $ids ) );
		sort( $ids );

		return $ids;
	}
}
