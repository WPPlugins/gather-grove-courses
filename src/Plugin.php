<?php
/**
 * Plugin bootstrap class.
 *
 * The one sanctioned singleton in the plugin — every other class is
 * container-managed. Implements a minimal PSR-11-shaped container (get/has/set)
 * without depending on the psr/container package (kept zero-runtime-dep).
 *
 * @package GatherGrove\Courses
 */

declare(strict_types=1);

namespace GatherGrove\Courses;

use GatherGrove\Courses\Support\Migrations;
use GatherGrove\Courses\Support\PrefixMigration;
use RuntimeException;

/**
 * Bootstrap + service container.
 *
 * Usage:
 *   Plugin::instance()->boot();              // from gather-grove-courses.php
 *   Plugin::instance()->get( 'support.logger' );
 *
 * Services register themselves into the container via `set()` during boot.
 * Hooks never register in constructors — services expose a `register_hooks()`
 * (or `init()`) method that boot() calls explicitly, so startup order is
 * deterministic and tests are easy to write (ecosystem-conventions §3).
 */
final class Plugin {

	/**
	 * Stamps the plugin version whose capability grants have been applied.
	 *
	 * Deliberately NOT the schema version — see `maybe_refresh_capabilities()`.
	 */
	public const CAPS_VERSION_OPTION = 'gather_grove_courses_caps_version';

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Service factories. Each factory receives the container as its only arg.
	 *
	 * @var array<string, callable(Plugin):mixed>
	 */
	private array $factories = array();

	/**
	 * Resolved service instances (memoized).
	 *
	 * @var array<string, mixed>
	 */
	private array $instances = array();

	/**
	 * Whether boot() has run. Idempotent guard.
	 *
	 * @var bool
	 */
	private bool $booted = false;

	/**
	 * Singletons gonna singleton.
	 */
	private function __construct() {}

	/**
	 * Get (or lazily create) the bootstrap instance.
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Bootstrap the plugin. Idempotent — safe to call multiple times.
	 *
	 * Order matters: services register first, then hooks fire. The
	 * `gather_grove/courses/loaded` action lets other GG plugins discover Courses.
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}

		$this->register_services();
		$this->register_hooks();

		// Tell core's client-side nonce refresh which of our JS globals carry a
		// nonce, so one refresh repairs every later call on the page rather than
		// one request at a time (core 0.21.x REST\Nonce).
		add_filter(
			'gather_grove/core/rest_nonce_globals',
			static function ( array $globals ): array {
				return array_merge( $globals, array( 'gatherGroveCoursesPlayer', 'gatherGroveCoursesQuiz' ) );
			}
		);

		$this->booted = true;
	}

	/**
	 * Run pending schema migrations after a plugin code update.
	 *
	 * WordPress fires the activation hook only on activate, not on update, so
	 * without this a code update that ships a new migration leaves the schema
	 * behind the code. The guard compares the stored schema version (the
	 * autoloaded `gather_grove_courses_db_version` option) against the highest migration
	 * shipped in code — keying on the schema version, not the plugin version
	 * string, makes it self-correcting. `Migrations::run()` applies only
	 * not-yet-applied versions, so it's idempotent and cheap on every request.
	 */
	public function maybe_upgrade(): void {
		// A site from before the gather_grove_courses_ prefix keeps its schema
		// version (and settings) under the old names until this carries them
		// across; without it, the compare below would read 0 and replay every
		// migration from the start.
		PrefixMigration::run();

		if ( (int) get_option( Migrations::VERSION_OPTION, 0 ) >= Migrations::target_version() ) {
			return;
		}

		Migrations::run();
	}

	/**
	 * Re-applies capability grants once per plugin version.
	 *
	 * ## 🚨 Why this cannot ride on `maybe_upgrade()`
	 *
	 * That method is keyed on the SCHEMA version, which is right for migrations
	 * and wrong here. Capabilities are not schema: 1.25.0 extends the Courses
	 * grant to Booking's `gg_admin` and `gg_manager` roles and ships no
	 * migration at all. Keyed on the schema, the new grant would reach fresh
	 * installs only, and every existing site — which is every site with the
	 * problem — would update into the same invisible-menu bug it had before.
	 *
	 * ⚠ Keyed on `GATHER_GROVE_COURSES_VERSION`, so it runs once per version bump.
	 * `add_cap()` is idempotent, so the cost is a few no-ops on the first
	 * request after an update and one autoloaded-option compare thereafter.
	 *
	 * 🔑 **The stamp also names the granted roles that existed** (1.48.1),
	 * e.g. `1.48.1|administrator,subscriber,gg_client`. A version-only stamp
	 * missed a role created AFTER the grant ran: install Courses, then
	 * Booking, and `gg_client` exists with no `gg_view_own_progress` until the
	 * next Courses release — every Booking-created client 403s on Mark
	 * complete. Now a new role changes the stamp and is granted on the next
	 * request. `Activator::present_roles()` reads the already-loaded role
	 * registry, so the hot path is still one option compare and no query.
	 * A pre-1.48.1 stamp (a bare version) never matches, so the first request
	 * after this update re-grants — which is how existing sites get
	 * `gg_client` covered.
	 */
	private function maybe_refresh_capabilities(): void {
		$stamp = self::capability_stamp();
		if ( '' === $stamp ) {
			return;
		}

		if ( (string) get_option( self::CAPS_VERSION_OPTION, '' ) === $stamp ) {
			return;
		}

		Activator::register_capabilities();
		// Autoloaded: it is read on every request (as Communities does).
		update_option( self::CAPS_VERSION_OPTION, $stamp, true );
	}

	/**
	 * The value `maybe_refresh_capabilities()` compares and stores: the plugin
	 * version plus the granted roles present on this site. Empty when the
	 * version constant is missing (nothing to key on).
	 */
	public static function capability_stamp(): string {
		$version = defined( 'GATHER_GROVE_COURSES_VERSION' ) ? (string) GATHER_GROVE_COURSES_VERSION : '';
		if ( '' === $version ) {
			return '';
		}

		return $version . '|' . implode( ',', Activator::present_roles() );
	}

	/**
	 * Has a service been registered? PSR-11 ContainerInterface::has() shape.
	 */
	public function has( string $id ): bool {
		return isset( $this->factories[ $id ] ) || isset( $this->instances[ $id ] );
	}

	/**
	 * Resolve a service, lazily instantiating on first request. PSR-11 get() shape.
	 *
	 * @throws RuntimeException When the service id is not registered.
	 */
	public function get( string $id ): mixed {
		if ( ! $this->has( $id ) ) {
			throw new RuntimeException( sprintf( "Service '%s' not registered.", esc_html( $id ) ) );
		}
		if ( ! array_key_exists( $id, $this->instances ) ) {
			$this->instances[ $id ] = ( $this->factories[ $id ] )( $this );
		}
		return $this->instances[ $id ];
	}

	/**
	 * Register a service factory.
	 *
	 * @param string                 $id      Service identifier.
	 * @param callable(Plugin):mixed $factory Factory receiving the container.
	 */
	public function set( string $id, callable $factory ): void {
		$this->factories[ $id ] = $factory;
		unset( $this->instances[ $id ] );
	}

	/**
	 * Register service factories. Each factory is a closure that takes the
	 * container ($c) and returns the service instance; the container memoizes.
	 */
	private function register_services(): void {
		// Support utilities. Stateless; memoization just avoids re-instantiation.
		$this->set(
			'support.logger',
			static fn (): Support\Logger => new Support\Logger()
		);
		$this->set(
			'support.sanitizer',
			static fn (): Support\Sanitizer => new Support\Sanitizer()
		);
		// The one sanctioned Forms table read (uuid/title listing for authoring
		// pickers) — shared by the course-settings meta box and the lesson builder.
		// The sanctioned Communities-table read behind the course-settings
		// "Discussion space" select (1.24.0) — the FormsCatalog pattern.
		$this->set(
			'support.spaces_catalog',
			static fn (): Support\SpacesCatalog => new Support\SpacesCatalog( $GLOBALS['wpdb'] )
		);
		$this->set(
			'support.forms_catalog',
			static fn (): Support\FormsCatalog => new Support\FormsCatalog( $GLOBALS['wpdb'] )
		);

		// Course CPT (data-model §2.5; open question §10.1 → Course is a CPT).
		$this->set(
			'posttypes.course',
			static fn (): PostTypes\CoursePostType => new PostTypes\CoursePostType()
		);

		// Repositories. Inject $wpdb explicitly so they stay unit-testable.
		$this->set(
			'enrollments.repository',
			static function (): Enrollment\EnrollmentRepository {
				global $wpdb;
				return new Enrollment\EnrollmentRepository( $wpdb );
			}
		);
		$this->set(
			'library.grant_repository',
			static function (): Enrollment\LibraryGrantRepository {
				global $wpdb;
				return new Enrollment\LibraryGrantRepository( $wpdb );
			}
		);
		// Which Booking purchase granted which enrollment (access & money B3).
		$this->set(
			'enrollment.grant_repository',
			static function (): Enrollment\EnrollmentGrantRepository {
				global $wpdb;
				return new Enrollment\EnrollmentGrantRepository( $wpdb );
			}
		);
		// Guarded reads of Booking's purchase rows — tables, never Booking code.
		$this->set(
			'bridge.booking_purchases',
			static function (): Bridge\BookingPurchases {
				global $wpdb;
				return new Bridge\BookingPurchases( $wpdb );
			}
		);
		$this->set(
			'progress.repository',
			static function (): Progress\ProgressRepository {
				global $wpdb;
				return new Progress\ProgressRepository( $wpdb );
			}
		);
		// Per-member watch state (D13): satisfied gates + last position per
		// media block, so watch progress follows the account across devices.
		$this->set(
			'progress.watch_state',
			static function (): Progress\WatchStateRepository {
				global $wpdb;
				return new Progress\WatchStateRepository( $wpdb );
			}
		);
		// Privacy export / erase (member lifecycle A6, audit ID-5): every
		// member-keyed table, watch state included.
		// Step check-offs: a member's ticks on the videos inside a lesson,
		// and the partial credit they earn toward the course percentage.
		$this->set(
			'progress.step_checks',
			static function (): Progress\StepCheckRepository {
				global $wpdb;
				return new Progress\StepCheckRepository( $wpdb );
			}
		);
		$this->set(
			'progress.steps',
			static fn ( self $c ): Progress\StepProgress
				=> new Progress\StepProgress(
					$c->get( 'progress.step_checks' ),
					$c->get( 'lessons.repository' ),
					$c->get( 'lessons.content_migration' )
				)
		);
		$this->set(
			'privacy.personal_data',
			static function ( self $c ): Privacy\PersonalData {
				global $wpdb;
				return new Privacy\PersonalData(
					$wpdb,
					$c->get( 'support.member_context' ),
					$c->get( 'progress.watch_state' ),
					$c->get( 'progress.step_checks' )
				);
			}
		);
		// The member-merge footprint contract: asked before another plugin
		// deletes a duplicate account, says what course records it holds.
		$this->set(
			'privacy.merge_footprint',
			static function ( self $c ): Privacy\MemberMergeFootprint {
				global $wpdb;
				return new Privacy\MemberMergeFootprint( $wpdb, $c->get( 'support.member_context' ) );
			}
		);
		$this->set(
			'cohorts.repository',
			static function (): Enrollment\CohortRepository {
				global $wpdb;
				return new Enrollment\CohortRepository( $wpdb );
			}
		);
		$this->set(
			'lessons.repository',
			static function (): Lessons\LessonRepository {
				global $wpdb;
				return new Lessons\LessonRepository( $wpdb );
			}
		);
		// The lesson-delete cascade. A service, not a repository method: three
		// other tables key off `lesson_id`, and `ModuleRepository` states the
		// convention that each repository stays single-table.
		$this->set(
			'lessons.deleter',
			static fn ( self $c ): Lessons\LessonDeleter
				=> new Lessons\LessonDeleter(
					$c->get( 'lessons.repository' ),
					$c->get( 'progress.repository' ),
					$c->get( 'discussion.reflections' ),
					$c->get( 'progress.watch_state' ),
					$c->get( 'progress.step_checks' ),
				)
		);
		$this->set(
			'modules.repository',
			static function (): Modules\ModuleRepository {
				global $wpdb;
				return new Modules\ModuleRepository( $wpdb );
			}
		);
		// The one v1 → v2 content_json mapping (blocks). Shared by the sanitizer
		// (write path), the renderer, and the builder REST read path.
		$this->set(
			'lessons.content_migration',
			static fn (): Lessons\LessonContentMigration => new Lessons\LessonContentMigration()
		);
		// Lesson thumbnails in the nav + Curriculum widget (course opt-in).
		$this->set(
			'lessons.thumbnails',
			static fn ( self $c ): Lessons\LessonThumbnails
				=> new Lessons\LessonThumbnails(
					$c->get( 'lessons.repository' ),
					$c->get( 'lessons.content_migration' ),
					$c->get( 'support.sanitizer' )
				)
		);
		$this->set(
			'lessons.markdown',
			static fn (): Lessons\MarkdownConverter => new Lessons\MarkdownConverter()
		);
		$this->set(
			'lessons.content_sanitizer',
			static fn ( self $c ): Lessons\LessonContentSanitizer
				=> new Lessons\LessonContentSanitizer(
					$c->get( 'support.sanitizer' ),
					$c->get( 'lessons.content_migration' ),
					$c->get( 'lessons.markdown' )
				)
		);

		// Activity-stream emitter — publishes course.enrolled / lesson.completed /
		// course.completed onto the ecosystem `gather_grove/activity` bus.
		$this->set(
			'activity.emitter',
			static fn (): Activity\ActivityEmitter => new Activity\ActivityEmitter()
		);

		// Cross-plugin contract listeners (built against the frozen contracts):
		//   - PurchaseListener reads access_matrix off gather_grove/product_purchased.
		//   - AttendanceListener consumes Booking's attendance_recorded domain hook.
		// Neither couples to Booking's code — they read events + tables only.
		$this->set(
			'enrollment.purchase_listener',
			static fn ( self $c ): Enrollment\PurchaseListener
				=> new Enrollment\PurchaseListener(
					$c->get( 'enrollment.service' ),
					$c->get( 'support.logger' ),
					$c->get( 'library.grant_repository' ),
					$c->get( 'cohorts.repository' ),
					$c->get( 'enrollment.grant_repository' ),
					$c->get( 'bridge.booking_purchases' ),
					$c->get( 'support.member_context' )
				)
		);
		// Every enrollment path — purchases, approved applications, open (self)
		// enrollment and the builder's manual add/remove — goes through one
		// choke point that writes the row (reviving a cancelled one) and fires
		// the enrollment_created hook and course.enrolled activity.
		$this->set(
			'enrollment.service',
			static fn ( self $c ): Enrollment\EnrollmentService
				=> new Enrollment\EnrollmentService(
					$c->get( 'enrollments.repository' ),
					$c->get( 'activity.emitter' )
				)
		);
		$this->set(
			'enrollment.open',
			static fn ( self $c ): Enrollment\OpenEnrollment
				=> new Enrollment\OpenEnrollment(
					$c->get( 'enrollment.service' ),
					$c->get( 'enrollments.repository' ),
					$c->get( 'gating.enrollment_eligibility' ),
					$c->get( 'support.member_context' )
				)
		);
		$this->set(
			'enrollment.refund_listener',
			static fn ( self $c ): Enrollment\RefundListener
				=> new Enrollment\RefundListener(
					$c->get( 'enrollments.repository' ),
					$c->get( 'progress.repository' ),
					$c->get( 'support.logger' ),
					$c->get( 'library.grant_repository' ),
					$c->get( 'enrollment.grant_repository' ),
					$c->get( 'bridge.booking_purchases' ),
					$c->get( 'support.member_context' )
				)
		);
		$this->set(
			'enrollment.library_access_resolver',
			static fn ( self $c ): Enrollment\LibraryAccessResolver
				=> new Enrollment\LibraryAccessResolver( $c->get( 'library.grant_repository' ) )
		);
		// Cohort Space write-back (data-model §3.4). Consumes Communities'
		// space_created hook and records the provisioned Space on the cohort row.
		$this->set(
			'bridge.communities_space_listener',
			static fn ( self $c ): Bridge\CommunitiesSpaceListener
				=> new Bridge\CommunitiesSpaceListener(
					$c->get( 'cohorts.repository' ),
					$c->get( 'support.logger' )
				)
		);
		// Recording-watch resolver (§3.2). Reads the Booking-owned sessions table
		// for a lesson's recording + gates eligibility by recording_policy. Shared
		// by the player view and the progress REST controller (defense in depth).
		$this->set(
			'bridge.recording_resolver',
			static function (): Bridge\RecordingResolver {
				global $wpdb;
				return new Bridge\RecordingResolver( $wpdb );
			}
		);

		// Live lesson → its session's time and join link (the "Join live
		// lesson" button). Reads Booking's tables, like the recording resolver.
		$this->set(
			'bridge.live_session_join',
			static function (): Bridge\LiveSessionJoin {
				global $wpdb;
				return new Bridge\LiveSessionJoin( $wpdb );
			}
		);

		// Current-Member resolution seam — maps the logged-in WP user to a
		// wp_gg_members.id via a filter, default identity (no Booking coupling).
		$this->set(
			'support.member_context',
			static fn (): Support\MemberContext => new Support\MemberContext()
		);

		// Access authority — the single yes/no for "may this Member view/complete
		// this course". Consulted by the renderer AND the REST layer (§9).
		$this->set(
			'enrollment.access_policy',
			static fn ( self $c ): Enrollment\AccessPolicy
				=> new Enrollment\AccessPolicy( $c->get( 'enrollments.repository' ), $c->get( 'enrollment.teaching' ) )
		);

		// Instructor of record as an access fact: teachers open the courses
		// they teach (and find them in My Courses) with no enrollment row.
		$this->set(
			'enrollment.teaching',
			static fn ( self $c ): Enrollment\TeachingAccess
				=> new Enrollment\TeachingAccess( $c->get( 'support.member_context' ) )
		);

		// The one place a lesson becomes complete — Progress upsert + lesson/course
		// completion events. Shared by the attendance bridge and the player REST.
		$this->set(
			'progress.completion_service',
			static fn ( self $c ): Progress\CompletionService
				=> new Progress\CompletionService(
					$c->get( 'progress.repository' ),
					$c->get( 'lessons.repository' ),
					$c->get( 'activity.emitter' ),
					$c->get( 'enrollment.access_policy' ),
					$c->get( 'support.logger' ),
				)
		);

		// Gate layer (ADR 0009) — the availability + eligibility resolvers that sit
		// *beside* AccessPolicy. LessonGate answers "is this lesson unlocked now"
		// (drip + module prereq); EnrollmentEligibility answers "may they enrol"
		// (course prereq). The injected Clock makes the admin drip-preview the same
		// code path with a frozen `now`.
		$this->set(
			'support.clock',
			static fn (): Support\Clock => new Support\Clock()
		);
		$this->set(
			'gating.prerequisite_repository',
			static function (): Gating\PrerequisiteRepository {
				global $wpdb;
				return new Gating\PrerequisiteRepository( $wpdb );
			}
		);
		$this->set(
			'gating.lesson_gate',
			static fn ( self $c ): Gating\LessonGate
				=> new Gating\LessonGate(
					$c->get( 'lessons.repository' ),
					$c->get( 'modules.repository' ),
					$c->get( 'enrollments.repository' ),
					$c->get( 'cohorts.repository' ),
					$c->get( 'progress.repository' ),
					$c->get( 'support.clock' ),
				)
		);
		$this->set(
			'gating.enrollment_eligibility',
			static fn ( self $c ): Gating\EnrollmentEligibility
				=> new Gating\EnrollmentEligibility(
					$c->get( 'gating.prerequisite_repository' ),
					$c->get( 'lessons.repository' ),
					$c->get( 'progress.repository' )
				)
		);

		// Application gate (workspace spec §5.2, Phase B) — the Courses half of
		// application-gated enrollment. The gate subscribes CAN_ENROLL + answers
		// Forms' next-step-URL seam; the bridge promotes shortcode-scalar hints
		// into the canonical application_for target on Forms' trusted
		// submission_context filter; the listener auto-enrolls free approvals
		// and closes the redemption loop. All Forms traffic is hook-shaped.
		$this->set(
			'gating.application_gate',
			static fn ( self $c ): Gating\ApplicationGate
				=> new Gating\ApplicationGate( $c->get( 'support.member_context' ), $c->get( 'enrollments.repository' ) )
		);
		$this->set(
			'bridge.forms_context_bridge',
			static fn ( self $c ): Bridge\FormsContextBridge
				=> new Bridge\FormsContextBridge( $c->get( 'gating.application_gate' ) )
		);
		$this->set(
			'enrollment.application_approval_listener',
			static fn ( self $c ): Enrollment\ApplicationApprovalListener
				=> new Enrollment\ApplicationApprovalListener(
					$c->get( 'enrollments.repository' ),
					$c->get( 'cohorts.repository' ),
					$c->get( 'enrollment.service' ),
					$c->get( 'support.member_context' ),
					$c->get( 'support.logger' )
				)
		);

		// Form-block completion (issue #22) — subscribes Forms' entry_created and
		// routes a completing submission through the single completion owner. The
		// submission's placement context is untrusted, so the listener re-reads the
		// lesson's own content to confirm it really embeds that form.
		$this->set(
			'enrollment.form_completion_listener',
			static fn ( self $c ): Enrollment\FormCompletionListener
				=> new Enrollment\FormCompletionListener(
					$c->get( 'lessons.repository' ),
					$c->get( 'progress.completion_service' ),
					$c->get( 'enrollment.access_policy' ),
					$c->get( 'support.member_context' ),
					$c->get( 'support.sanitizer' ),
					$c->get( 'gating.lesson_gate' )
				)
		);

		// Frontend lesson player (courses-spec §4.1 "Frontend output").
		$this->set(
			'frontend.assets',
			static fn ( self $c ): Frontend\FrontendAssets
				=> new Frontend\FrontendAssets( $c->get( 'style.bridge' ) )
		);
		$this->set(
			'frontend.content_renderer',
			static fn ( self $c ): Frontend\LessonContentRenderer
				=> new Frontend\LessonContentRenderer(
					$c->get( 'support.sanitizer' ),
					$c->get( 'lessons.content_migration' )
				)
		);
		$this->set(
			'frontend.player_view',
			static fn ( self $c ): Frontend\PlayerView
				=> new Frontend\PlayerView(
					$c->get( 'lessons.repository' ),
					$c->get( 'progress.repository' ),
					$c->get( 'enrollment.access_policy' ),
					$c->get( 'support.member_context' ),
					$c->get( 'frontend.content_renderer' ),
					$c->get( 'support.sanitizer' ),
					$c->get( 'bridge.recording_resolver' ),
					$c->get( 'gating.lesson_gate' ),
					$c->get( 'gating.application_gate' ),
					$c->get( 'frontend.typography' ),
					$c->get( 'resources.library' ),
					$c->get( 'progress.watch_state' ),
					$c->get( 'progress.steps' ),
					$c->get( 'progress.step_checks' ),
					thumbnails: $c->get( 'lessons.thumbnails' ),
					live_join: $c->get( 'bridge.live_session_join' ),
				)
		);
		// Author preview — grants view access to a manager holding a signed,
		// course-scoped token, through AccessPolicy's documented seam.
		$this->set(
			'preview.access',
			static fn (): Preview\PreviewAccess => new Preview\PreviewAccess()
		);
		$this->set(
			'frontend.player',
			static fn ( self $c ): Frontend\PlayerController
				=> new Frontend\PlayerController(
					$c->get( 'frontend.player_view' ),
					$c->get( 'frontend.assets' ),
					$c->get( 'frontend.typography' )
				)
		);
		// Per-course heading/body fonts (1.23.0): course meta → studio default.
		$this->set(
			'frontend.typography',
			static fn (): Frontend\CourseTypography => new Frontend\CourseTypography()
		);

		// Member "My Courses" library (courses-spec §4.1 "Member library page").
		$this->set(
			'library.service',
			static fn ( self $c ): Library\LibraryService
				=> new Library\LibraryService(
					$c->get( 'enrollments.repository' ),
					$c->get( 'lessons.repository' ),
					$c->get( 'progress.repository' ),
					$c->get( 'enrollment.teaching' ),
					$c->get( 'progress.steps' ),
					$c->get( 'gating.lesson_gate' )
				)
		);
		$this->set(
			'library.view',
			static fn ( self $c ): Library\LibraryView
				=> new Library\LibraryView(
					$c->get( 'library.service' ),
					$c->get( 'support.member_context' )
				)
		);
		$this->set(
			'library.classroom_section',
			static fn ( self $c ): Library\ClassroomSection => new Library\ClassroomSection()
		);
		$this->set(
			'library.courses_switcher',
			static fn ( self $c ): Library\CoursesSwitcher
				=> new Library\CoursesSwitcher(
					$c->get( 'library.service' ),
					$c->get( 'support.member_context' )
				)
		);
		$this->set(
			'library.controller',
			static fn ( self $c ): Library\LibraryController
				=> new Library\LibraryController(
					$c->get( 'library.view' ),
					$c->get( 'frontend.assets' )
				)
		);
		// Built-in "My Courses" row in Booking's account menu (a filter by name).
		$this->set(
			'library.account_menu_item',
			static fn ( self $c ): Library\AccountMenuItem
				=> new Library\AccountMenuItem(
					$c->get( 'enrollments.repository' ),
					$c->get( 'support.member_context' ),
					$c->get( 'enrollment.teaching' )
				)
		);

		// LearnDash migrator (courses-spec §7) — Arc 1: read-only scan + dry-run.
		// The reader is resolved through the gather_grove/courses/learndash_reader
		// filter at scan time, so a site or test can substitute its own reader.
		$this->set(
			'import.learndash_reader',
			static function (): Import\LearnDash\LearnDashReader {
				global $wpdb;
				return new Import\LearnDash\WpdbLearnDashReader( $wpdb );
			}
		);
		$this->set(
			'import.source_index',
			static fn (): Import\LearnDash\ImportedSourceIndex
				=> new Import\LearnDash\PostMetaImportedSourceIndex()
		);
		$this->set(
			'import.mapping_strategy',
			static fn (): Import\LearnDash\MappingStrategy => new Import\LearnDash\MappingStrategy()
		);
		$this->set(
			'import.scanner',
			static fn ( self $c ): Import\LearnDash\Scanner
				=> new Import\LearnDash\Scanner(
					$c->get( 'import.learndash_reader' ),
					$c->get( 'import.mapping_strategy' ),
					$c->get( 'import.source_index' )
				)
		);

		// Arc 2 commit engine: the per-course importer, the pollable run record,
		// and the Action Scheduler job wiring (Courses' first async consumer).
		$this->set(
			'import.run',
			static fn (): Import\LearnDash\ImportRun => new Import\LearnDash\ImportRun()
		);
		$this->set(
			'import.people_importer',
			static fn ( self $c ): Import\LearnDash\PeopleImporter
				=> new Import\LearnDash\PeopleImporter(
					$c->get( 'enrollments.repository' ),
					$c->get( 'progress.repository' ),
					$c->get( 'cohorts.repository' ),
					$c->get( 'lessons.repository' ),
					$c->get( 'support.member_context' ),
					$c->get( 'support.logger' )
				)
		);
		$this->set(
			'import.course_importer',
			static fn ( self $c ): Import\LearnDash\CourseImporter
				=> new Import\LearnDash\CourseImporter(
					$c->get( 'import.learndash_reader' ),
					$c->get( 'import.mapping_strategy' ),
					$c->get( 'modules.repository' ),
					$c->get( 'lessons.repository' ),
					$c->get( 'lessons.content_sanitizer' ),
					$c->get( 'import.people_importer' ),
					$c->get( 'support.logger' )
				)
		);
		$this->set(
			'import.jobs',
			static fn ( self $c ): Import\LearnDash\ImportJobs
				=> new Import\LearnDash\ImportJobs(
					$c->get( 'import.course_importer' ),
					$c->get( 'import.run' )
				)
		);

		// Lesson reflections & discussion (1.24.0; bundle-handshakes §2.14):
		// private notes in our own table, sharing + the shared thread through
		// Communities' public facades behind class_exists.
		$this->set(
			'discussion.reflections',
			static function (): Discussion\ReflectionRepository {
				global $wpdb;
				return new Discussion\ReflectionRepository( $wpdb );
			}
		);
		$this->set(
			'discussion.bridge',
			static fn ( self $c ): Discussion\CommunityBridge
				=> new Discussion\CommunityBridge( $c->get( 'enrollments.repository' ) )
		);
		$this->set(
			'discussion.presenter',
			static fn ( self $c ): Discussion\DiscussionPresenter
				=> new Discussion\DiscussionPresenter(
					$c->get( 'discussion.reflections' ),
					$c->get( 'discussion.bridge' ),
					$c->get( 'enrollment.access_policy' ),
					$c->get( 'support.member_context' )
				)
		);
		$this->set(
			'rest.reflections_controller',
			static fn ( self $c ): REST\ReflectionsController
				=> new REST\ReflectionsController(
					$c->get( 'discussion.reflections' ),
					$c->get( 'lessons.repository' ),
					$c->get( 'discussion.bridge' ),
					$c->get( 'enrollment.access_policy' ),
					$c->get( 'support.member_context' ),
					$c->get( 'gating.lesson_gate' )
				)
		);

		// REST surface (gather-grove/courses/v1). Phase 3 ships the progress slice.
		$this->set(
			'rest.progress_controller',
			static fn ( self $c ): REST\ProgressController
				=> new REST\ProgressController(
					$c->get( 'progress.repository' ),
					$c->get( 'lessons.repository' ),
					$c->get( 'progress.completion_service' ),
					$c->get( 'enrollment.access_policy' ),
					$c->get( 'support.member_context' ),
					$c->get( 'bridge.recording_resolver' ),
					$c->get( 'gating.lesson_gate' ),
					$c->get( 'progress.watch_state' ),
					$c->get( 'progress.steps' )
				)
		);
		$this->set(
			'rest.watch_state_controller',
			static fn ( self $c ): REST\WatchStateController
				=> new REST\WatchStateController(
					$c->get( 'progress.watch_state' ),
					$c->get( 'lessons.repository' ),
					$c->get( 'lessons.content_migration' ),
					$c->get( 'enrollment.access_policy' ),
					$c->get( 'support.member_context' ),
					$c->get( 'gating.lesson_gate' )
				)
		);
		$this->set(
			'rest.step_checks_controller',
			static fn ( self $c ): REST\StepChecksController
				=> new REST\StepChecksController(
					$c->get( 'progress.step_checks' ),
					$c->get( 'progress.steps' ),
					$c->get( 'lessons.repository' ),
					$c->get( 'progress.repository' ),
					$c->get( 'enrollment.access_policy' ),
					$c->get( 'support.member_context' ),
					$c->get( 'gating.lesson_gate' )
				)
		);
		$this->set(
			'rest.builder_controller',
			static fn ( self $c ): REST\BuilderController
				=> new REST\BuilderController(
					$c->get( 'modules.repository' ),
					$c->get( 'lessons.repository' ),
					$c->get( 'lessons.deleter' ),
					$c->get( 'lessons.content_sanitizer' ),
					$c->get( 'support.sanitizer' ),
					$c->get( 'lessons.content_migration' ),
					$c->get( 'resources.store' )
				)
		);
		// Resource Library (1.23.0): the course-wide definition + the assembled
		// per-member view (course sections + gated lesson downloads).
		$this->set(
			'resources.store',
			static fn ( self $c ): Resources\CourseResources
				=> new Resources\CourseResources( $c->get( 'support.sanitizer' ) )
		);
		$this->set(
			'resources.library',
			static fn ( self $c ): Resources\ResourceLibrary
				=> new Resources\ResourceLibrary(
					$c->get( 'resources.store' ),
					$c->get( 'lessons.repository' ),
					$c->get( 'lessons.content_migration' ),
					$c->get( 'support.sanitizer' )
				)
		);
		$this->set(
			'rest.import_controller',
			static fn ( self $c ): REST\ImportController
				=> new REST\ImportController(
					$c->get( 'import.scanner' ),
					$c->get( 'import.run' ),
					$c->get( 'import.jobs' )
				)
		);
		// Course members (the builder's Members panel): list, add, remove, search.
		$this->set(
			'rest.members_controller',
			static fn ( self $c ): REST\MembersController
				=> new REST\MembersController(
					$c->get( 'enrollments.repository' ),
					$c->get( 'enrollment.service' ),
					$c->get( 'support.member_context' ),
				)
		);
		$this->set(
			'rest.routes',
			static fn ( self $c ): REST\RestRoutes
				=> new REST\RestRoutes(
					$c->get( 'rest.progress_controller' ),
					$c->get( 'rest.builder_controller' ),
					$c->get( 'rest.import_controller' ),
					$c->get( 'rest.reflections_controller' ),
					$c->get( 'rest.watch_state_controller' ),
					$c->get( 'rest.step_checks_controller' ),
					$c->get( 'rest.members_controller' ),
				)
		);

		// StyleBridge — the shared tier-1 brand reader from gather-grove-core
		// (loaded via GG_Core_Loader). Drives the admin token cascade (§7).
		$this->set(
			'style.bridge',
			static fn (): \GatherGrove\Core\Brand\StyleBridge => new \GatherGrove\Core\Brand\StyleBridge()
		);

		// Elementor widget set (ADR 0008). Self-guards on `elementor/loaded`, so
		// the service constructs everywhere but only wires hooks when Elementor is
		// active. The widget classes extend Elementor's Widget_Base and are loaded
		// lazily by the autoloader inside register_widgets(), so they never load
		// without Elementor present.
		$this->set(
			'elementor.manager',
			static fn ( self $c ): Elementor\ElementorManager
				=> new Elementor\ElementorManager(
					$c->get( 'style.bridge' ),
				)
		);

		// Admin pages + the shared menu builder.
		$this->set(
			'admin.builder_page',
			static fn ( self $c ): Admin\CourseBuilderPage
				=> new Admin\CourseBuilderPage( $c->get( 'support.forms_catalog' ) )
		);
		$this->set(
			'admin.course_settings_metabox',
			static fn ( self $c ): Admin\CourseSettingsMetaBox
				=> new Admin\CourseSettingsMetaBox(
					$c->get( 'gating.prerequisite_repository' ),
					$c->get( 'cohorts.repository' ),
					$c->get( 'support.forms_catalog' ),
					$c->get( 'support.spaces_catalog' )
				)
		);
		$this->set(
			'bridge.instructor_options',
			static fn (): Bridge\InstructorOptions => new Bridge\InstructorOptions()
		);
		$this->set(
			'admin.settings_page',
			static fn (): Admin\SettingsPage => new Admin\SettingsPage()
		);
		// Block templates for course singles + the archive on block themes (1.39.1).
		$this->set(
			'frontend.block_templates',
			static fn (): Frontend\BlockTemplates => new Frontend\BlockTemplates()
		);
		$this->set(
			'frontend.starter_pages',
			static fn ( self $c ): Frontend\StarterPages
				=> new Frontend\StarterPages( $c->get( 'frontend.assets' ) )
		);
		$this->set(
			'frontend.legacy_urls',
			static fn (): Frontend\LegacyUrlRedirect => new Frontend\LegacyUrlRedirect()
		);
		$this->set(
			'admin.import_page',
			static fn ( self $c ): Admin\ImportPage
				=> new Admin\ImportPage( $c->get( 'import.scanner' ) )
		);
		$this->set(
			'lessons.media_usage',
			static fn ( self $c ): Lessons\MediaUsage
				=> new Lessons\MediaUsage( $c->get( 'lessons.repository' ) )
		);
		$this->set(
			'lessons.media_privacy',
			static fn ( self $c ): Lessons\LessonMediaPrivacy
				=> new Lessons\LessonMediaPrivacy( $c->get( 'lessons.repository' ) )
		);
		$this->set(
			'admin.media_usage_notice',
			static fn ( self $c ): Admin\MediaUsageNotice
				=> new Admin\MediaUsageNotice( $c->get( 'lessons.media_usage' ) )
		);
		$this->set(
			'admin.menu',
			static fn ( self $c ): Admin\Menu
				=> new Admin\Menu(
					$c->get( 'admin.builder_page' ),
					$c->get( 'admin.settings_page' ),
					$c->get( 'admin.import_page' ),
					$c->get( 'style.bridge' ),
				)
		);
		$this->set(
			'admin.module',
			static fn ( self $c ): Admin\Module
				=> new Admin\Module(
					$c->get( 'admin.builder_page' ),
					$c->get( 'admin.settings_page' )
				)
		);

		// The two admin paths (admin-shell-contract.md §6). Both boot; exactly
		// one builds Courses' menu depending on shell presence, and
		// ModularBootstrap additionally registers Courses with the shell.
		$this->set(
			'admin.standalone',
			static fn ( self $c ): Admin\StandaloneBootstrap
				=> new Admin\StandaloneBootstrap( $c->get( 'admin.menu' ) )
		);
		$this->set(
			'admin.modular',
			static fn ( self $c ): Admin\ModularBootstrap
				=> new Admin\ModularBootstrap(
					$c->get( 'admin.menu' ),
					$c->get( 'admin.module' )
				)
		);

		
	}

	/**
	 * Register WordPress hooks owned by the bootstrap. Service-owned hooks
	 * register in each service's own `register_hooks()` / `init()` method.
	 */
	private function register_hooks(): void {
		// Apply pending schema migrations when the plugin code has been updated
		// (the activation hook only fires on activate). Single autoloaded-option
		// compare on the hot path; Migrations::run() only when behind.
		$this->maybe_upgrade();
		$this->maybe_refresh_capabilities();

		

		// Course CPT registration.
		$this->get( 'posttypes.course' )->init();

		// Plugin-owned cron events (no-op while Cron::SCHEDULE is empty).

		// Cross-plugin contract listeners. Wired unconditionally; each is inert
		// until the upstream plugin fires its event.
		$this->get( 'enrollment.purchase_listener' )->register_hooks();
		$this->get( 'enrollment.refund_listener' )->register_hooks();
		// Open enrollment: inert until a course switches it on.
		$this->get( 'enrollment.open' )->register_hooks();
		// Resolves member_has_library_access off the materialized grants (Appendix A.3).
		$this->get( 'enrollment.library_access_resolver' )->register_hooks();
		// Teachers see the course they teach unlocked (drip / prerequisites).
		$this->get( 'enrollment.teaching' )->register_hooks();
		$this->get( 'bridge.communities_space_listener' )->register_hooks();

		// Fills the instructor dropdown in the course settings box. Two
		// add_filters, inert until the metabox asks — and everything
		// Booking-shaped inside is behind a post_type_exists() check, so this is
		// safe on a site with no Booking.
		$this->get( 'bridge.instructor_options' )->register_hooks();

		// Application gate (workspace spec §5.2). All three are inert until a
		// course stores an application form uuid / Forms fires its hooks.
		$this->get( 'gating.application_gate' )->register_hooks();
		$this->get( 'bridge.forms_context_bridge' )->register_hooks();
		$this->get( 'enrollment.application_approval_listener' )->register_hooks();

		// Form-block completion (issue #22). Inert until a lesson carries a form
		// block flagged completes_lesson and Forms fires entry_created.
		$this->get( 'enrollment.form_completion_listener' )->register_hooks();

		// Author preview. Registered before the player so its banner filter is
		// in place; inert without a valid token + gg_manage_courses.
		$this->get( 'preview.access' )->register_hooks();

		// Body classes + scaffold stylesheet for importer-created starter pages and
		// course singles. Self-guards; loads nothing on an unrelated page.
		$this->get( 'frontend.starter_pages' )->register_hooks();

		// `single-ggrove_course` / `archive-ggrove_course` block templates —
		// block themes only; a theme's own file or a Site Editor copy wins.
		$this->get( 'frontend.block_templates' )->register_hooks();

		// Rebuilds the Elementor Theme Builder conditions cache on the request
		// AFTER a starter import created templates. It cannot be done inline —
		// Elementor registers a CPT's archive sub-condition lazily, so an
		// in-request rebuild silently drops the archive condition and the studio
		// has to re-save each template by hand. Inert unless the flag is set.
		add_action(
			'wp_loaded',
			array( Admin\StarterPageImporter::class, 'maybe_flush_theme_conditions' ),
			20
		);

		// Frontend lesson player — the_content injection on single gg_course pages
		// + the player's CSS/JS. Self-guards to singular course pages.
		$this->get( 'frontend.player' )->register_hooks();
		// Old `?gg_lesson=` / `?gg_view=` (and certificate) links → 301 to the
		// renamed parameters.
		$this->get( 'frontend.legacy_urls' )->register_hooks();
		// The lesson Discussion block rides the player's after_lesson_content seam.
		$this->get( 'discussion.presenter' )->register_hooks();

		// "My Courses" library — [gather_grove_courses_library] shortcode + the Booking
		// member-portal tab subscription (inert until Booking ships the filter).
		$this->get( 'library.controller' )->register_hooks();

		// Studio-owned wording: Courses' nouns (course / lesson / cohort, and
		// member when Communities is absent) join core's shared vocabulary, and
		// Booking's account menu gains a "My Courses" row for enrolled members.
		Support\Wording::register_hooks();
		$this->get( 'library.account_menu_item' )->register_hooks();

		// Courses' tab in the suite's shared member shell (core's
		// Portal\Shell contract). One add_filter on a string hook name —
		// inert on a site with no shell, and no dependency on core's or
		// Communities' code.
		$this->get( 'library.classroom_section' )->register_hooks();

		// The shell's ONE contextual slot, while the viewer is inside the
		// Classroom — the exact structural mirror of Communities' Rooms
		// (core 0.34.0 Portal\Shell\Switcher). Same posture as the section
		// above: one add_filter on a string hook name, inert with no shell.
		$this->get( 'library.courses_switcher' )->register_hooks();

		// Course settings meta box (instructor / prerequisite / status / refund
		// policy). Registered unconditionally: its add_meta_boxes hook is admin-only,
		// and its save_post hook must also catch block-editor REST saves (not is_admin).
		$this->get( 'admin.course_settings_metabox' )->register_hooks();

		// LearnDash migration Action Scheduler handler. Wired unconditionally: the
		// job runs in a background request (not necessarily admin), so the handler
		// must be attached every request. Inert until a migration is enqueued.
		$this->get( 'import.jobs' )->register();

		// REST routes (gather-grove/courses/v1) — registers on rest_api_init.
		$this->get( 'rest.routes' )->register_hooks();

		// WordPress's Export / Erase Personal Data, through core's one
		// "Gather Grove" runner (core 0.88.0), or its own exporter and eraser
		// until the vendored core has that runner.
		$this->get( 'privacy.personal_data' )->register_hooks();

		// Answers `gather_grove/member/merge_blockers` (and declares itself on
		// `merge_responders`), so a merge never deletes an account that still
		// holds course records. Read-only.
		$this->get( 'privacy.merge_footprint' )->register_hooks();

		// Elementor widget set (ADR 0008). init() is a no-op unless Elementor is
		// loaded, so wiring it unconditionally is safe and keeps boot order plain.
		$this->get( 'elementor.manager' )->init();

		// The modular path boots in every context: when the shell is present it
		// must register Courses even during the REST request that lazy-loads the
		// dashboard panel (where is_admin() is false). Inert when no shell.
		$this->get( 'admin.modular' )->boot();

		// Lesson files stay out of /wp/v2/media and attachment pages for
		// everyone who can't manage media or courses (security audit M6).
		// Every request: the REST route and the attachment page are not admin.
		$this->get( 'lessons.media_privacy' )->register_hooks();

		// The standalone path only wires admin-context surfaces, so it's gated on
		// is_admin() to keep boot lean in REST / cron / front-end requests.
		if ( is_admin() ) {
			// Settings page save handler (admin-post.php) — serves both the
			// standalone page and the shell settings tab.
			$this->get( 'admin.settings_page' )->register_hooks();
			// Media Library: name the lessons a file is used in before it is
			// deleted, and say the upload limit is per file (admin-ajax is
			// is_admin(), so the media grid is covered).
			$this->get( 'admin.media_usage_notice' )->register_hooks();
			$this->get( 'admin.standalone' )->boot();
		}

					// Where certificates are not part of this build, a page still
			// holding their shortcode renders nothing rather than the raw tag.
			Frontend\QuietShortcodes::register();
		

		/**
		 * Fires after Gather Grove Courses has fully booted. Other GG plugins
		 * listen on this to discover Courses (courses-spec §5.1).
		 *
		 * @param Plugin $plugin The plugin bootstrap instance (container).
		 */
		do_action( 'gather_grove/courses/loaded', $this );
	}

	/**
	 * Singletons disallow cloning.
	 */
	private function __clone() {}

	/**
	 * Singletons disallow unserialization.
	 *
	 * @throws RuntimeException Always.
	 */
	public function __wakeup() {
		throw new RuntimeException( 'Cannot unserialize the plugin bootstrap.' );
	}
}
