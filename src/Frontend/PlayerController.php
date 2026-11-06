<?php
/**
 * Mounts the lesson player on the course front end.
 *
 * @package GatherGrove\Courses\Frontend
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Frontend;

use GatherGrove\Core\Player\Assets as CorePlayerAssets;

use GatherGrove\Courses\PostTypes\CoursePostType;
use GatherGrove\Courses\Support\Wording;
use GatherGrove\Core\REST\Nonce;

/**
 * Front-end integration for {@see PlayerView}: registers the lesson query var,
 * injects the player into a single `gg_course` page via `the_content`, and
 * enqueues the player's CSS/JS only on those pages.
 *
 * **Why `the_content` rather than a template takeover:** rendering inside the
 * course's own content keeps the studio's theme / Elementor header, footer, and
 * page chrome intact — the player is a content region, not a full-page route.
 * The course's post_content (description) is passed through to the locked view
 * for non-enrolled visitors and replaced by the player for enrolled members.
 *
 * Access enforcement is delegated to {@see PlayerView} → AccessPolicy, satisfying
 * the page-renderer half of the defense-in-depth requirement (courses-spec §9);
 * the REST layer enforces the other half.
 */
final class PlayerController {

	/**
	 * Script/style handle + REST config object name exposed to the player JS.
	 */
	private const HANDLE = 'gather-grove-courses-player';


	/**
	 * Handle for the native media control strip. Rides beside the player on
	 * course pages, with no script dependencies — it talks to no REST route and
	 * needs no nonce, because everything it does happens inside the page.
	 */
	private const MEDIA_HANDLE      = 'gather-grove-courses-media';
	private const DISCUSSION_HANDLE = 'gather-grove-courses-discussion';


	/**
	 * Filter: the playback rates the speed menu offers.
	 *
	 * ( list<float> $rates )
	 */
	public const RATES_FILTER = 'gather_grove/courses/playback_rates';

	public function __construct(
		private readonly PlayerView $view,
		private readonly FrontendAssets $assets,
		private readonly CourseTypography $typography
	) {}

	public function register_hooks(): void {
		add_filter( 'query_vars', array( $this, 'register_query_var' ) );
		add_filter( 'the_content', array( $this, 'render_into_content' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_filter( CorePlayerAssets::RATES_FILTER, array( self::class, 'bridge_rates_filter' ) );
	}

	/**
	 * Make `?gather_grove_courses_lesson=<uuid>` a recognized public query var so the selected
	 * lesson survives WordPress's query parsing.
	 *
	 * @param list<string> $vars
	 * @return list<string>
	 */
	public function register_query_var( array $vars ): array {
		$vars[] = PlayerView::LESSON_QUERY_VAR;
		$vars[] = PlayerView::VIEW_QUERY_VAR;
		return $vars;
	}

	/**
	 * Replace a single course's content with the player. Guarded to the main
	 * query, in the loop, on a singular `gg_course` — so it never fires inside
	 * widgets, excerpts, REST, or other post types.
	 */
	public function render_into_content( string $content ): string {
		if ( ! is_singular( CoursePostType::POST_TYPE ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}

		$course_id = get_the_ID();
		if ( ! is_int( $course_id ) && ! ctype_digit( (string) $course_id ) ) {
			return $content;
		}

		return $this->view->render( (int) $course_id, $content );
	}

	/**
	 * Enqueue the player assets on single course pages only. The script carries a
	 * REST root + nonce so the mark-complete button can call the progress route
	 * as the cookie-authenticated current user.
	 */
	public function enqueue_assets(): void {
		if ( ! is_singular( CoursePostType::POST_TYPE ) ) {
			return;
		}

		// Token + studio-brand cascade (shared helper; idempotent).
		$tokens_handle = $this->assets->ensure_tokens();

		// The course's chosen Google Fonts, if any (1.23.0) — bundled with the
		// plugin and served from this site, never from a font CDN. Elementor
		// globals and system stacks load nothing; the kit ships its own faces.
		$course_id = get_queried_object_id();
		if ( $course_id > 0 ) {
			$fonts = $this->typography->resolve_for_course( $course_id );
			foreach ( CourseTypography::font_stylesheets( CourseTypography::google_families( array( $fonts['heading'], $fonts['body'] ) ) ) as $font_handle => $path ) {
				wp_enqueue_style( $font_handle, GATHER_GROVE_COURSES_URL . $path, array(), GATHER_GROVE_COURSES_VERSION );
			}
		}

		wp_enqueue_style(
			self::HANDLE,
			GATHER_GROVE_COURSES_URL . 'assets/css/frontend/player.css',
			array( $tokens_handle ),
			GATHER_GROVE_COURSES_VERSION
		);

		wp_enqueue_script(
			self::HANDLE,
			GATHER_GROVE_COURSES_URL . 'assets/js/player.js',
			array( Nonce::HANDLE ),
			GATHER_GROVE_COURSES_VERSION,
			true
		);

		wp_localize_script(
			self::HANDLE,
			'gatherGroveCoursesPlayer',
			array(
				'restUrl'  => esc_url_raw( rest_url( 'gather-grove/courses/v1/progress/complete' ) ),
				// Where media.js saves the member's watch state (D13) — satisfied
				// gates and resume positions, so both follow their account.
				'watchUrl' => esc_url_raw( rest_url( 'gather-grove/courses/v1/watch-state' ) ),
				// Where a video's Done toggle saves (step check-offs).
				'stepsUrl' => esc_url_raw( rest_url( 'gather-grove/courses/v1/steps' ) ),
				'nonce'    => Nonce::for_output(),
				'i18n'     => array(
					'completed'      => __( 'Completed', 'gather-grove-courses' ),
					'error'          => __( 'Could not save — please try again.', 'gather-grove-courses' ),
					'markDone'       => __( 'Mark done', 'gather-grove-courses' ),
					'done'           => __( 'Done', 'gather-grove-courses' ),
					// The finished bar player.js paints after a click — the
					// same strings PlayerView::render_finished_bar() prints.
					/* translators: %s: the studio's word for a lesson, title case. */
					'lessonComplete' => sprintf( __( '%s complete', 'gather-grove-courses' ), Wording::singular( 'lesson' ) ),
					/* translators: %s: the next lesson's title. */
					'upNext'         => __( 'Up next: %s', 'gather-grove-courses' ),
					/* translators: %s: the studio's word for a lesson, lowercase. */
					'nextLesson'     => sprintf( __( 'Next %s', 'gather-grove-courses' ), Wording::lower( 'lesson' ) ),
				),
			)
		);

		

		// Native media control strip. Enqueued unconditionally on course pages
		// rather than only when a lesson happens to hold direct-URL media: the
		// rendered lesson is chosen client-side by query var, the assets are
		// small, and a conditional enqueue would have to duplicate the renderer's
		// oembed-vs-direct decision to get it right. The script no-ops on a page
		// with nothing to mount.
		//
		// The player itself is core's since 0.74.0 (`gg-player`); this handle
		// keeps its name as an alias that depends on it, so a theme or page
		// that enqueued it still gets exactly one copy. The script is the
		// lesson layer: resume position, account sync, watch gate.
		CorePlayerAssets::register();
		// Registered with no file of its own (an alias): wp_enqueue_style()
		// only registers a handle when it is given a source.
		if ( ! wp_style_is( self::MEDIA_HANDLE, 'registered' ) ) {
			wp_register_style( self::MEDIA_HANDLE, false, array( CorePlayerAssets::HANDLE, self::HANDLE ), GATHER_GROVE_COURSES_VERSION );
		}
		wp_enqueue_style( self::MEDIA_HANDLE );

		wp_enqueue_script(
			self::MEDIA_HANDLE,
			GATHER_GROVE_COURSES_URL . 'assets/js/media.js',
			array( CorePlayerAssets::HANDLE ),
			GATHER_GROVE_COURSES_VERSION,
			true
		);

		wp_localize_script( self::MEDIA_HANDLE, 'gatherGroveCoursesMedia', self::media_config() );

		// Reflections & discussion block (1.24.0). Unconditional on course
		// pages for the same reason as media: whether the rendered lesson
		// shows the block is decided per course at render, the assets are
		// small, and the script no-ops with nothing to bind.
		wp_enqueue_style(
			self::DISCUSSION_HANDLE,
			GATHER_GROVE_COURSES_URL . 'assets/css/frontend/discussion.css',
			array( self::HANDLE ),
			GATHER_GROVE_COURSES_VERSION
		);

		wp_enqueue_script(
			self::DISCUSSION_HANDLE,
			GATHER_GROVE_COURSES_URL . 'assets/js/discussion.js',
			array( Nonce::HANDLE ),
			GATHER_GROVE_COURSES_VERSION,
			true
		);

		wp_localize_script(
			self::DISCUSSION_HANDLE,
			'gatherGroveCoursesDiscussion',
			array(
				'restUrl' => esc_url_raw( rest_url( 'gather-grove/courses/v1/reflections' ) ),
				'nonce'   => Nonce::for_output(),
				'i18n'    => array(
					'saved'       => __( 'Saved privately.', 'gather-grove-courses' ),
					'shared'      => __( 'Shared with the group.', 'gather-grove-courses' ),
					'shareFailed' => __( 'Saved privately — sharing is not available right now.', 'gather-grove-courses' ),
					'empty'       => __( 'Write something first.', 'gather-grove-courses' ),
					'error'       => __( 'Could not save — please try again.', 'gather-grove-courses' ),
					'replyError'  => __( 'Could not reply — please try again.', 'gather-grove-courses' ),
				),
			)
		);
	}

	/**
	 * The `gatherGroveCoursesMedia` config object `media.js` reads.
	 *
	 * Public and static because the Elementor media widgets localize the same
	 * script on pages that are not a lesson, and the config must be identical in
	 * both places — a widget whose speed menu offered a different set of rates
	 * than the lesson player's would be a bug nobody would think to look for here.
	 * One builder, two callers.
	 *
	 * @return array{rates: list<float>, i18n: array<string, string>}
	 */
	public static function media_config(): array {
		return array(
			'rates' => CorePlayerAssets::rates(),
			'i18n'  => array(
				'play'           => __( 'Play', 'gather-grove-courses' ),
				'pause'          => __( 'Pause', 'gather-grove-courses' ),
				'seek'           => __( 'Seek', 'gather-grove-courses' ),
				'mute'           => __( 'Mute', 'gather-grove-courses' ),
				'unmute'         => __( 'Unmute', 'gather-grove-courses' ),
				'volume'         => __( 'Volume', 'gather-grove-courses' ),
				'speed'          => __( 'Playback speed', 'gather-grove-courses' ),
				'fullscreen'     => __( 'Full screen', 'gather-grove-courses' ),
				'exitFullscreen' => __( 'Exit full screen', 'gather-grove-courses' ),
			),
		);
	}

	/**
	 * Courses' own rates filter keeps working now that the speed menu is
	 * core's: it feeds `gather_grove/player/rates`, where core sanitizes the
	 * result (numeric, 0.25–4, unique, ascending, never empty).
	 *
	 * @param mixed $rates
	 * @return mixed
	 */
	public static function bridge_rates_filter( $rates ) {
		/**
		 * The playback rates offered in the player's speed menu.
		 *
		 * @param list<float> $rates Ascending rates; 1.0 is normal speed.
		 */
		return apply_filters( self::RATES_FILTER, $rates );
	}
}
