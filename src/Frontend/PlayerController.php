<?php
/**
 * Mounts the lesson player on the course front end.
 *
 * @package GatherGrove\Courses\Frontend
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Frontend;

use GatherGrove\Courses\PostTypes\CoursePostType;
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
	 * Playback rates offered in the speed menu.
	 *
	 * Filterable via {@see self::RATES_FILTER}. The set is deliberately short —
	 * a menu of fifteen rates is a worse control than a menu of six — and centred
	 * on 1 so the default is always in the middle of the list.
	 */
	private const DEFAULT_RATES = array( 0.75, 1.0, 1.25, 1.5, 1.75, 2.0 );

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
				'nonce'    => Nonce::for_output(),
				'i18n'     => array(
					'completed' => __( 'Completed', 'gather-grove-courses' ),
					'error'     => __( 'Could not save — please try again.', 'gather-grove-courses' ),
				),
			)
		);

		

		// Native media control strip. Enqueued unconditionally on course pages
		// rather than only when a lesson happens to hold direct-URL media: the
		// rendered lesson is chosen client-side by query var, the assets are
		// small, and a conditional enqueue would have to duplicate the renderer's
		// oembed-vs-direct decision to get it right. The script no-ops on a page
		// with nothing to mount.
		wp_enqueue_style(
			self::MEDIA_HANDLE,
			GATHER_GROVE_COURSES_URL . 'assets/css/frontend/media.css',
			array( self::HANDLE ),
			GATHER_GROVE_COURSES_VERSION
		);

		wp_enqueue_script(
			self::MEDIA_HANDLE,
			GATHER_GROVE_COURSES_URL . 'assets/js/media.js',
			array(),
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
			'rates' => self::playback_rates(),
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
	 * The playback rates the speed menu offers, after the filter.
	 *
	 * Sanitized rather than trusted: a filter returning a string, a zero, or a
	 * negative would reach `playbackRate` as-is and either throw or silently stop
	 * playback. Values are clamped to what browsers actually honor (0.25–4;
	 * outside that range Chrome and Safari mute or refuse), de-duplicated, and
	 * sorted, so the menu is always ascending regardless of what order a filter
	 * hands back. An empty result falls back to the default set — a speed menu
	 * with nothing in it is a broken control, not a configured one.
	 *
	 * @return list<float>
	 */
	private static function playback_rates(): array {
		/**
		 * The playback rates offered in the lesson player's speed menu.
		 *
		 * @param list<float> $rates Ascending rates; 1.0 is normal speed.
		 */
		$filtered = apply_filters( self::RATES_FILTER, self::DEFAULT_RATES );

		$rates = array();
		foreach ( (array) $filtered as $rate ) {
			if ( ! is_numeric( $rate ) ) {
				continue;
			}

			$rate = round( (float) $rate, 2 );
			if ( $rate >= 0.25 && $rate <= 4.0 ) {
				$rates[] = $rate;
			}
		}

		$rates = array_values( array_unique( $rates, SORT_REGULAR ) );
		sort( $rates );

		return array() !== $rates ? $rates : self::DEFAULT_RATES;
	}
}
