<?php
/**
 * Courses' answer to WordPress's Export / Erase Personal Data tools.
 *
 * @package GatherGrove\Courses\Privacy
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Privacy;

use GatherGrove\Courses\Enrollment\ApplicationApprovalListener;
use GatherGrove\Courses\Progress\StepCheckRepository;
use GatherGrove\Courses\Progress\WatchStateRepository;
use GatherGrove\Courses\Support\MemberContext;
use wpdb;

defined( 'ABSPATH' ) || exit;

/**
 * Privacy export + erase for one member (member lifecycle spec §3.4, phase
 * A6; audit ID-5). Until 1.49.0 Courses covered watch state only
 * (`WatchStatePersonalData`, folded in here).
 *
 * ## Who
 *
 * Core's one "Gather Grove" exporter / eraser (`Identity\MemberPrivacy`,
 * core 0.88.0, conventions §10.9) resolves the request to `$who`. Every
 * Courses table is keyed on a Member, so only `$who['user_id']` is used, and
 * it goes through {@see MemberContext::member_id_for_user()} like every other
 * member-scoped read. 🚨 An address in `$who['emails']` never reaches an
 * account here: Courses keys nothing on an address.
 *
 * Until the vendored core carries `MemberPrivacy`, this registers its own
 * WordPress exporter and eraser, and steps aside the moment core's
 * `gather-grove` one is registered, so a request is never answered twice.
 *
 * ## Erase: anonymize the books, delete the rest (spec §9 Q2)
 *
 * | Kept, anonymized (`items_retained`) | Deleted |
 * |---|---|
 * | an enrollment that came with a purchase (`product_id`, or a Booking package grant): member detached, `active` → `cancelled` | every other enrollment |
 * | an all-access library grant (always a purchase): member detached, `active` → `revoked` | lesson progress, watch state, reflections |
 * | | the approved-application pointer (user meta) |
 *
 * "Member detached" moves `member_id` to {@see self::ERASED_FLOOR} + the
 * row's own id: the `(member_id, course_id)` unique keys rule out a shared 0,
 * and no account id ever reaches that range. Nothing resolves it to a person.
 *
 * One pass, idempotent (a second run finds nothing), never throws. Export
 * pages its rows {@see self::PER_PAGE} at a time.
 */
final class PersonalData {

	/** Core's export filter (`MemberPrivacy::FILTER_EXPORT`, core 0.88.0). */
	public const FILTER_EXPORT = 'gather_grove/member/export';

	/** Core's erase filter (`MemberPrivacy::FILTER_ERASE`, core 0.88.0). */
	public const FILTER_ERASE = 'gather_grove/member/erase';

	/** The key core registers its exporter / eraser under. */
	public const CORE_KEY = 'gather-grove';

	/** This plugin's own exporter / eraser key, used only without core's. */
	public const KEY = 'gather-grove-courses';

	/** Export items per page. */
	public const PER_PAGE = 100;

	/**
	 * Erased rows' `member_id` is this + the row id. Far above any account
	 * id, inside BIGINT UNSIGNED, a PHP int and a SQLite INTEGER.
	 */
	public const ERASED_FLOOR = 9000000000000000000;

	private const CORE_CLASS = '\\GatherGrove\\Core\\Identity\\MemberPrivacy';

	public function __construct(
		private readonly wpdb $wpdb,
		private readonly MemberContext $member_context,
		private readonly WatchStateRepository $watch_state,
		private readonly StepCheckRepository $step_checks
	) {}

	public function register_hooks(): void {
		add_filter( self::FILTER_EXPORT, array( $this, 'export' ), 10, 3 );
		add_filter( self::FILTER_ERASE, array( $this, 'erase' ), 10, 3 );

		// The fallback: after core's (priority 10), so it can see it.
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporter' ), 20 );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ), 20 );
	}

	/**
	 * @param mixed $exporters Registered exporters.
	 * @return array<string, mixed>
	 */
	public function register_exporter( $exporters ): array {
		$exporters = is_array( $exporters ) ? $exporters : array();
		if ( ! isset( $exporters[ self::CORE_KEY ] ) ) {
			$exporters[ self::KEY ] = array(
				'exporter_friendly_name' => __( 'Gather Grove Courses', 'gather-grove-courses' ),
				'callback'               => array( $this, 'export_for_email' ),
			);
		}

		return $exporters;
	}

	/**
	 * @param mixed $erasers Registered erasers.
	 * @return array<string, mixed>
	 */
	public function register_eraser( $erasers ): array {
		$erasers = is_array( $erasers ) ? $erasers : array();
		if ( ! isset( $erasers[ self::CORE_KEY ] ) ) {
			$erasers[ self::KEY ] = array(
				'eraser_friendly_name' => __( 'Gather Grove Courses', 'gather-grove-courses' ),
				'callback'             => array( $this, 'erase_for_email' ),
			);
		}

		return $erasers;
	}

	/**
	 * WordPress exporter callback (fallback only).
	 *
	 * @param mixed $email The requested address.
	 * @param mixed $page  1-based page.
	 * @return array{data: list<array<string, mixed>>, done: bool}
	 */
	public function export_for_email( $email, $page = 1 ): array {
		$result = $this->export(
			array(
				'data' => array(),
				'done' => true,
			),
			self::who_for_email( (string) $email ),
			(int) $page
		);

		return array(
			'data' => array_values( (array) $result['data'] ),
			'done' => false !== $result['done'],
		);
	}

	/**
	 * WordPress eraser callback (fallback only).
	 *
	 * @param mixed $email The requested address.
	 * @param mixed $page  1-based page.
	 * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
	 */
	public function erase_for_email( $email, $page = 1 ): array {
		$result = $this->erase(
			array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			),
			self::who_for_email( (string) $email ),
			array(
				'page'   => max( 1, (int) $page ),
				'source' => 'wp_privacy',
			)
		);

		return array(
			'items_removed'  => ! empty( $result['items_removed'] ),
			'items_retained' => ! empty( $result['items_retained'] ),
			'messages'       => array_values( array_map( 'strval', (array) ( $result['messages'] ?? array() ) ) ),
			'done'           => false !== ( $result['done'] ?? true ),
		);
	}

	/**
	 * The fallback's `$who`, shaped like core's: the account whose CURRENT
	 * email this is, and the address itself.
	 *
	 * @return array{user_id: int, emails: list<string>, email: string}
	 */
	public static function who_for_email( string $email ): array {
		$email = strtolower( trim( $email ) );
		$user  = '' !== $email ? get_user_by( 'email', $email ) : false;

		return array(
			'user_id' => $user ? (int) $user->ID : 0,
			'emails'  => '' !== $email ? array( $email ) : array(),
			'email'   => $email,
		);
	}

	/**
	 * `gather_grove/member/export`: append this page of the member's rows,
	 * `PER_PAGE` items cut across the sources in a fixed order.
	 *
	 * @param mixed                $result `data`, `done`.
	 * @param array<string, mixed> $who    `user_id`, `emails`.
	 * @param int                  $page   1-based page.
	 * @return array<string, mixed>
	 */
	public function export( $result, $who, $page = 1 ): array {
		$result         = is_array( $result ) ? $result : array();
		$result['data'] = is_array( $result['data'] ?? null ) ? $result['data'] : array();
		$result['done'] = false !== ( $result['done'] ?? true );

		try {
			$member_id = $this->member_id( $who );
			if ( $member_id <= 0 ) {
				return $result;
			}

			$page  = max( 1, (int) $page );
			$skip  = ( $page - 1 ) * self::PER_PAGE;
			$want  = self::PER_PAGE;
			$total = 0;

			foreach ( $this->sources( $member_id, self::user_id( $who ) ) as $source ) {
				$count  = (int) $source['count']();
				$total += $count;

				if ( $skip >= $count ) {
					$skip -= $count;
					continue;
				}
				if ( $want > 0 ) {
					$rows = (array) $source['rows']( min( $want, $count - $skip ), $skip );
					foreach ( $rows as $row ) {
						$result['data'][] = $source['item']( (array) $row );
					}
					$want -= count( $rows );
				}
				$skip = 0;
			}

			if ( $total > $page * self::PER_PAGE ) {
				$result['done'] = false;
			}
		} catch ( \Throwable $e ) {
			unset( $e ); // A privacy export never fails the whole request.
		}

		return $result;
	}

	/**
	 * `gather_grove/member/erase`.
	 *
	 * @param mixed                $result  `items_removed`, `items_retained`, `messages`, `done`.
	 * @param array<string, mixed> $who     `user_id`, `emails`.
	 * @param array<string, mixed> $context `page`, `source`.
	 * @return array<string, mixed>
	 */
	public function erase( $result, $who, $context = array() ): array {
		unset( $context ); // One pass; nothing pages.
		$result = is_array( $result ) ? $result : array();

		$removed  = 0;
		$retained = 0;
		$messages = array();

		try {
			$member_id = $this->member_id( $who );
			$user_id   = self::user_id( $who );

			if ( $member_id > 0 ) {
				$wpdb        = $this->wpdb;
				$enrollments = $wpdb->prefix . 'gg_courses_enrollments';
				$grants      = $wpdb->prefix . 'gg_courses_enrollment_grants';
				$library     = $wpdb->prefix . 'gg_courses_library_grants';
				$progress    = $wpdb->prefix . 'gg_courses_progress';
				$reflections = $wpdb->prefix . 'gg_courses_reflections';
				$floor       = self::ERASED_FLOOR;

				// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Table names from the prefix; values parameterized.
				$paid         = (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET member_id = %d + id, status = CASE WHEN status = 'active' THEN 'cancelled' ELSE status END WHERE member_id = %d AND ( COALESCE(product_id, 0) > 0 OR id IN ( SELECT enrollment_id FROM %i ) )", $enrollments, $floor, $member_id, $grants ) );
				$removed     += (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE member_id = %d', $enrollments, $member_id ) );
				$library_kept = (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET member_id = %d + id, status = CASE WHEN status = 'active' THEN 'revoked' ELSE status END WHERE member_id = %d", $library, $floor, $member_id ) );
				$removed     += (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE member_id = %d', $progress, $member_id ) );
				$removed     += (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE member_id = %d', $reflections, $member_id ) );
				// phpcs:enable WordPress.DB.DirectDatabaseQuery

				$removed += $this->watch_state->delete_for_member( $member_id );
				$removed += $this->step_checks->delete_for_member( $member_id );

				if ( $paid + $library_kept > 0 ) {
					$retained  += $paid + $library_kept;
					$messages[] = __( 'Course enrollments that came with a purchase were kept for the studio’s records, without the person’s name. Their access has ended.', 'gather-grove-courses' );
				}

			}

			if ( $user_id > 0 ) {
				foreach ( array_keys( $this->application_entries( $user_id ) ) as $key ) {
					if ( delete_user_meta( $user_id, $key ) ) {
						++$removed;
					}
				}
				if ( '' !== (string) get_user_meta( $user_id, 'gg_courses_authoring_format', true ) && delete_user_meta( $user_id, 'gg_courses_authoring_format' ) ) {
					++$removed;
				}
			}
		} catch ( \Throwable $e ) {
			$messages[] = __( 'Courses could not finish erasing this person’s data. Try again, or contact support.', 'gather-grove-courses' );
		}

		return self::merge_erase( $result, $removed, $retained, $messages );
	}

	/**
	 * `MemberPrivacy::merge_erase()` when the loaded core has it; the same
	 * few lines inline when it does not.
	 *
	 * @param array<string, mixed> $result   The result so far.
	 * @param int                  $removed  Items removed.
	 * @param int                  $retained Items kept, anonymized.
	 * @param list<string>         $messages Plain-text notes.
	 * @return array<string, mixed>
	 */
	private static function merge_erase( array $result, int $removed, int $retained, array $messages ): array {
		if ( class_exists( self::CORE_CLASS ) && method_exists( self::CORE_CLASS, 'merge_erase' ) ) {
			return ( self::CORE_CLASS )::merge_erase( $result, $removed, $retained, $messages, true );
		}

		$result['items_removed']  = ! empty( $result['items_removed'] ) || $removed > 0;
		$result['items_retained'] = ! empty( $result['items_retained'] ) || $retained > 0;
		$result['messages']       = array_merge( (array) ( $result['messages'] ?? array() ), $messages );
		$result['done']           = false !== ( $result['done'] ?? true );

		return $result;
	}

	/**
	 * @param mixed $who The request's person.
	 */
	private static function user_id( $who ): int {
		return is_array( $who ) ? max( 0, (int) ( $who['user_id'] ?? 0 ) ) : 0;
	}

	/**
	 * @param mixed $who The request's person.
	 */
	private function member_id( $who ): int {
		$user_id = self::user_id( $who );

		return $user_id > 0 ? $this->member_context->member_id_for_user( $user_id ) : 0;
	}

	private function table_exists( string $table ): bool {
		$wpdb = $this->wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Introspection.
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/**
	 * Approved applications waiting for their enrollment: `meta key => entry`.
	 *
	 * @return array<string, string>
	 */
	private function application_entries( int $user_id ): array {
		$out = array();
		foreach ( (array) get_user_meta( $user_id ) as $key => $values ) {
			if ( str_starts_with( (string) $key, ApplicationApprovalListener::ENTRY_META_PREFIX ) ) {
				$out[ (string) $key ] = (string) ( is_array( $values ) ? ( $values[0] ?? '' ) : $values );
			}
		}

		return $out;
	}

	// Export.

	/**
	 * @return list<array{count: callable, rows: callable, item: callable}>
	 */
	private function sources( int $member_id, int $user_id ): array {
		$sources = array(
			$this->enrollments_source( $member_id ),
			$this->progress_source( $member_id ),
			$this->watch_source( $member_id ),
			$this->steps_source( $member_id ),
			$this->reflections_source( $member_id ),
			$this->library_source( $member_id ),
		);
		if ( $user_id > 0 ) {
			$sources[] = $this->applications_source( $user_id );
		}

		return array_values( array_filter( $sources ) );
	}

	/**
	 * @param callable $count `fn(): int`.
	 * @param callable $rows  `fn( int $limit, int $offset ): array`.
	 * @param callable $item  `fn( array $row ): array`.
	 * @return array{count: callable, rows: callable, item: callable}
	 */
	private static function source( callable $count, callable $rows, callable $item ): array {
		return array(
			'count' => $count,
			'rows'  => $rows,
			'item'  => $item,
		);
	}

	/**
	 * @param string                     $group_id    Group key.
	 * @param string                     $group_label Group label.
	 * @param string                     $item_id     Unique item id.
	 * @param array<string, string|null> $pairs       Label => value; empty values are skipped.
	 * @return array<string, mixed>
	 */
	private static function item( string $group_id, string $group_label, string $item_id, array $pairs ): array {
		$data = array();
		foreach ( $pairs as $name => $value ) {
			$value = (string) $value;
			if ( '' !== trim( $value ) ) {
				$data[] = array(
					'name'  => (string) $name,
					'value' => $value,
				);
			}
		}

		return array(
			'group_id'    => $group_id,
			'group_label' => $group_label,
			'item_id'     => $item_id,
			'data'        => $data,
		);
	}

	private static function course_title( int $course_id ): string {
		$title = $course_id > 0 ? get_the_title( $course_id ) : '';

		return '' !== $title ? $title : '#' . $course_id;
	}

	/** @return array{count: callable, rows: callable, item: callable} */
	private function enrollments_source( int $member_id ): array {
		$wpdb        = $this->wpdb;
		$enrollments = $wpdb->prefix . 'gg_courses_enrollments';
		$cohorts     = $wpdb->prefix . 'gg_courses_cohorts';
		$label       = __( 'Course enrollments', 'gather-grove-courses' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Table names from the prefix; values parameterized.
		return self::source(
			static fn (): int => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE member_id = %d', $enrollments, $member_id ) ),
			static fn ( int $limit, int $offset ): array => (array) $wpdb->get_results( $wpdb->prepare( 'SELECT e.id, e.course_id, e.status, e.enrollment_source, e.created_at, c.name AS cohort_name FROM %i e LEFT JOIN %i c ON c.id = e.cohort_id WHERE e.member_id = %d ORDER BY e.id LIMIT %d OFFSET %d', $enrollments, $cohorts, $member_id, $limit, $offset ), ARRAY_A ),
			static function ( array $row ) use ( $label ): array {
				$pairs = array(
					__( 'Course', 'gather-grove-courses' ) => self::course_title( (int) $row['course_id'] ),
					__( 'Status', 'gather-grove-courses' ) => $row['status'] ?? '',
					__( 'How you enrolled', 'gather-grove-courses' ) => $row['enrollment_source'] ?? '',
					__( 'Enrolled (UTC)', 'gather-grove-courses' ) => $row['created_at'] ?? '',
				);

				return self::item( 'gg-courses-enrollments', $label, 'gg-courses-enrollment-' . (int) $row['id'], $pairs );
			}
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
	}

	/** @return array{count: callable, rows: callable, item: callable} */
	private function progress_source( int $member_id ): array {
		$wpdb     = $this->wpdb;
		$progress = $wpdb->prefix . 'gg_courses_progress';
		$lessons  = $wpdb->prefix . 'gg_courses_lessons';
		$label    = __( 'Lesson progress', 'gather-grove-courses' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Table names from the prefix; values parameterized.
		return self::source(
			static fn (): int => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE member_id = %d', $progress, $member_id ) ),
			static fn ( int $limit, int $offset ): array => (array) $wpdb->get_results( $wpdb->prepare( 'SELECT p.id, p.course_id, p.lesson_id, p.state, p.completion_source, p.completed_at, l.title AS lesson_title FROM %i p LEFT JOIN %i l ON l.id = p.lesson_id WHERE p.member_id = %d ORDER BY p.id LIMIT %d OFFSET %d', $progress, $lessons, $member_id, $limit, $offset ), ARRAY_A ),
			static fn ( array $row ): array => self::item(
				'gg-courses-progress',
				$label,
				'gg-courses-progress-' . (int) $row['id'],
				array(
					__( 'Course', 'gather-grove-courses' ) => self::course_title( (int) $row['course_id'] ),
					__( 'Lesson', 'gather-grove-courses' ) => (string) ( $row['lesson_title'] ?? '' ) !== '' ? (string) $row['lesson_title'] : '#' . (int) $row['lesson_id'],
					__( 'State', 'gather-grove-courses' )  => $row['state'] ?? '',
					__( 'Completed by', 'gather-grove-courses' ) => $row['completion_source'] ?? '',
					__( 'Completed (UTC)', 'gather-grove-courses' ) => $row['completed_at'] ?? '',
				)
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Watch state (D13): one row per media block played. Group id and item
	 * ids are the ones `WatchStatePersonalData` used before 1.49.0.
	 *
	 * @return array{count: callable, rows: callable, item: callable}
	 */
	private function watch_source( int $member_id ): array {
		$wpdb  = $this->wpdb;
		$watch = $wpdb->prefix . 'gg_courses_watch_state';
		$label = __( 'Course watch progress', 'gather-grove-courses' );
		$yes   = __( 'Yes', 'gather-grove-courses' );
		$no    = __( 'No', 'gather-grove-courses' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Table name from the prefix; values parameterized.
		return self::source(
			static fn (): int => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE member_id = %d', $watch, $member_id ) ),
			static fn ( int $limit, int $offset ): array => (array) $wpdb->get_results( $wpdb->prepare( 'SELECT lesson_id, block_id, satisfied, position_seconds, updated_at FROM %i WHERE member_id = %d ORDER BY lesson_id ASC, block_id ASC LIMIT %d OFFSET %d', $watch, $member_id, $limit, $offset ), ARRAY_A ),
			static fn ( array $row ): array => self::item(
				'gg-courses-watch-state',
				$label,
				'gg-courses-watch-' . (int) $row['lesson_id'] . '-' . (string) $row['block_id'],
				array(
					__( 'Lesson ID', 'gather-grove-courses' )               => (string) (int) $row['lesson_id'],
					__( 'Media block', 'gather-grove-courses' )             => (string) $row['block_id'],
					__( 'Watched enough to complete', 'gather-grove-courses' ) => 1 === (int) $row['satisfied'] ? $yes : $no,
					__( 'Last position (seconds)', 'gather-grove-courses' ) => (string) (int) $row['position_seconds'],
					__( 'Last updated (UTC)', 'gather-grove-courses' )      => (string) $row['updated_at'],
				)
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Step check-offs: one row per video the member ticked inside a lesson.
	 *
	 * @return array{count: callable, rows: callable, item: callable}
	 */
	private function steps_source( int $member_id ): array {
		$wpdb    = $this->wpdb;
		$steps   = $wpdb->prefix . 'gg_courses_step_checks';
		$lessons = $wpdb->prefix . 'gg_courses_lessons';
		$label   = __( 'Videos ticked off in lessons', 'gather-grove-courses' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Table names from the prefix; values parameterized.
		return self::source(
			static fn (): int => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE member_id = %d', $steps, $member_id ) ),
			static fn ( int $limit, int $offset ): array => (array) $wpdb->get_results( $wpdb->prepare( 'SELECT s.id, s.course_id, s.lesson_id, s.block_id, s.checked_at, l.title AS lesson_title FROM %i s LEFT JOIN %i l ON l.id = s.lesson_id WHERE s.member_id = %d ORDER BY s.id LIMIT %d OFFSET %d', $steps, $lessons, $member_id, $limit, $offset ), ARRAY_A ),
			static fn ( array $row ): array => self::item(
				'gg-courses-step-checks',
				$label,
				'gg-courses-step-' . (int) $row['id'],
				array(
					__( 'Course', 'gather-grove-courses' ) => self::course_title( (int) $row['course_id'] ),
					__( 'Lesson', 'gather-grove-courses' ) => (string) ( $row['lesson_title'] ?? '' ) !== '' ? (string) $row['lesson_title'] : '#' . (int) $row['lesson_id'],
					__( 'Media block', 'gather-grove-courses' ) => (string) $row['block_id'],
					__( 'Ticked (UTC)', 'gather-grove-courses' ) => (string) $row['checked_at'],
				)
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
	}

	/** @return array{count: callable, rows: callable, item: callable} */
	private function reflections_source( int $member_id ): array {
		$wpdb        = $this->wpdb;
		$reflections = $wpdb->prefix . 'gg_courses_reflections';
		$lessons     = $wpdb->prefix . 'gg_courses_lessons';
		$label       = __( 'Lesson reflections', 'gather-grove-courses' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Table names from the prefix; values parameterized.
		return self::source(
			static fn (): int => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE member_id = %d', $reflections, $member_id ) ),
			static fn ( int $limit, int $offset ): array => (array) $wpdb->get_results( $wpdb->prepare( 'SELECT r.id, r.course_id, r.lesson_id, r.content, r.created_at, r.updated_at, l.title AS lesson_title FROM %i r LEFT JOIN %i l ON l.id = r.lesson_id WHERE r.member_id = %d ORDER BY r.id LIMIT %d OFFSET %d', $reflections, $lessons, $member_id, $limit, $offset ), ARRAY_A ),
			static fn ( array $row ): array => self::item(
				'gg-courses-notes',
				$label,
				'gg-courses-note-' . (int) $row['id'],
				array(
					__( 'Course', 'gather-grove-courses' ) => self::course_title( (int) $row['course_id'] ),
					__( 'Lesson', 'gather-grove-courses' ) => (string) ( $row['lesson_title'] ?? '' ) !== '' ? (string) $row['lesson_title'] : '#' . (int) $row['lesson_id'],
					__( 'Reflection', 'gather-grove-courses' ) => $row['content'] ?? '',
					__( 'Written (UTC)', 'gather-grove-courses' ) => $row['created_at'] ?? '',
					__( 'Last updated (UTC)', 'gather-grove-courses' ) => $row['updated_at'] ?? '',
				)
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
	}

	/** @return array{count: callable, rows: callable, item: callable} */
	private function library_source( int $member_id ): array {
		$wpdb    = $this->wpdb;
		$library = $wpdb->prefix . 'gg_courses_library_grants';
		$label   = __( 'Course library access', 'gather-grove-courses' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Table name from the prefix; values parameterized.
		return self::source(
			static fn (): int => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE member_id = %d', $library, $member_id ) ),
			static fn ( int $limit, int $offset ): array => (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, product_id, status, created_at FROM %i WHERE member_id = %d ORDER BY id LIMIT %d OFFSET %d', $library, $member_id, $limit, $offset ), ARRAY_A ),
			static fn ( array $row ): array => self::item(
				'gg-courses-library',
				$label,
				'gg-courses-library-' . (int) $row['id'],
				array(
					__( 'Product', 'gather-grove-courses' ) => '#' . (int) $row['product_id'],
					__( 'Status', 'gather-grove-courses' ) => $row['status'] ?? '',
					__( 'Granted (UTC)', 'gather-grove-courses' ) => $row['created_at'] ?? '',
				)
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
	}

	/** @return array{count: callable, rows: callable, item: callable} */
	private function applications_source( int $user_id ): array {
		$entries = $this->application_entries( $user_id );
		$label   = __( 'Course applications', 'gather-grove-courses' );
		$list    = array();
		foreach ( $entries as $key => $entry ) {
			$list[] = array(
				'course_id' => (int) substr( $key, strlen( ApplicationApprovalListener::ENTRY_META_PREFIX ) ),
				'entry'     => $entry,
			);
		}

		return self::source(
			static fn (): int => count( $list ),
			static fn ( int $limit, int $offset ): array => array_slice( $list, $offset, $limit ),
			static fn ( array $row ): array => self::item(
				'gg-courses-applications',
				$label,
				'gg-courses-application-' . (int) $row['course_id'],
				array(
					__( 'Course', 'gather-grove-courses' ) => self::course_title( (int) $row['course_id'] ),
					__( 'Approved application', 'gather-grove-courses' ) => (string) $row['entry'],
				)
			)
		);
	}

}
