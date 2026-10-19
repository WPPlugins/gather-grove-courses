<?php
/**
 * gather-grove-core bootstrap — the entry point GG_Core_Loader selects.
 *
 * The loader `require_once`s THIS file from the winning (highest-version)
 * vendored copy, exactly once. It registers an autoloader for THIS copy's
 * `src/` and announces readiness so payloads (Admin Shell, Widget Kit, Brand)
 * can attach.
 *
 * Host-side class loading deliberately does NOT go through Composer PSR-4:
 * each plugin file-copy vendors this package (like tokens.css), and ONLY the
 * winning copy's autoloader is registered here. That is precisely what makes
 * "newest vendored copy wins" hold — if every host's Composer autoloader
 * mapped GatherGrove\Core\ to its own copy, class loading would race on plugin
 * order instead. (See ADR 0001.)
 *
 * @package GatherGrove\Core
 */

defined( 'ABSPATH' ) || exit;

// Guard: only the first (winning) copy bootstraps; later requires are inert.
if ( defined( 'GG_CORE_BOOTSTRAPPED' ) ) {
	return;
}
define( 'GG_CORE_BOOTSTRAPPED', true );

/**
 * Autoloader for THIS copy's GatherGrove\Core\ classes. Prepended so it takes
 * precedence over any stale PSR-4 mapping a host Composer autoloader carries.
 */
spl_autoload_register(
	static function ( $class ) {
		$prefix = 'GatherGrove\\Core\\';
		$length = strlen( $prefix );

		if ( 0 !== strncmp( $prefix, $class, $length ) ) {
			return;
		}

		$relative = substr( $class, $length );
		$file     = __DIR__ . '/src/' . str_replace( '\\', '/', $relative ) . '.php';

		// `require_once`, not `require`. PHP normally never autoloads a class
		// it has already declared, so the two are equivalent on every ordinary
		// path — but not on all of them: a `'\Fully\Qualified\Name::method'`
		// callable string (leading backslash) is normalised for
		// `class_exists()` and NOT for the callable lookup, so the autoloader
		// fires a second time for a class already in memory. With plain
		// `require` that is a fatal redeclare on whatever page the consumer
		// was rendering. Costing a member-facing page for a caller's leading
		// backslash is not a trade worth making.
		if ( is_file( $file ) ) {
			require_once $file;
			return;
		}

		// Not in this copy: a wp.org build deleted its folder. Load it from a
		// sibling plugin's copy instead of fataling the site (0.89.0, see
		// Support\SiblingCopies). Never for SiblingCopies itself.
		if ( 'Support\\SiblingCopies' !== $relative && is_file( __DIR__ . '/src/Support/SiblingCopies.php' ) ) {
			$sibling = \GatherGrove\Core\Support\SiblingCopies::locate(
				$relative,
				\GatherGrove\Core\Support\SiblingCopies::roots()
			);
			if ( null !== $sibling ) {
				require_once $sibling;
			}
		}
	},
	true,  // Throw on registration failure.
	true   // Prepend so the winning copy wins over host autoloaders.
);

\GatherGrove\Core\Core::set_dir( __DIR__ );
\GatherGrove\Core\Core::boot();

/*
 * Bundled Action Scheduler — the uniform async/retry backend for the whole GG
 * ecosystem (ADR 0001 payload, Async\JobRunner). Loaded from the WINNING core
 * copy only (this bootstrap runs once). Co-exists cleanly with any AS another
 * plugin already bundles (e.g. Booking's): AS's top-of-file
 * `function_exists( 'action_scheduler_register_*' )` guard makes a duplicate of
 * the SAME version inert, and AS's own newest-copy-wins arbitration picks the
 * highest version if they differ — the very mechanism GG_Core_Loader is modelled
 * on.
 *
 * TIMING: AS self-registers via `add_action( 'plugins_loaded', …, 0 )` and
 * initialises the latest registered version at priority 1. But THIS bootstrap
 * already runs at plugins_loaded:0 (GG_Core_Loader boots here) — and a callback
 * added to the hook-priority bucket WordPress is mid-iteration over never fires
 * (PHP's foreach can't see it). So when this core copy is the first to load AS
 * (the common case — most GG plugins don't bundle AS), its registrar is skipped
 * and AS would never initialise: no Scheduled Actions admin screen, no `as_*`
 * functions, jobs silently fall back to synchronous. We therefore drive AS's
 * registration and init SYNCHRONOUSLY right here. Every step is idempotent —
 * `ActionScheduler_Versions::register()` de-dupes by version and AS's init guards
 * on `class_exists( 'ActionScheduler' )` — so when another plugin already loaded
 * AS before plugins_loaded (our require then inert), this just re-confirms it.
 */
$gg_core_action_scheduler = __DIR__ . '/lib/action-scheduler/action-scheduler.php';
if ( is_file( $gg_core_action_scheduler ) ) {
	require_once $gg_core_action_scheduler;

	if ( class_exists( 'ActionScheduler_Versions', false ) ) {
		// Run any action_scheduler_register_<version>() AS defined at require
		// time (version-agnostic), so the version is registered before AS's
		// plugins_loaded:1 initialiser runs — and before the direct init below.
		foreach ( get_defined_functions()['user'] as $gg_as_register ) {
			if ( 0 === strpos( $gg_as_register, 'action_scheduler_register_' ) ) {
				$gg_as_register();
			}
		}
		unset( $gg_as_register );

		// Init the newest registered version now, rather than waiting for AS's
		// own plugins_loaded:1 hook (which still fires, but no-ops via AS's
		// class_exists guard once we've initialised here).
		if ( ! class_exists( 'ActionScheduler', false ) ) {
			\ActionScheduler_Versions::initialize_latest_version();
		}
	}
}

/*
 * Payloads. Each extracted core capability wires itself here (ADR 0001). The
 * loader has already arbitrated, so this is the winning copy.
 *
 * Admin Shell host — boots on plugins_loaded:10 so sibling modules registering
 * at :20 arrive after the registry exists (admin-shell-contract.md §2, §7).
 */
if ( function_exists( 'add_action' ) ) {
	/*
	 * Core's own translations (0.83.0) — the `gather-grove-core` domain, from
	 * THIS (winning) copy's languages/ on init:1, unless a language pack in
	 * wp-content/languages/plugins/ already supplies it. Before 0.83.0 nothing
	 * loaded the domain and every core string rendered English.
	 */
	\GatherGrove\Core\I18n\Translations::register_hooks();

	add_action(
		'plugins_loaded',
		array( \GatherGrove\Core\Admin\Shell\Bootstrap::class, 'boot' ),
		\GatherGrove\Core\Admin\Shell\Contract::PRIORITY_HOST_BOOT
	);

	/*
	 * REST nonce resilience (0.21.0). Wired here rather than on a later hook
	 * because `wp_enqueue_scripts` fires long after plugins_loaded and the
	 * script must be REGISTERED before any consumer names it as a dependency.
	 * Both calls only add filters — nothing runs until WordPress asks.
	 */
	\GatherGrove\Core\REST\Nonce::register_hooks();
	\GatherGrove\Core\REST\PublicRoutes::register_hooks();

	// Security hardening every GG site gets by default (0.65.0): logged-out
	// visitors no longer receive the account list (REST users, ?author=N,
	// the users sitemap), and WordPress's own login locks an address out
	// after repeated failures. Each has an opt-out filter; see the classes.
	\GatherGrove\Core\Security\UserEnumeration::register_hooks();
	\GatherGrove\Core\Security\LoginThrottle::register_hooks();

	/*
	 * Portal Shell — sections as nav-menu items (0.30.0, slice S2). Two hooks,
	 * both dormant until WordPress asks: a metabox on Appearance → Menus, and
	 * the render-time hydration that keeps a placed item pointing somewhere
	 * real. Wired here rather than behind `is_admin()` because
	 * `wp_setup_nav_menu_item` fires on the FRONT end too — that is where the
	 * URL resolution actually matters.
	 */
	\GatherGrove\Core\Portal\Shell\NavMenu::register_hooks();

	/*
	 * The Wording screen (0.63.0) — every term and sentence plugins register
	 * with Vocabulary, editable by the studio without code. Wired here, from
	 * the winning copy only, so a site where five plugins vendor core still
	 * gets ONE menu item and ONE save handler. Admin-only hooks; nothing runs
	 * on the front end.
	 */
	\GatherGrove\Core\Vocabulary\WordingPage::register_hooks();

	/*
	 * The studio's Brand settings (0.64.0, ADR 0016) — Gather Grove →
	 * Settings → Brand, moved from Booking so any GG plugin can set the
	 * brand they all read. A core-owned `settings` tab (§7). Stands down
	 * while an older Booking still ships its own Brand screen (§6).
	 */
	\GatherGrove\Core\Brand\Admin\BrandSettingsPage::register_hooks();

	/*
	 * Gather Grove → Settings → Email delivery (0.64.2, ADR 0017 step 5) — the
	 * one screen where a studio connects its own email provider. A core-owned
	 * `settings` tab (ADR 0016 §7) that puts a count on the menu when mail that
	 * was working stops (admin-shell-contract §3.3).
	 */
	\GatherGrove\Core\Mail\Admin\EmailDeliveryPage::register_hooks();

	/*
	 * The studio own pages, marked as members area (0.35.0, spec §7.3). A
	 * checkbox on the page editor, so a page a studio assembled themselves --
	 * a GG widget, a members-only shortcode, their own layout -- can join the
	 * boundary manifest it would otherwise be invisible to.
	 *
	 * Admin-only by nature (add_meta_boxes / save_post never fire on the front
	 * end), so it is wired unconditionally like the nav menu above rather than
	 * behind an is_admin() check that would only restate what the hooks do.
	 */
	\GatherGrove\Core\Portal\Shell\MemberSurfaceMeta::register_hooks();

	/*
	 * Member recency (0.32.0). Listens to the shared `gather_grove/activity`
	 * bus and materializes "when did this Member last do anything" per
	 * data-model.md §2.1, so a lifecycle query does not scan the stream.
	 * Core-owned rather than Booking-owned on purpose: only the shared bus sees
	 * the whole person, and a Booking-only view would call someone lapsed while
	 * they were completing lessons every day.
	 */
	\GatherGrove\Core\Activity\LastActivity::register_hooks();

	/*
	 * The PWA tier, slice P1 (0.36.0, `pwa-tier-spec.md`). A manifest served
	 * from a query arg and the head tags that make a member surface
	 * installable -- the studio's own icon and name on a member's home screen,
	 * with no app store, no review queue and no developer account.
	 *
	 * Core's rather than any plugin's for two reasons the spec sets out at
	 * length: a Booking-only studio deserves the app, and there must be
	 * exactly ONE manifest per site -- which is the problem GG_Core_Loader
	 * arbitration already solves.
	 *
	 * anywhere in this payload.
	 */
	\GatherGrove\Core\Pwa\Manifest::register_hooks();
	\GatherGrove\Core\Pwa\Install::register_hooks();

	/*
	 * P2 (0.37.0): the service worker and the one page it caches.
	 *
	 * 🚨 The worker NEVER caches an HTML document. A service worker cache is
	 * shared by every profile on the device and survives logout, so a cached
	 * room or private conversation is one member's private messages served to the next
	 * person who opens the app.
	 *
	 * 🚨 This is the ONE thing in core that writes a rewrite rule -- a worker's
	 * SCOPE derives from its URL, so unlike the manifest it cannot live on a
	 * query arg. It carries the smallest possible flush: a stamp keyed on the
	 * core version.
	 */
	\GatherGrove\Core\Pwa\ServiceWorker::register_hooks();
	\GatherGrove\Core\Pwa\Offline::register_hooks();

	/*
	 * P3 (0.38.0): web push. The studio's site signs its own notifications
	 * with its own VAPID key and posts them straight to the browser vendor --
	 * 🔑 there is NO Gather Grove server in the path, which is why push does
	 * not compromise the self-hosted posture and costs a studio nothing.
	 *
	 * 🚨 The payload carries a name and a link, NEVER a message body: a
	 * notification renders on a lock screen.
	 */
	\GatherGrove\Core\Pwa\Push\Rest::register_hooks();
	\GatherGrove\Core\Pwa\Push\Sender::register_hooks();
	\GatherGrove\Core\Pwa\Push\Notifier::register_hooks();

	/*
	 * ADR 0017 step 3: the mail webhook receiver. A token-guarded guest route
	 * that answers 403 until a connection registers webhooks against it (the
	 * token does not exist before then). It announces provider events on
	 * `gather_grove/mail/event`; nothing in core listens yet.
	 */
	\GatherGrove\Core\Mail\Webhooks\Receiver::register_hooks();

	/*
	 * Team (0.77.0, team-and-roles spec T1+T2): gg_manage_team for
	 * administrator + gg_admin, and the Team screen's writes. The menu entry
	 * itself is added by Admin\Shell\Menu (core chrome) or, with no Gather
	 * Grove parent, under Users.
	 */
	\GatherGrove\Core\Admin\Team\Capability::register_hooks();
	\GatherGrove\Core\Admin\Team\Page::register_hooks();

	/*
	 * ADR 0017 step 4: the router. Every wp_mail() through the studio's own
	 * provider -- but only once the connection is verified AND the studio has
	 * switched routing on (both off on every site today). Until then it
	 * returns null and WordPress sends exactly as before.
	 */
	\GatherGrove\Core\Mail\Router::register_hooks();

	/*
	 * Message "sent" announcements (0.69.0, bundle-handshakes §2.16). A plugin
	 * tags a wp_mail() with MessageRegistry::tag(); this strips the tag lines
	 * on the `wp_mail` filter (they never reach a provider or PHPMailer) and
	 * announces the successful send on `gather_grove/messages/sent`. Wired
	 * from the winning copy only, so a site where five plugins vendor core
	 * still announces each send once. Core stores nothing; Pulse listens.
	 */
	\GatherGrove\Core\Messages\SentTracker::register_hooks();

	/*
	 * WordPress's own emails (password reset, new user, password changed, …)
	 * tagged `wordpress.*` so SentTracker announces them by type (0.70.0,
	 * bundle-handshakes §2.16 step 9). Since 0.70.0 SentTracker also
	 * announces untagged sends and failures, so every email has a record.
	 */
	\GatherGrove\Core\Messages\WordPressMail::register_hooks();

	/*
	 * Member email change (0.79.0, docs/member-email-change-spec.md): the
	 * bridge that turns ANY login-email change (wp-admin Users, a plugin's
	 * own wp_update_user()) into `gather_grove/member/email_changed`, so
	 * every plugin's copy of the address can follow it. Changes made through
	 * Identity\EmailChange::apply() fire the event themselves.
	 */
	\GatherGrove\Core\Identity\EmailChange::register_hooks();

	/*
	 * Member deletion (0.82.0, member lifecycle spec §3.2): turns WordPress's
	 * delete_user / wpmu_delete_user / deleted_user into
	 * `gather_grove/member/deleting` (the account still readable) and
	 * `gather_grove/member/deleted` (with a snapshot), and prints every
	 * plugin's "before you delete" message on wp-admin's
	 * delete-confirmation screen. Wired from the winning copy only, so each
	 * deletion fires once however many plugins vendor core.
	 */
	\GatherGrove\Core\Identity\MemberDeletion::register_hooks();

	/*
	 * Privacy export / erase (0.88.0, member lifecycle spec §3.4, A6): ONE
	 * "Gather Grove" exporter and eraser for WordPress's privacy tools that
	 * find a member by account and every address they have had, and ask each
	 * plugin (`gather_grove/member/export` / `erase`); `member/erased` after.
	 */
	\GatherGrove\Core\Identity\MemberPrivacy::register_hooks();

	/*
	 * Consent changed + the suppression list (0.84.0, member lifecycle spec
	 * §3.5, phase A2). Consent's writes fire `gather_grove/consent/changed`
	 * themselves; this wires the list: its table (made on init, so on an
	 * update too), a provider's bounce / complaint / unsubscribe reports, the
	 * refusal kept as a hash when a member is deleted, and the net that stops
	 * a marketing wp_mail() to a suppressed address. Winning copy only.
	 */
	\GatherGrove\Core\Consent\Consent::register_hooks();

	/*
	 * Interactive widgets (0.72.0, courses-interactive spec Part 1): the
	 * registry plugins fill on `gather_grove/interactive/register`, the
	 * `[gather_grove_interactive]` shortcode, the per-member progress route
	 * and its privacy exporter/eraser, and the four built-in widgets. Wired
	 * from the winning copy only, so a widget registers once however many
	 * plugins vendor core. Tier-neutral; nothing loads on a page that renders
	 * no widget, and the progress table is created on first write.
	 */
	\GatherGrove\Core\Interactive\Interactive::register_hooks();

	/*
	 * The media player (0.74.0, courses-interactive spec Part 3), moved from
	 * Courses so any plugin or page gets it: the renderer, gg-player.js/css,
	 * the [gather_grove_video] / [gather_grove_audio] shortcodes, and the
	 * Elementor Video/Audio Player widgets (registered only when a plugin
	 * turns them on). Tier-neutral; nothing loads where no media renders.
	 */
	\GatherGrove\Core\Player\Player::register_hooks();

	/*
	 * The Reports hub frame (0.76.0, ADR 0018 phase 2): `gg_view_reports` for
	 * site managers, the section REST routes, CSV export, the cache flush
	 * hook and the hub's assets. The page itself joins the Gather Grove menu
	 * from Admin\Shell\Menu::build() once a module declares
	 * `report_sections`; a plugin without the parent menu hosts
	 * Reports\Hub::render() in its own. Free in every build.
	 */
	\GatherGrove\Core\Reports\Reports::register_hooks();

	/*
	 * Site identity (0.81.0, docs/site-identity-spec-draft.md D1). The key
	 * canary (did wp-config.php's keys change?), copy mode (is this the live
	 * site?) and the cron gate that holds every suite job on a suspected copy.
	 * Wired from the winning copy only, so ONE gate and ONE notice however
	 * many plugins vendor core — and a site is protected as soon as any one
	 * active plugin carries this version. No plugin has to change.
	 */
	\GatherGrove\Core\Site\KeyCanary::register_hooks();
	\GatherGrove\Core\Site\CronGate::register_hooks();
	\GatherGrove\Core\Site\Notices::register_hooks();

	/*
	 * After a move (0.85.0, site identity D4): "This is the live site now" at
	 * a new address re-points core's Postmark webhook from the old address
	 * and reports it on the move notice, beside each plugin's own rows
	 * (`gather_grove/site/url_dependents`).
	 */
	\GatherGrove\Core\Mail\Webhooks\SiteMove::register_hooks();
}
