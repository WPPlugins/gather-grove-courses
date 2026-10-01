<?php
/**
 * Which lessons use a Media Library file.
 *
 * @package GatherGrove\Courses\Lessons
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Lessons;

use GatherGrove\Courses\Admin\Menu;

defined( 'ABSPATH' ) || exit;

/**
 * Answers "is this file in a lesson?" for the Media Library guard
 * ({@see \GatherGrove\Courses\Admin\MediaUsageNotice}).
 *
 * 🐛 Why this exists: on chakrabreathing.org a helper hit the per-file upload
 * limit twice (2026-09-14, 2026-09-25), read it as "storage full", and
 * permanently deleted nine lesson videos from the Media Library to make room.
 * WordPress's delete prompt says only "You are about to permanently delete
 * this item" — nothing said students were watching it. Lessons reference
 * media by URL, so WordPress has no idea they are in use.
 *
 * The lesson table is read once per request and memoized, so the Media
 * Library grid (which prepares 40–80 attachments per page) costs one query.
 */
final class MediaUsage {

	/**
	 * @var list<array{id:int, course_id:int, title:string, status:string, content_json:string}>|null
	 */
	private ?array $rows = null;

	/**
	 * @var array<int, list<array<string,mixed>>>
	 */
	private array $cache = array();

	public function __construct( private readonly LessonRepository $lessons ) {}

	/**
	 * Lessons that reference the attachment, in course then lesson order.
	 *
	 * @return list<array{lesson_id:int, lesson_title:string, course_id:int, course_title:string, is_draft:bool, edit_url:string}>
	 */
	public function for_attachment( int $attachment_id ): array {
		if ( $attachment_id <= 0 ) {
			return array();
		}
		if ( isset( $this->cache[ $attachment_id ] ) ) {
			return $this->cache[ $attachment_id ];
		}

		$metadata = wp_get_attachment_metadata( $attachment_id );
		$needles  = MediaReferences::needles(
			(string) get_post_meta( $attachment_id, '_wp_attached_file', true ),
			is_array( $metadata ) ? $metadata : array()
		);

		$found = array();
		if ( array() !== $needles ) {
			foreach ( $this->rows() as $row ) {
				if ( ! MediaReferences::matches( $row['content_json'], $needles ) ) {
					continue;
				}
				$found[] = array(
					'lesson_id'    => $row['id'],
					'lesson_title' => '' !== $row['title'] ? $row['title'] : __( '(untitled lesson)', 'gather-grove-courses' ),
					'course_id'    => $row['course_id'],
					'course_title' => (string) get_the_title( $row['course_id'] ),
					'is_draft'     => 'published' !== $row['status'],
					'edit_url'     => add_query_arg(
						array(
							'page'   => Menu::SLUG_TOP,
							'course' => $row['course_id'],
						),
						admin_url( 'admin.php' )
					),
				);
			}
		}

		$this->cache[ $attachment_id ] = $found;

		return $found;
	}

	/**
	 * Forget the memo — a lesson save in the same request (tests) changes the answer.
	 */
	public function reset(): void {
		$this->rows  = null;
		$this->cache = array();
	}

	/**
	 * @return list<array{id:int, course_id:int, title:string, status:string, content_json:string}>
	 */
	private function rows(): array {
		if ( null === $this->rows ) {
			$this->rows = $this->lessons->media_scan_rows();
		}

		return $this->rows;
	}
}
