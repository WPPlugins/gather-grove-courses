<?php
/**
 * Production LearnDash reader — reads the live LearnDash install on this site.
 *
 * @package GatherGrove\Courses\Import\LearnDash
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Import\LearnDash;

use wpdb;

/**
 * Reads a co-installed LearnDash's data through its CPTs, association meta, and
 * the user-activity table. Strictly read-only — LearnDash data is never touched
 * by the migrator (courses-spec §7.3).
 *
 * Association is read through LearnDash's back-compat per-post meta
 * (`course_id` on lessons, `course_id` + `lesson_id` on topics), which is stable
 * across LearnDash versions, rather than the serialized `ld_course_steps` blob.
 * Section headings live only in that blob, so they are not surfaced here yet;
 * the counts below are best-effort and get hardened against a real LearnDash
 * install during the deferred live-check (the reader sits behind
 * {@see LearnDashReader} precisely so this can change without touching the scan
 * or mapping layers).
 */
final class WpdbLearnDashReader implements LearnDashReader {

	private const COURSE_CPT = 'sfwd-courses';
	private const LESSON_CPT = 'sfwd-lessons';
	private const TOPIC_CPT  = 'sfwd-topic';
	private const GROUP_CPT  = 'groups';

	public function __construct( private readonly wpdb $wpdb ) {}

	public function is_available(): bool {
		return defined( 'LEARNDASH_VERSION' ) || post_type_exists( self::COURSE_CPT );
	}

	public function version(): ?string {
		return defined( 'LEARNDASH_VERSION' ) ? (string) LEARNDASH_VERSION : null;
	}

	public function courses(): array {
		$posts = get_posts(
			array(
				'post_type'   => self::COURSE_CPT,
				'post_status' => 'any',
				'numberposts' => -1,
				'orderby'     => 'title',
				'order'       => 'ASC',
			)
		);

		$out = array();
		foreach ( $posts as $post ) {
			$out[] = array(
				'ld_id'       => (int) $post->ID,
				'title'       => (string) $post->post_title,
				'description' => (string) $post->post_excerpt,
				'status'      => (string) $post->post_status,
			);
		}

		return $out;
	}

	public function course_tree( int $ld_course_id ): array {
		$lessons = $this->child_posts( self::LESSON_CPT, array( 'course_id' => $ld_course_id ) );

		$lessons_out = array();
		foreach ( $lessons as $lesson ) {
			$topics     = $this->child_posts(
				self::TOPIC_CPT,
				array(
					'course_id' => $ld_course_id,
					'lesson_id' => (int) $lesson->ID,
				)
			);
			$topics_out = array();
			foreach ( $topics as $topic ) {
				$topics_out[] = array(
					'ld_id'        => (int) $topic->ID,
					'title'        => (string) $topic->post_title,
					'content_type' => 'text',
				);
			}

			$lessons_out[] = array(
				'ld_id'        => (int) $lesson->ID,
				'title'        => (string) $lesson->post_title,
				'has_content'  => '' !== trim( (string) $lesson->post_content ),
				'content_type' => 'text',
				'topics'       => $topics_out,
			);
		}

		return array(
			// Section headings live only in the serialized ld_course_steps blob,
			// not surfaced through the per-post-meta association used here.
			'sections' => array(),
			'lessons'  => $lessons_out,
		);
	}

	public function step_content( int $ld_post_id ): array {
		$post = get_post( $ld_post_id );
		if ( ! $post ) {
			return array(
				'content_type' => 'text',
				'body'         => '',
				'video_url'    => null,
			);
		}

		$video = $this->ld_video_url( $ld_post_id, (string) $post->post_type );

		return array(
			'content_type' => '' !== $video ? 'video' : 'text',
			'body'         => (string) $post->post_content,
			'video_url'    => '' !== $video ? $video : null,
		);
	}

	public function groups(): array {
		$posts = get_posts(
			array(
				'post_type'   => self::GROUP_CPT,
				'post_status' => 'any',
				'numberposts' => -1,
				'orderby'     => 'title',
				'order'       => 'ASC',
			)
		);

		$out = array();
		foreach ( $posts as $post ) {
			$courses = get_post_meta( (int) $post->ID, 'learndash_group_enrolled_courses', true );

			$out[] = array(
				'ld_id'        => (int) $post->ID,
				'name'         => (string) $post->post_title,
				'course_count' => is_array( $courses ) ? count( $courses ) : 0,
				'member_count' => $this->users_with_meta_key( 'learndash_group_users_' . (int) $post->ID ),
			);
		}

		return $out;
	}

	public function student_count( int $ld_course_id ): int {
		// LearnDash records per-course access as the user meta
		// `course_{id}_access_from`; counting that key is a faithful access count.
		return $this->users_with_meta_key( 'course_' . $ld_course_id . '_access_from' );
	}

	public function completion_count( int $ld_course_id ): int {
		$wpdb  = $this->wpdb;
		$table = $wpdb->prefix . 'learndash_user_activity';
		if ( ! $this->table_exists( $table ) ) {
			return 0;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off admin scan over a LearnDash table; table name interpolated after an existence check, values are bound.
		$count = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE course_id = %d AND activity_type = %s AND activity_status = %d',
				$table,
				$ld_course_id,
				'course',
				1
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return (int) $count;
	}

	public function total_student_count(): int {
		$wpdb = $this->wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off admin scan; distinct learners across all LearnDash courses.
		$count = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT user_id) FROM {$wpdb->usermeta} WHERE meta_key LIKE %s",
				'course\_%\_access\_from'
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return (int) $count;
	}

	public function enrolled_user_ids( int $ld_course_id ): array {
		// Mirrors student_count(): per-course access is the user meta
		// `course_{id}_access_from`.
		return $this->user_ids_with_meta_key( 'course_' . $ld_course_id . '_access_from' );
	}

	public function group_user_ids( int $ld_group_id ): array {
		return $this->user_ids_with_meta_key( 'learndash_group_users_' . $ld_group_id );
	}

	public function completed_step_ids( int $ld_course_id, int $user_id ): array {
		$wpdb  = $this->wpdb;
		$table = $wpdb->prefix . 'learndash_user_activity';
		if ( ! $this->table_exists( $table ) ) {
			return array();
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off admin scan over a LearnDash table; table name interpolated after an existence check, values are bound.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT post_id FROM %i WHERE course_id = %d AND user_id = %d AND activity_type IN ( 'lesson', 'topic' ) AND activity_status = %d",
				$table,
				$ld_course_id,
				$user_id,
				1
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_values( array_map( 'intval', is_array( $ids ) ? $ids : array() ) );
	}

	public function deferred_counts(): array {
		return array(
			'quizzes'      => $this->count_posts( 'sfwd-quiz' ),
			'certificates' => $this->count_posts( 'sfwd-certificates' ),
			'assignments'  => $this->count_posts( 'sfwd-assignment' ),
		);
	}

	/**
	 * Best-effort lesson/topic video URL from LearnDash's per-step settings meta
	 * (`_sfwd-lessons` / `_sfwd-topic` — a settings array). Empty when none;
	 * hardened against a real install at the deferred live-check.
	 *
	 * @param int    $ld_post_id The lesson/topic post ID.
	 * @param string $post_type  The LearnDash CPT of that post.
	 */
	private function ld_video_url( int $ld_post_id, string $post_type ): string {
		$meta_key = self::TOPIC_CPT === $post_type ? '_sfwd-topic' : '_sfwd-lessons';
		$settings = get_post_meta( $ld_post_id, $meta_key, true );
		if ( ! is_array( $settings ) ) {
			return '';
		}

		foreach ( array( 'sfwd-lessons_lesson_video_url', 'sfwd-topic_topic_video_url' ) as $key ) {
			if ( ! empty( $settings[ $key ] ) && is_string( $settings[ $key ] ) ) {
				return $settings[ $key ];
			}
		}

		return '';
	}

	/**
	 * Published-or-any child posts of a type filtered by association meta,
	 * ordered the way LearnDash orders builder steps (menu_order, then title).
	 *
	 * @param string            $post_type The LearnDash CPT.
	 * @param array<string,int> $meta      Association meta (key => integer value).
	 * @return list<\WP_Post>
	 */
	private function child_posts( string $post_type, array $meta ): array {
		$meta_query = array();
		foreach ( $meta as $key => $value ) {
			$meta_query[] = array(
				'key'   => $key,
				'value' => (int) $value,
				'type'  => 'NUMERIC',
			);
		}

		$posts = get_posts(
			array(
				'post_type'   => $post_type,
				'post_status' => 'any',
				'numberposts' => -1,
				'orderby'     => array(
					'menu_order' => 'ASC',
					'title'      => 'ASC',
				),
				'meta_query'  => $meta_query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one-off admin migration scan.
			)
		);

		return is_array( $posts ) ? $posts : array();
	}

	/**
	 * Count of users carrying a given user-meta key.
	 *
	 * @param string $meta_key The user-meta key.
	 */
	private function users_with_meta_key( string $meta_key ): int {
		$query = new \WP_User_Query(
			array(
				'meta_key'    => $meta_key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-off admin migration scan.
				'fields'      => 'ID',
				'number'      => 1,
				'count_total' => true,
			)
		);

		return (int) $query->get_total();
	}

	/**
	 * The WP user ids carrying a given user-meta key — the id-returning sibling of
	 * {@see users_with_meta_key()}.
	 *
	 * @param string $meta_key The user-meta key.
	 * @return list<int>
	 */
	private function user_ids_with_meta_key( string $meta_key ): array {
		$query = new \WP_User_Query(
			array(
				'meta_key'    => $meta_key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-off admin migration scan.
				'fields'      => 'ID',
				'number'      => -1,
				'count_total' => false,
			)
		);

		return array_values( array_map( 'intval', $query->get_results() ) );
	}

	/**
	 * Total posts of a type across all statuses.
	 *
	 * @param string $post_type The CPT slug.
	 */
	private function count_posts( string $post_type ): int {
		if ( ! post_type_exists( $post_type ) ) {
			return 0;
		}

		return (int) array_sum( (array) wp_count_posts( $post_type ) );
	}

	/**
	 * Does a database table physically exist? Guards the raw activity-table reads.
	 *
	 * @param string $table Fully-qualified table name.
	 */
	private function table_exists( string $table ): bool {
		$wpdb = $this->wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- existence probe before reading a LearnDash table.
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return $found === $table;
	}
}
