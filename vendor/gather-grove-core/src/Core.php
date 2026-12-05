<?php
/**
 * gather-grove-core package metadata and boot entry.
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core;

defined( 'ABSPATH' ) || exit;

/**
 * The gather-grove-core package: its version and one-time boot announcement.
 *
 * VERSION drives GG_Core_Loader arbitration. **Bump it on every change to any
 * core payload** (the loader serves the highest version present), or a site
 * that vendors an older copy in another plugin can silently run stale code.
 */
final class Core {

	/**
	 * Semantic version of this gather-grove-core copy.
	 *
	 * 0.11.0: the Async payload (ADR 0001 pre-Courses hardening, longevity gap
	 * #3) — `Async\JobRunner` (a thin facade over a now-BUNDLED Action Scheduler,
	 * plus an opt-in retry/backoff layer) and `Async\DeadLetterLog` (the DLQ a
	 * give-up job lands in). Action Scheduler is vendored under `lib/` and loaded
	 * by bootstrap.php via AS's own newest-copy-wins arbitration, so it co-exists
	 * with any copy a sibling already bundles.
	 * 0.10.0: `Brand\ElementorGlobals` (the §7 cascade tier-2 reader: active
	 * Elementor kit globals → `--e-global-*` CSS vars) moves from notion-sync
	 * into core. Last Brand-cascade piece centralised.
	 * 0.9.0: transactional-email payload — `GatherGrove\Core\Email\{Styles,Layout}`
	 * (the `gather_grove_email` style bag + `resolve()` + the branded `email-layout`
	 * wrapper). Booking leads (owns the studio setting); Forms consumes. "StyleBridge
	 * pattern applied to email."
	 * 0.8.0: token-vocabulary convergence (ADR 0001 payload 3c follow-on b) —
	 * removed `Palettes::flat_inline_vars()` + the `include_flat` param from
	 * `PaletteControls`; the categorized `--gg-color-*` set is now the single
	 * emitted vocabulary, after Booking converged its widget CSS off the short
	 * `--gg-primary` names.
	 * 0.3.0: the Elementor Widget Kit payload (ADR 0001 payload 2) now lives in
	 * core (`src/Elementor/Kit/`) — the 10 generic control-builder traits Booking's
	 * widgets compose. The Brand payload is not extracted yet.
	 * 0.2.0: the Admin Shell payload (ADR 0001) lives in core (`src/Admin/Shell/`),
	 * booted from bootstrap.php.
	 * 0.12.0: the account-provider interface (ecosystem-conventions §10/§10.1) lives
	 * in core — the contract only; each plugin keeps its own implementation.
	 * 0.13.0: Async\DeadLetterLog gains optional per-hook scoping on recent()/counts()/
	 * clear() so a single consumer's dead-letter UI (and its "clear" button) touches
	 * only its own jobs on a co-installed site (notion-sync RetryQueue convergence).
	 * 0.14.0: Brand\ElementorGlobals absorbs the "untouched kit" guard (skips a kit
	 * the studio never customized, so Elementor's stock palette can't override GG
	 * defaults) — Booking's front-end inject_elementor_globals() converges onto it.
	 * 0.15.0: REST\Auth + REST\Errors — prefix-bound (`Auth::for()` / `Errors::for()`)
	 * permission + canonical-WP_Error helpers (ecosystem-conventions §5). Forms led
	 * the reference impl; Forms + Migrate adopt.
	 * 0.16.0: Support\Logger grows from the warning()-only seed into the canonical
	 * leveled facade (debug/info/warning/error + per-plugin channel + optional sink
	 * seam; error/warning always emit, info/debug gate on WP_DEBUG). Booking/Forms/
	 * Migrate delegate their per-plugin Loggers here.
	 * 0.17.0: bundled Action Scheduler (lib/) updated 3.9.3 -> 4.0.0 (latest
	 * stable). AS 4.0.0 requires WordPress 6.8, so every consumer that vendors
	 * this core copy must declare "Requires at least: 6.8". Newest-copy-wins
	 * arbitration means a single ecosystem-wide AS version, so consumers should
	 * re-sync (bin/vendor-core.sh) and bump their own min-WP in lockstep.
	 * 0.18.0: Settings\SettingsManager — the last Foundation Kit piece. A
	 * prefix-bound (`SettingsManager::for( $option_prefix )`) dot-notation access
	 * layer over grouped `{prefix}_{group}` wp_options (per-group runtime cache,
	 * deep nested reads, injectable defaults). Booking led the reference impl and
	 * becomes a thin delegator (zero call-site churn); Courses consumes it natively.
	 * Sanitization stays per-plugin (WP Settings API), not in this layer.
	 * 0.19.0: Admin Shell gains an authoritative host-detection signal
	 * (`Admin\Shell\Bootstrap::is_booted()`) plus a `reset()` test seam. Now that
	 * the Registry class ships in every plugin's vendored core copy, consumers can
	 * no longer use `class_exists( Registry )` to decide whether a shell host is
	 * present (it is always true) — they detect the booted host via is_booted()
	 * instead. No behaviour change to the host lifecycle (admin-shell-contract §7).
	 * 0.21.0: REST\Nonce + REST\PublicRoutes — ecosystem-wide immunity to the
	 * stale-`wp_rest`-nonce failure a full-page cache causes. A nonce lives 24h;
	 * Varnish will serve the HTML carrying it for days, so every anonymous
	 * visitor gets "Cookie check failed" on submit (observed live: a `/register/`
	 * served at age 3.02 days took down registration, login, guest booking AND
	 * membership purchase at once). `Nonce::for_output()` emits '' when logged
	 * out, `PublicRoutes` forgives a rejected nonce from an anonymous caller on
	 * an allow-listed public route, and `assets/js/gg-rest-nonce.js` refreshes
	 * and replays once for signed-in callers whose tab outlived the nonce.
	 * ⚠️ This is the first payload with a bundled front-end ASSET — `assets/` is
	 * now part of what `bin/vendor-core.sh` copies (it was not before, which
	 * also means the Admin Shell's own CSS/JS had been 404ing from every
	 * vendored copy; re-vendoring repairs that too).
	 * 0.21.1: `Nonce::print_inline_boot()` — the resilience script for surfaces
	 * that never run `wp_footer()`. Communities renders member rooms and profiles
	 * as standalone documents, so `wp_enqueue_script()` there queues something
	 * nothing prints; those views emit their own boot object inline and now emit
	 * the interceptor the same way. Idempotent and inert when the handle already
	 * went out normally. Additive — consumers on 0.21.0 are unaffected, and
	 * newest-copy-wins means one sibling vendoring this is enough for the site.
	 * 0.22.0: Shell chrome convergence. `tokens/` joins what vendor-core.sh
	 * copies (hand-mirrored token sheets are how Companion and Notion Sync
	 * drifted onto a stale hardcoded primary-strong); the shell's own pages
	 * and the folded module pages now enqueue tokens.css + admin-chrome.css
	 * and set body.gg-admin (Menu::add_body_class, wired from Bootstrap) —
	 * previously the unified pages tracked only --gg-color-primary via
	 * hardcoded fallbacks and folded module pages had no chrome at all.
	 * 0.22.1: `defined( 'ABSPATH' ) || exit;` added to the four files that
	 * lacked it — the loader, bootstrap, Core, and Support\Logger. Every other
	 * core file already carried the guard; these four are the ones a wp.org
	 * reviewer sees first, since the loader is what each plugin requires by
	 * path. Direct-access hardening only, no behaviour change.
	 * 0.23.0: `Auth\MagicLink` — the passwordless sign-in token engine (ADR
	 * 0013, `docs/magic-link-login-spec.md`), promoted from the gathergrove.io
	 * entry point after proving out in production. Pure payload: mint/verify/
	 * consume/throttle only (wp_hash + hash_equals, context-partitioned,
	 * signed-timestamp TTL, consumed-marker transient), no boot wiring — the
	 * consumer owns routes, mail, provisioning, and UI. First consumers:
	 * Booking's LoginWidget "Sign-in method" surface and the .io glue swap.
	 * ⚠️ Not to be confused with `REST\Auth` (permission callbacks).
	 * 0.24.0: `Portal\Shell` — the MEMBER-facing shell contract
	 * (`docs/portal-shell-contract.md`), the counterpart the admin shell has
	 * had since 0.2.0 and the member side never got; that asymmetry is what
	 * "the suite doesn't feel cohesive" actually is. Promoted from
	 * `Communities\Frontend\ShellSections`, which was built movable on
	 * purpose — the filter name (`gather_grove/portal/sections`) is unchanged,
	 * so no caller moved with it. Pure payload: the section shape, its
	 * validator, and the chrome-mode resolver; the host still owns rendering
	 * and resolves its own sections. 🔑 No plugin's own types cross the
	 * boundary, and chrome defaults to `theme` so the shell never seizes a
	 * page a consumer forgot to speak up about. Layouts deliberately do NOT
	 * promote — shell shared, layouts local.
	 * 0.25.0: `Portal\Shell` surfaces — the §2.7 two-tier split. Adds the
	 * `SURFACE_ROOMS_SWITCHER` / `SURFACE_BAR` constants and
	 * `Sections::for_surface()`, which stamps `surface` into the context so
	 * the key is always present and always spelled the way the constants
	 * spell it. 🔑 Sections and rooms are different NAVIGATION TIERS: when
	 * Courses joined the shell (1.11.0) its Classroom section landed inside
	 * the rooms dropdown, because the switcher was the only navigational
	 * surface the shell had. Additive and data-only — rendering stays with
	 * the host, per the contract. Consumers on 0.24.0 are unaffected.
	 * 0.26.0: `Brand\Icons` — the MEMBER-facing icon set
	 * (`docs/member-icon-system.md`), the counterpart the admin family has had
	 * since 2026-06-11 while the member shell shipped emoji. Ten stroked
	 * glyphs on `currentColor`, paths lifted from the approved mobile mockup
	 * so the shell matches the picture rather than approximating it. 🔑 The
	 * rules are the INVERSE of the admin set's on purpose: those are filled
	 * `#000` because WordPress masks and recolours them at 16px, these are
	 * stroked and inherit because they render at 18–24px inside a page already
	 * carrying the studio's palette. What carries over verbatim is the
	 * rejected direction — no leaf in every glyph; the leaf appears once, as
	 * the mark. `messages` is drawn but must not be rendered until something is behind it.
	 * 0.27.0: `Portal\Shell` roles — `$context['role']`, stamped by
	 * `for_surface()` beside `surface`, carrying the client-vs-instructor
	 * split Booking's tab contract has had since 1.64.0. Slice P1 of
	 * `docs/member-portal-and-community.md`, and a PREREQUISITE of Booking
	 * registering its Schedule and Account sections — in the other order the
	 * first thing that happens is a member seeing an instructor's surface.
	 * 🔑 `member` is the default, so an unstamped or misspelled role fails
	 * CLOSED: a teacher missing a tab is visible and gets reported, while
	 * nobody reports seeing more than they should.
	 * 0.28.0: `Portal\Shell\Bar` — **the renderer promotion** the contract
	 * deferred at 0.24.0 ("one renderer with one consumer is not yet a shared
	 * thing"). Booking rendering the strip on its own pages is the second
	 * consumer, so the trigger condition is met and the markup moves here
	 * (shell spec §2.7.6, slice P2). 🔑 **Only the STRIP moved.** Communities
	 * keeps its rooms rail, rooms switcher and bell — rooms are a CONTROL, not
	 * a section, and promoting the whole bar would have handed core a bell it
	 * cannot populate. The strip carries NO chrome of its own, which is the
	 * single property that lets one renderer serve both `CHROME_BAR` (a
	 * document Communities owns) and `CHROME_THEME` (a page the theme owns).
	 * CSS class base is `gg-portal-shell`, neutral: a class naming the
	 * prototype host is a promise the second consumer cannot keep. Additive —
	 * consumers on 0.27.0 are unaffected. Also FIXES a latent fatal in
	 * `bootstrap.php`: the autoloader used plain `require`, so a consumer
	 * referencing a core class through a leading-backslash callable string
	 * (`'\GatherGrove\Core\…::method'`) autoloaded it twice and died on
	 * redeclare, on whatever member-facing page it was rendering. Now
	 * `require_once`.
	 * 0.29.0: `Portal\Shell\Tabs` — the member-facing TAB contract, re-homed
	 * off Booking's namespace (spec §2.5.1, slice P4). Communities had
	 * hard-coded `gather_grove/booking/client_dashboard_tabs` since its first
	 * release, which sits badly against "Communities works Booking-absent".
	 * Booking now ALIASES its two filters into `gather_grove/portal/tabs`, so
	 * nothing registered on the old names stops working. 🔑 **A tab is not a
	 * section**: a section is a LINK (`url`), a tab is an EMBED (a `render`
	 * callable). Collapsing them would delete the dashboard panels a studio
	 * placed and contradict the frame the shell is built on, so they are
	 * siblings rather than stages of one migration. One filter with `role` in
	 * the context, not two filters — *two values, not a surface each*, the same
	 * call `Contract` already made. Additive.
	 * 0.30.0: `Portal\Shell\NavMenu` — sections as **nav-menu items**, so a
	 * studio can place Community / Classroom / Schedule in their OWN menu from
	 * Appearance → Menus (`seamless-integration.md` tier 1, slice S2).
	 * 🔑 A registered item TYPE, not `wp_nav_menu_items` injection — the spec
	 * preferred it as *"the more respectful of the two: the studio places them,
	 * names them, orders them"*. The studio owns whether it exists, its label
	 * and its position; core owns where it points and whether it still means
	 * anything. **Renaming is free** by construction. A typed item resolves at
	 * render time so it cannot go stale when a page setting moves, and marks
	 * itself `_invalid` when its section stops existing — a menu that quietly
	 * heals beats one that quietly rots. Viewer-scoped like every other
	 * section, so logged-out visitors get nothing behind a sign-in wall. NEW
	 * `gather_grove/portal/viewer_role` filter, because "is this person an
	 * instructor?" means a linked `ggrove_instructor` post and that is
	 * Booking's to know. Additive.
	 * 0.30.1: security hardening in two vendored-everywhere seams (no API
	 * change). `Support\Logger` now masks secret-looking context values
	 * (key/secret/token/nonce/password/authorization/credential/bearer) and
	 * caps the encoded-context tail, so a caller that slips a Stripe key into
	 * `$context` no longer writes it to a world-readable `debug.log` or a
	 * registered sink. `assets/js/gg-rest-nonce.js` now requires SAME-ORIGIN
	 * before attaching or replaying a nonce, closing a cross-origin nonce
	 * disclosure (a foreign URL merely containing `/gather-grove/` could
	 * otherwise harvest the session nonce). Security-review M1 + M2.
	 * 0.30.2: more security hardening (no API change). `Auth\MagicLink` one-time
	 * use is now DURABLE + ATOMIC — the consumed marker moved from an
	 * object-cache-evictable transient to an `add_option()` row (INSERT guarded
	 * by the option_name UNIQUE index), closing a replay window under an LRU
	 * object cache and the read-then-write TOCTOU race; `purge_expired()` sweeps
	 * spent markers on each consume. NEW `Support\ClientIp` — a proxy-aware
	 * client-IP resolver (REMOTE_ADDR by default; a forwarded header only when
	 * the operator opts in via `gather_grove/trusted_proxy_header`), the shared
	 * fix for the ecosystem "rate limiter keys REMOTE_ADDR only" gap; consumers
	 * adopt `ClientIp::bucket()` in their limiters. Security-review M3 + L1.
	 * 0.31.0: a dark studio can finally have dark CARDS. `tokens.css` grew the
	 * `--gg-brand-*` seam every other colour already had — surface,
	 * surface-raised, overlay, border, border-strong, text-muted — and
	 * `Brand\StyleBridge` now DERIVES those from the studio's background when
	 * that background is dark. The seam alone would have fixed nothing for the
	 * people who hit this: Booking's Brand tab has no `surface` field, so a
	 * studio picking a near-black page and cream text got `#ffffff` cards under
	 * it and unreadable account menus, checkout inputs and agreement boxes.
	 * Same move as the existing `primary-strong` derivation — derive the token
	 * the studio needs and has no field to say. ⚠ Gated on a dark background
	 * and skipped for any field the studio set explicitly, so every light-brand
	 * site is byte-identical. Additive.
	 * 0.31.1: scrubs tier/paid-plan vocabulary from the tokens.css accent
	 * comment. This sheet is vendored into Booking and ships inside its
	 * WordPress.org artifact; Booking scrubbed its own mirror in its PR #100 and
	 * the vendored copy underneath was missed. Comment-only.
	 * 0.31.2: the 0.31.1 note named the very words it was removing, and this
	 * file ships in that same artifact — so the scrub put them back. Restated
	 * without them. A scanner matches strings, not intent. Comment-only.
	 * 0.32.0: NEW `Activity\LastActivity` — the materialized "when did this
	 * Member last do anything, anywhere in the suite" stamp that
	 * `data-model.md` §2.1 reserved as `wp_gg_members.last_activity_at` and the
	 * Pulse lifecycle layer needs before a lapsing-member query is possible.
	 * 🚨 That table does not exist and is deferred post-2.0, so the value lives
	 * in user meta behind the reader, already in the column's UTC DATETIME
	 * shape. 🔑 Core-owned rather than Booking-owned, amending the spec: only
	 * the shared `gather_grove/activity` bus sees the whole person, so a member
	 * who stopped booking but completes lessons daily is not scored as lapsed.
	 * Advances monotonically, so a backfill cannot rewind recency. Additive.
	 * 0.33.0: NEW `Portal\Shell\MemberSurface` — the boundary between the
	 * studio's website and Gather Grove's part of it, slice R1 of
	 * `two-renderings-one-declaration.md`. 🔑 *The studio's website owns the
	 * DOORS; Gather Grove owns the ROOMS* — marketing pages never transform on
	 * any device, the registered portal sections do, and the same widget can
	 * sit on either because what decides is the SURFACE, never the widget.
	 * **The manifest already existed and nothing could ask it**: a section
	 * resolving `active === true` is a plugin saying "the viewer is here", and
	 * three plugins had each answered for themselves with no way to ask all of
	 * them short of rendering a bar. So this is an accessor over resolution
	 * that already happens — a manifest, not a heuristic; nothing sniffs a URL
	 * or a template. ⚠ Fails closed: no active section, no transform, today's
	 * behaviour — because nobody reports a page that merely looks wrong on a
	 * phone, they report "your plugin broke my website". ⚠ Refuses to answer
	 * before `wp`, since every registrant decides `active` from the parsed
	 * request. NEW `Sections::for_current_viewer()` + `Sections::flush()`, the
	 * viewer/role/memo steps `NavMenu` already had and now shares (its own
	 * `flush()` forwards); `Contract::FILTER_VIEWER_ROLE` promotes the 0.30.0
	 * literal to a constant, same string. Additive.
	 * 0.34.0: NEW `Portal\Shell\Switcher` — the shell's ONE contextual control,
	 * *which container am I inside?*, slice R3. 🔑 **One surface keyed on the
	 * section, not a surface per switcher**: `Contract::SURFACE_SWITCHER` with
	 * `CONTEXT_SECTION` naming where the viewer is, so rooms answer for
	 * `community` and courses for `classroom` while the question never moves —
	 * which is what makes the slot learnable. A surface each would double every
	 * registration and rebuild the tier conflation the shell exists to remove,
	 * the same call §7.1 made for roles and §9.3 for tabs.
	 * 🔑 **This is what 0.33.0 was for** — "which container am I inside?" is
	 * unanswerable without "which section am I on?", and nothing in the suite
	 * could answer that across plugins before `MemberSurface`.
	 * 🚨 The spec's third answerer, *Locations on Schedule*, is **withdrawn**:
	 * `general.schedule_page_url` is a single setting, so a studio has exactly
	 * one Schedule page and there is nothing to switch between — location there
	 * is a filter control on the widget, and the slot is a switcher, never a
	 * filter. Naming it would have reserved a container nothing creates (§16.3).
	 * `SURFACE_ROOMS_SWITCHER` is untouched and NOT deprecated; it is
	 * Communities' own rooms dropdown, a different thing from the shared slot.
	 * `Sections::for_current_viewer()` takes extra context, memoized for the
	 * plain call only — a caller cannot hand itself a better viewer or role
	 * through it, since core stamps both after the merge. Additive.
	 * 0.35.0: the §7.3 opt-in — a studio can mark THEIR OWN page as part of the
	 * members' area. NEW `Portal\Shell\MemberSurfaceMeta` (a checkbox on the
	 * page editor), `Contract::META_MEMBER_SURFACE` and
	 * `Contract::FILTER_IS_MEMBER_SURFACE`. 🔑 The boundary is a manifest, and
	 * registered sections only cover the pages GG plugins know about; a page a
	 * studio assembled out of a widget, a members-only shortcode and their own
	 * layout is a member surface BY INTENT and registers nothing.
	 * ⚠ An explicit mark, never a heuristic: sniffing content for GG blocks
	 * would guess wrong in both directions — claiming a marketing page that
	 * happens to show a class list, and missing a members page whose GG content
	 * sits in a template part — and guessing wrong toward "claim" means a
	 * studio's own page gets our chrome.
	 * 🔑 `is_current()` and `current()` split here: a declared page is a member
	 * surface that belongs to NO container, so the dock appears and the
	 * contextual slot correctly finds nothing to switch within. That falls out
	 * of the shapes rather than needing a rule.
	 * ⚠ **A member surface requires a member** — the declaration is
	 * viewer-scoped exactly as every registered section already is, and the
	 * filter can only ADD a surface, never remove one. Additive.
	 * 0.36.0: the PWA tier, slice P1 (`pwa-tier-spec.md`) — a studio's app on a
	 * member's home screen with no app store, no review queue and no developer
	 * account. NEW `Pwa\Manifest` (served from a query arg on the home URL) and
	 * `Pwa\Install` (the head tags, and the prompt that teaches the one gesture
	 * iOS requires).
	 * 🔑 Core's rather than any plugin's: a Booking-only studio deserves the
	 * app, and there must be exactly ONE manifest per site — which is the
	 * problem loader arbitration already solves.
	 * 🚨 The icon is WordPress's own Site Icon, and there is NO fallback to the
	 * Gather Grove leaf: an app icon is the most visible branding in the
	 * product, and ours on somebody else's home screen contradicts what the
	 * shell does everywhere else. No site icon, no icons array, no install.
	 * 🚨 A query arg, not a rewrite: a rewrite lives in an option and only
	 * reaches a site when something flushes, and core owns no flush. (P2's
	 * service worker DOES need a root path for its scope and will have to.)
	 * ⚠ `Install::head_html()` is a STRING as well as a `wp_head` hook, because
	 * the suite's most-used member surfaces are standalone documents that never
	 * run `wp_head()`.
	 * the payload, pinned by a test. Additive.
	 * 0.37.0: the PWA tier, slice P2 — `Pwa\ServiceWorker` and `Pwa\Offline`.
	 * 🚨 The worker NEVER caches an HTML document. A service worker cache is
	 * shared by every profile on the device and survives logout, so a cached
	 * room or private conversation is one member's private messages served to the next
	 * person who opens the app — a data breach with a loading-spinner benefit.
	 * Cache-first for static assets only; network-only for every document, every
	 * `/wp-json/` call and admin-ajax; one plugin-owned offline page as the
	 * answer when the network is gone, never a cached copy of something real.
	 * ⚠ So offline means "the app opens and tells you the truth", NOT "read your
	 * rooms on the subway" — genuine offline reading needs a per-member
	 * encrypted store and a sync model, and must not be started here by
	 * accident.
	 * 🚨 This is the ONE thing in core that writes a rewrite rule: a worker's
	 * SCOPE derives from its URL, so unlike the manifest it cannot live on a
	 * query arg. It carries the smallest flush there is — an option stamped
	 * with the core version.
	 * 🔑 The cache name carries this version and `activate` deletes every other,
	 * so an upgrade cannot leave a member running last month's shell. Additive.
	 * 0.38.0: the PWA tier, slice P3a — web push, engine half. NEW
	 * `Pwa\Push\{Keys, Payload, Subscriptions, Sender, Capability, Rest}` plus
	 * `push`/`notificationclick` in the service worker.
	 * 🔑 There is NO Gather Grove server in the path: the studio's site signs
	 * its own notifications with its own VAPID key and posts them straight to
	 * the browser vendor. No relay, no per-message cost, nobody else holding a
	 * copy of a studio's notifications.
	 * ✅ The spec's feared obstacle does not exist: `gmp`/`bcmath` are NOT
	 * needed. `openssl` + `hash_hkdf()` do RFC 8291 and RFC 8292 whole, so no
	 * push library is vendored — ~150 lines against the RFCs, round-tripped by
	 * a test that plays the browser.
	 * 🚨 `openssl_sign()` returns ASN.1 DER and JWS ES256 wants raw R‖S; the
	 * conversion is the single easiest way to spend a day on a 401 that says
	 * nothing. 🚨 The payload carries a name and a link, NEVER a message body —
	 * a notification renders on a lock screen. 🚨 An endpoint is a CAPABILITY,
	 * so it is never in a REST response and there is no `user_id` parameter
	 * anywhere in the routes. 🔑 404/410 is the only way a dead subscription is
	 * ever discovered, so the sender prunes on it. Additive.
	 * 0.39.0: P3b — the member-facing half. NEW `Pwa\Push\Subscribe` (the one
	 * ask, beside the envelope) and `Pwa\Push\Notifier` (what is worth waking
	 * a phone for).
	 * ⚠ Asked late, once, from a GESTURE — a permission prompt without one is
	 * refused outright by Safari, and asking on page load is punished by every
	 * browser's heuristics. A refusal is permanent: `denied` renders nothing,
	 * ever again.
	 * 🚨 A push carries a NAME and a LINK, never a message body, and the only
	 * `body` the notifier can produce is the empty string — pinned by a test.
	 * 🚨 Marketing never pushes: there is no filter that can introduce a new
	 * category, so adding one is a product decision rather than a code change.
	 * 🔑 Push is a delivery arm of the ENVELOPE, not a fourth unread model —
	 * M2a's "one category, one surface" is not reopened. Additive.
	 * 0.39.1: the install prompt, fixed from real-device feedback.
	 * 🚨 **"Not now" meant NEVER.** One tap — or a mis-tap on a small × —
	 * closed the only invitation a member would ever get, with no way back.
	 * It now snoozes for 30 days, and the localStorage KEY NAME CHANGED so
	 * anybody already locked out gets the offer back on this release rather
	 * than staying stuck.
	 * ⚠ iOS gets no button ever (Apple provides no way to trigger an install),
	 * so the gesture is written as a STEP rather than a trailing aside — the
	 * first version read on a phone as a wall of words with nothing to press.
	 * Stacked layout, and a labelled "Not now" instead of a bare ×.
	 * 0.40.0: P4 — the bell can push, on a CLOSED allowlist of one.
	 * 🔑 It rides `gather_grove/booking/notified`, which fires only after a
	 * successful insert, so the bell's dedupe is inherited rather than
	 * reimplemented: a retried job that recorded no new row buzzes nobody.
	 * 🚨 `session.reminder` — the spec's headline for this slice — is NOT in
	 * the list, because Booking sends no such notification. Building it is a
	 * Booking feature (a scheduled job with a per-studio lead time), and
	 * pushing a kind nobody sends would have been a feature that quietly did
	 * nothing. The list is `space.mentioned` alone: the one existing kind that
	 * is a person talking to you.
	 * ⚠ Billing kinds are deliberately OUT — actionable, yes, but billing on a
	 * lock screen is somebody's finances in front of whoever is holding the
	 * phone. Birthdays and milestones are out too: a celebration that
	 * interrupts is not a celebration. Additive.
	 * 0.41.0: `session.reminder` joins the push allowlist, now that Booking
	 * 1.126.0 actually sends one. It was left out of P4 rather than pretended
	 * at — a kind nobody sends is a feature that quietly does nothing — and it
	 * is the reason this tier exists: the thing a member installs a studio's
	 * app for is being told their class is about to start.
	 * 🔑 Exactly-once comes free: Booking's sweep is stateless, leaning on the
	 * bell's dedupe key, and the bell announces only after a successful insert.
	 * Additive.
	 * 0.43.0: NEW `Consent\Consent`, `Consent\UnsubscribeLink` and
	 * `Email\MarketingFooter` — the two Pulse Part 1 prerequisites from
	 * `pulse-spec-draft.md` §14, landed in core before the first send exists
	 * rather than after, which is the whole reason §16.7 called consent *"the
	 * cheapest decision in the spec to make now and one of the most expensive
	 * to retrofit"*.
	 * 🔑 Consent is **channel × purpose**, one implementation for email and
	 * SMS because `messaging-channels.md` §4 requires the two models to agree.
	 * 🚨 The invariant, enforced structurally and pinned by test: a marketing
	 * opt-out may NEVER gate a transactional send — the member who declines a
	 * win-back still gets their class reminder. `may_send()` derives its meta
	 * key from the purpose it was asked about, so a transactional check cannot
	 * read a marketing value even by mistake, and the global STOP branch is
	 * unreachable when the purpose is transactional.
	 * ⚠ Defaults differ by channel on legal grounds, not preference: email
	 * marketing defaults ALLOWED (CAN-SPAM is opt-out, and the footer injects
	 * a working unsubscribe), SMS marketing defaults DENIED (TCPA wants prior
	 * express written consent). A GDPR-posture studio flips email to opt-in
	 * via `gather_grove/consent/default`; a recorded decision always beats the
	 * default, so flipping it can never resurrect an unsubscriber.
	 * 🚨 `wp_gg_members` still does not exist — third component to hit this
	 * after `LastActivity`, so storage is user meta behind the facade again.
	 * ⚠ The unsubscribe link never expires (an expired one is a compliance
	 * failure dressed as a security feature) and core owns only the mint /
	 * verify / apply primitives: the two-choice landing page needs sequence
	 * enrolments, so Pulse owns the route. Additive.
	 * 0.44.0: `Async\JobRunner::ensure_recurring()` converges a hook on
	 * exactly one pending recurring instance and re-lays the chain when the
	 * interval changed — the naive `is_scheduled()` guard leaked duplicate
	 * chains during every run. Additive.
	 * 0.45.0: NEW `Portal\Shell\BottomEdge` — one owner for the bottom
	 * corner, so the dock, a sticky CTA and GiGi never stack. Additive.
	 * 0.45.1: the marketing footer meets WCAG AA, unsubscribe link included.
	 * 0.45.2: the marketing address could actually be saved on a Booking
	 * site (a settings group another plugin owns is write-only through its
	 * allowlist sanitiser); a caller can silence the layout's own footer
	 * note; the platform PHP is pinned so `composer test` runs.
	 * 0.46.0: the 2026-08-25 audit batch — thirteen findings, no API
	 * change. 🚨 `Support\ClientIp` reads a trusted proxy's X-Forwarded-For
	 * from the RIGHT (the leftmost entry is client-written, so every rate
	 * limiter keyed on `bucket()` was spoofable). 🚨 A push endpoint may only
	 * point at a browser vendor's push service (`Pwa\Push\Subscriptions`
	 * allowlist, filterable) and is posted via `wp_safe_remote_post()` — it
	 * was an authenticated blind SSRF. `JobRunner::cancel()`/`is_scheduled()`
	 * match the envelope `enqueue()` wrote and treat no args as ANY; the retry
	 * wrapper forwards every arg. `DeadLetterLog` is bounded at `MAX_ROWS`.
	 * The push send-now fallback is reachable. An `offer()` after
	 * `plugins_loaded` boots at once. A consumed magic-link marker holds its
	 * mint time and survives `purge_horizon()`. The `is_member_surface`
	 * filter can add, never un-tick. A placed nav-menu section resolves
	 * against everything placeable in wp-admin. The marketing footer's
	 * strings are on core's text domain. Palette/kit values cannot escape
	 * the `:root{}` block; feed hrefs are `esc_url_raw()`'d. And
	 * `gather_grove/portal_shell_ready` is finally FIRED (see boot()).
	 * 0.46.1: docs-only — the wp.org compliance standard learned Rounds 10–12
	 * (change the shape, don't re-argue it; Plugin Check on the built zip is a
	 * hard step); `_worktrees/` ignored. No code change.
	 * 0.47.0: 🚨 wp-admin no longer inherits the studio's FRONT-END palette.
	 * The shell emitted `StyleBridge::inline_css()` at `:root` inside admin, so
	 * on the suite's first dark-brand studio the admin `<h1>` rendered at
	 * **1.01:1** and every secondary button at **2.30:1** — `admin-chrome.css`
	 * was reading `--gg-color-text` / `-surface` for a ground that is WP's and
	 * permanently light. NEW `StyleBridge::admin_css()`/`admin_vars()` drop the
	 * substrate tokens outright and clamp the identity hues that do cross with
	 * NEW `ensure_contrast()` (backed by real WCAG `contrast_ratio()` +
	 * `relative_luminance()` — the first contrast ASSERTION in core; everything
	 * else here is a shade heuristic, which is why this shipped fine on light
	 * brands and inverted on the first dark one). `admin-chrome.css` + the shell
	 * sheet consume a new `--gg-admin-*` layer whose substrate is a constant, so
	 * no plugin can push a front-end ground into admin chrome again. Also fixes
	 * the shell card CTAs silently losing a specificity fight to the generic
	 * secondary-button rule. Emission is unconditional — an unbranded studio
	 * gets the guarded default, which is what makes admin correct out of the
	 * box. ⚠ Front-end emission is deliberately UNCHANGED. Additive.
	 * 0.47.1: the 0.47.0 accent defaults were order-dependent. They sat in a
	 * `:root` rule in admin-chrome.css, which only lands before StyleBridge's
	 * inline block when a consumer attaches that block to `gg-admin-shell`;
	 * Communities attaches it to its own earlier handle, so the defaults won
	 * the cascade and pinned that studio to forest green on the very screens
	 * 0.47.0 set out to fix. The accents now carry their fallback inline at
	 * each use site (`var(--gg-admin-accent, #254032)`), which cannot lose a
	 * source-order race. The substrate stays a `body.gg-admin` rule — it must
	 * WIN that race rather than sit out of it. CSS-only.
	 * 0.47.2: `admin_vars()` now RESETS the substrate tokens to WP's own admin
	 * chrome instead of merely withholding them. Withholding stops core
	 * leaking but cannot undo a leak a sibling already caused, and one does:
	 * Companion's `TokensEnqueue` inlines the whole front-end palette on EVERY
	 * wp-admin screen (unscoped `admin_enqueue_scripts`), so `--gg-color-text`
	 * is already cream at `:root` before a GG screen renders. Re-pointing the
	 * same names at `#1d2327`/`#f0f0f1`/`#fff`/… makes the emission corrective
	 * rather than merely polite, for any sibling CSS still reading the
	 * front-end token names on an admin screen. Additive.
	 * 0.47.3: `admin_css()` emits at `body.wp-admin`, not `:root`. At `:root`
	 * the reset only won by source order and on a real site it LOST: Companion
	 * emits the front-end palette at `:root` from its own handle, printed
	 * later, so `--gg-admin-accent` applied (Companion sets no such token)
	 * while `--gg-color-text` stayed cream — a half-applied fix, worse than an
	 * obvious one, and it still measured 1.01:1 on Booking's dashboard. (0,1,1)
	 * beats every `:root` regardless of order; custom properties inherit, so
	 * everything inside <body> still resolves them. CSS-only.
	 * 0.47.4: the contrast guard clamped against pure white, but the suite lays
	 * `--gg-color-text-inverse` (#fefaf7, a warm off-white) on an accent FILL —
	 * so Booking's "Create studio pages" button shipped at **4.47:1** while the
	 * guard believed it had bought 4.64. Clamping against #fefaf7 instead
	 * covers both roles the accent plays, since clearing 4.5 on the darker
	 * ground clears it on white too. Tribal Vision's accent moves
	 * #5f797f → #576f75.
	 * 0.55.0: Email\Layout accepts `preview_text` — the mail-list snippet, when it
	 * should differ from the subject. Until now the hidden preview div was
	 * filled with the subject itself, so every email spent its second line in a
	 * mail list repeating its first. Pulse had collected a preheader per email
	 * since 0.25.0, stored it and carried it the length of the send pipeline;
	 * with no key here to hand it to, it was dropped at the final wrap. A studio
	 * typed a preheader, watched it save, and it reached nobody. Blank falls
	 * back to the subject rather than rendering nothing — an empty snippet is
	 * filled by the client from the first body text, which is the studio's own
	 * header markup.
	 * 0.63.0: the Wording screen — the "future settings screen" the Vocabulary
	 * docblock had promised since 0.20.0 (`docs/vocabulary-spec-draft.md` §7).
	 * NEW `Vocabulary\WordingPage` + `Vocabulary\WordingStore`: every term a
	 * plugin registers, grouped by plugin, singular + plural (the inherited
	 * value as the placeholder), phrase-pack picker, "keep my capitals", a
	 * live "reads as" preview and a per-field reset. Under Gather Grove when
	 * the shell builds its parent, else WordPress Settings (filterable).
	 * `manage_options` OR `gg_manage_settings`; saves through admin-post, not
	 * options.php, so the second cap actually works. 🔑 Wired from bootstrap,
	 * so N plugins vendoring core still give ONE screen.
	 * `Vocabulary` gains, all additive: `register()` accepts `description` +
	 * `keep_case`; NEW `register_sentences()` / `sentences()` / `sentence()`
	 * (longer editable copy such as an email tip block, stored in
	 * `gg_vocabulary_sentences`, extendable through
	 * `gather_grove/vocabulary/sentences`); NEW `in_sentence()` — the
	 * mid-sentence form ("your first session") — beside the title-form
	 * `singular()`/`plural()`, with an explicit per-term re-casing ("Zoom
	 * room", never "zoom room") from `register()` or the screen, and
	 * `article()` / `with_article()` ("an hour") with an a/an override;
	 * plus `inherited()`, `fallback()`, `sentence_fallback()`,
	 * `keeps_case()`, `same_word()`, `title_form()`, `sentence_form()`,
	 * `guess_article()`. Storage stays compatible: the existing
	 * `{key}_singular|_plural|_pack` keys are read exactly as before.
	 * ⚠ Three behaviour changes a reader can see: a stored singular with no
	 * stored plural now derives its plural from the stored singular (was:
	 * the registered plural, so "Session" sat beside "Classes"); a resolver
	 * that answers only the singular likewise; and a value typed
	 * all-lowercase reads capitalised in title form. `Settings\SettingsManager` gains `group()` and
	 * `replace_group()` (one write for a whole screen). Admin\Shell\Menu gains
	 * `renders_parent()` — the R1 + viewer gates `build()` already applied.
	 * 0.63.1: the Wording screen's save actually runs, and says so. 🚨 In
	 * 0.63.0 "Save wording" threw a TypeError under real WordPress:
	 * `do_action( 'admin_post_…' )` with no args hands a one-arg callback
	 * `''`, and `handle_save( ?callable $finish )` refused it — the unit tests
	 * call the method directly, so they never saw it. The hook now registers
	 * with zero accepted args and the seam takes anything, using it only when
	 * callable. The redirect carries `gg_wording_status` (saved | reset |
	 * expired) and `gg_wording_rejected`, both added to
	 * `removable_query_args` so a refresh never re-shows the notice. NEW
	 * `WordingPage::notices()` renders standard dismissible notices —
	 * success `role="status"`, error `role="alert"` — under a
	 * `wp-header-end` marker: "Wording saved." / "Set back to the default
	 * wording." / "Wording saved, except as noted below." plus an error per
	 * refused mid-sentence form (was a non-dismissible warning), and a
	 * failed nonce (a stale tab) now returns to the screen with "Your wording
	 * was not saved…" instead of WordPress's bare "link expired" page. A
	 * viewer without the capability still gets a 403, now titled and with a
	 * back link. The old `updated` / `reset` / `rejected` args are gone.
	 * NEW `redirect_args()`, `removable_query_args()`, the QUERY_* and
	 * STATUS_* constants.
	 * 0.63.2: the service worker asks WordPress where REST and admin-ajax
	 * live instead of assuming `/wp-json/` and `/wp-admin/admin-ajax.php`
	 * (wp.org, Notion Sync Round 2). 🚨 It was a real bug as well: on a
	 * subdirectory install neither hardcoded path matched, so responses from
	 * both endpoints could reach the static-asset cache. `script()` now
	 * passes the paths in as `GG_REST_PATH` / `GG_AJAX_PATH`. The shell's
	 * `admin_css()` and the dashboard widget's brand CSS go through
	 * `wp_strip_all_tags()` inside the `wp_add_inline_style()` call.
	 * 0.63.3: a dark page gets a legible status palette and dark soft tints
	 * (#161). StyleBridge::dark_surface_rules() now derives success / warning /
	 * error / info / gold / rose / neutral / muted / violet as concrete hex lifted
	 * to >= 4.5:1 against the page, the raised card and their own tint, and mixes
	 * every *-soft (incl. primary-soft / accent-soft) toward the card instead of
	 * #fff. Dark detection also reads the site's gg-brand-* Elementor 4 Variables
	 * (ElementorGlobals::brand_variables(), straight from the kit meta) when the
	 * Brand tab is empty. Light sites and wp-admin output are byte-identical.
	 * 0.64.0: the studio's Brand settings move into core (ADR 0016). NEW
	 * `Brand\Admin\BrandSettingsPage` is Gather Grove → Settings → Brand:
	 * studio name and logo, the palette picker, the Elementor 4 brand
	 * Variables (first-run adopt, edit, re-sync), the --gg-* overrides and
	 * the swatch reference, moved from Booking with storage untouched (same
	 * options, settings group, AJAX actions and nonce; no migration). NEW
	 * `Brand\ElementorVariables`, Booking's Variables bridge, unchanged.
	 * The sanitisers MERGE over the stored value: a key left out of a save is
	 * kept, a blank one is cleared, and another screen's key survives only
	 * when `gather_grove/brand/sanitize_extra_key` claims it — so Booking's
	 * chart color and this screen can share `gather_grove_branding` without
	 * either being silently write-only. Access is the meta capability
	 * `gather_grove_manage_brand` (manage_options or gg_manage_settings,
	 * filterable). Everything stands down while an older Booking still ships
	 * `Admin\Settings\BrandSettings`. The Admin Shell gains a third placement,
	 * `settings` (Contract::PLACEMENT_SETTINGS): a tab-only core module with
	 * no menu_callback that R1 does not count (Registry::plugins()), so a
	 * Booking-only site keeps its own menu. With no parent menu, the Settings
	 * page moves to Settings → Gather Grove (same slug; filter
	 * `gather_grove/admin_shell/settings_fallback_parent`) while a `settings`
	 * tab is registered. Settings tabs now sort by `order`; Integrations lists
	 * plugins only.
	 * 0.64.3: "Last report received" per stream (ADR 0017 spec §5.7). The
	 * webhook receiver remembers the latest report per stream on the
	 * connection (`last_reports`, via `Connection::note_report()`: at most one
	 * write a minute per stream, but always when a report is owed for a send).
	 * The Email delivery card shows "Last report: Delivered, 3 minutes ago"
	 * under each stream, and `Health` raises the menu count when site mail
	 * went out more than 30 minutes ago with no report back — the failure a
	 * webhook's configuration cannot show.
	 * 0.64.2: Gather Grove → Settings → Email delivery (ADR 0017 step 5). NEW
	 * `Mail\Admin\EmailDeliveryPage`, a core-owned `settings` tab (id
	 * `email-delivery`, meta cap `gather_grove_manage_email_delivery` =
	 * manage_options by default, filter `gather_grove/mail/capabilities`):
	 * connect the Postmark key, register the domain with a Live? column per
	 * DNS record, the sender, the test send, delivery-report health per
	 * stream with Repair, and the switch that sends all site email through
	 * the provider (refused while a plugin replaces wp_mail()). NEW
	 * `Mail\Onboarding` (Pulse's setup rules: key checked before stored,
	 * .local/.test refused, only an OFF-domain test finishes setup; webhooks
	 * registered as soon as a key is saved) and `Mail\Health`. The Admin
	 * Shell gains an optional module field `attention` (callable → int): the
	 * sum over modules the viewer can open puts WordPress's count bubble on
	 * the Gather Grove menu, on Settings and on the module's tab, or on
	 * Settings → Gather Grove on a single-plugin site (contract §3.3).
	 * 0.64.1: one email delivery connection for the suite (ADR 0017, steps
	 * 1–4; the first three already sit inside the 0.64.0 tree, unused).
	 * NEW `Security\CredentialVault` — Pulse's (itself Companion's) encrypt-
	 * then-MAC vault, construction unchanged, now namespaced by owner: the
	 * owner picks the option (`gather_grove_vault_{owner}`) and is part of the
	 * HKDF context, so one owner cannot decrypt another's blobs. NEW
	 * `Mail\Connection` (Pulse's TransportSettings state machine, in
	 * `gather_grove_mail_connection`, key in the vault's `mail` owner),
	 * `Mail\Provider\PostmarkProvider` + `ProviderClient`/`WpHttpClient`/
	 * `MessageHeaders`, `Mail\Dns\*`, `Mail\ProviderRegistry` (Postmark only
	 * until P2). NEW `Mail\Webhooks\Receiver` at
	 * `gather-grove/core/v1/mail/webhook/{provider}?token=` — Pulse's Postmark
	 * normaliser moved verbatim into `PostmarkEvents`, each listener on
	 * `gather_grove/mail/event` called in its own try/catch, always 200 once
	 * authenticated; `PostmarkWebhooks::ensure()` creates or re-points core's
	 * webhook per stream and never touches anyone else's. NEW `Mail\Router`
	 * on `pre_wp_mail`: every wp_mail() through the provider, but ONLY when
	 * the connection is verified AND routing is switched on (off everywhere
	 * today). A bad key falls back to WordPress; a provider refusal is loud
	 * (wp_mail_failed) and never re-sent through server mail. wp_mail_from /
	 * _from_name run with WordPress's own defaults so Booking's sender filter
	 * still wins. NEW `Mail\MailerDetector` names FluentSMTP, WP Mail SMTP,
	 * Post SMTP and Easy WP SMTP, and reports a replaced wp_mail(). Nothing
	 * sends, receives or registers anything until the Email delivery card
	 * (step 5) connects a provider.
	 * 0.62.0: the marketing footer's closing sentence stops assuming the site
	 * is a studio. 🚨 "Class reminders and booking confirmations are separate
	 * and will keep arriving" was hardcoded, and on 2026-09-17 it went out
	 * from an audio-plugin company to its beta testers. Email\MarketingFooter
	 * gains `SETTING_NOTE` (`marketing.receiving_note` — the site's own words,
	 * plain text, 300 characters, NOT run through gettext), `note()`,
	 * `custom_note()`, `default_note()`, `clean_note()` and `preview()`. Empty
	 * means "the default", never "no sentence"; the default mentions classes
	 * and bookings only where Booking is active
	 * (`gather_grove/email/marketing_footer_mentions_classes` overrides), and
	 * is otherwise "Account and purchase emails are separate…". ⚠ The
	 * Unsubscribe link, sender name and address are not editable and are
	 * byte-identical whatever the sentence says. `render()`'s signature,
	 * output shape and `gather_grove/email/marketing_footer` filter are
	 * unchanged; Pulse 0.64.0 carries the field that edits it.
	 * 0.61.0: two seams for Pulse's listeners arc (L1, email engagement on
	 * the activity stream). Activity\LastActivity no longer stamps recency
	 * for a payload carrying `context.passive = true`, and exposes
	 * `gather_grove/activity/stamps_recency` to override either way. 🚨 The
	 * stamp had no kind filter at all: an email OPEN — fired by Apple Mail
	 * prefetching a pixel — would have marked a lapsed member active and hidden
	 * them from the win-back the stamp feeds. Consent\UnsubscribeLink gains
	 * `VAR_SOURCE` (`gg_unsub_from`, `<kind>:<id>`) and `url()` a fourth
	 * `$source` argument, threaded through Email\MarketingFooter::render() and
	 * headers(), so the plugin rendering the unsubscribe page can attribute the
	 * opt-out to the email it came from. ⚠ Deliberately outside the signature:
	 * it decides which report gets the row, never whether the link acts.
	 * 0.60.0: the email layout stops hard-coding leading. Email\Styles gains
	 * `base_line_height` (hundredths — 170 is 1.7, the literal it replaces)
	 * and `base_paragraph_gap`, with `clamp_line_height()`,
	 * `clamp_paragraph_gap()` and `line_height_css()`. 🚨 The gap is the
	 * interesting one: the `<p>` inside the body cell carried NO margin at
	 * all, so every client applied its own — browsers 1em, the Word engine
	 * something else — and the same newsletter had different rhythm in each.
	 * That was an undefined value, not a customisable one. The one <style>
	 * block now sets `.gg-body p`, deliberately WITHOUT `!important` so a
	 * consumer that inlines the margin for Outlook still wins in browsers.
	 * ⚠ `clamp_paragraph_gap()` is NOT shaped like `clamp_width()`: 0 is a
	 * studio asking for butted paragraphs, and only a non-numeric is unset.
	 * 0.59.0: `Brand\Swatches::html()` gains a compact mode — the site's own
	 * colours inline and the whole library behind a "More colours" popover
	 * (`components/swatches.js` / `.css`). Ten colours times three rows of
	 * dots had made Pulse's Sending tab a scroll; the brand is what a studio
	 * reaches for, and it is now one glance away with the rest one click away.
	 * 0.58.0: `.gg-hide-desktop`, the mirror of 0.57.0 — hidden outside the
	 * phone query, shown inside it.
	 * 0.57.0: the email media query gains `.gg-hide-mobile` — a block a studio
	 * marked "hide on phones" is not drawn below 600px. Only a media query can
	 * say this and the one <style> block is core's, so the class lives here;
	 * Pulse's builder puts it on a block's row. Clients that drop <style> show
	 * the block, which is the honest failure.
	 * 0.56.0: the email layout learns five words. Email\Styles gains
	 * `content_width` (480–800, clamped), `logo_height`, `header_layout`
	 * (logo / name / stacked / row, either way round), `header_align` and
	 * `web_font_family`; the default `font_family` becomes Georgia. Layout
	 * honours all five and gains `body_flush`, which drops the body cell's
	 * horizontal padding so a consumer's own rows can carry the gutter as
	 * `.gg-gutter` — or leave it off and reach the card's edge, which nothing
	 * below the header could do before. Brand\ElementorGlobals::typography()
	 * reads the kit's families as VALUES, the counterpart of colors(): the
	 * `--e-global-typography-*` bridge was CSS-only, which is why "the
	 * Elementor global fonts do not work in the emails". Brand\Swatches plus
	 * `components/swatches.css` / `.js` — Booking's earth-tone list, the four
	 * palettes and the site's Elementor colours as one swatch row any colour
	 * field can wear. Every default is the literal it replaces.
	 * 0.54.0: the admin sweep actually paints a checked checkbox. It set
	 * `accent-color`, which WP's `-webkit-appearance: none` makes inert, and
	 * `:checked::before { color }`, which stopped applying in WP 5.7 when the
	 * checkmark became a white SVG `content: url()` rather than a font glyph.
	 * So every GG screen has drawn checked boxes and radios in WordPress blue
	 * since the sweep landed — a purely visual failure, which is the one kind
	 * nothing in the build catches. Overrides forms.css's `background` /
	 * `border-color` directly rather than re-pointing `--wp-admin-theme-color`,
	 * which also drives the admin menu and the user's own colour scheme. The
	 * white tick stays legible because `admin_vars()` already clamps the accent
	 * to ratio( accent, #fff ) >= 4.5 and contrast is symmetric — measured 8.7:1
	 * on a terracotta studio.
	 * 0.53.0: `Brand\StyleBridge::admin_vars()` gains tier 2 — the site's own
	 * palette, read server-side from the Elementor kit (filter
	 * `gather_grove/brand/site_palette`) for the identity hues the Brand tab
	 * left unset. Elementor prints `--e-global-*` on the front end only, so
	 * in wp-admin the admin accent fell straight from the Brand tab to the
	 * Grove default: HVIA's shell and Pulse screens were green beside
	 * Booking's coral. Substrate stays WP's; a set Brand value still wins.
	 * 0.52.0: Email\Layout gains `before_card_html` — a slot ABOVE the card,
	 * outside every studio-controlled surface. A test send's note was rendered
	 * as body content, so it landed under the studio's header inside their card
	 * and read as the first paragraph of the newsletter, which defeats showing
	 * somebody a test at all.
	 * 0.51.0: Email\Styles gains `card_surface_color`. The card's paint was a
	 * literal in the layout template, so a dark-mode render inverted every
	 * block and left the card white behind them. Defaults to the literal it
	 * replaces, so nothing already sent changes.
	 * 0.50.0: Brand\StudioLogo — the studio logo is readable by every plugin,
	 * not just the one that wrote it. Booking resolved it privately, so
	 * Layout drew a logo in a booking confirmation and nothing in a Pulse
	 * broadcast. ⚠ Worse than missing: `studio_logo_url` was not in
	 * Styles::DEFAULTS, and resolve() emits only the keys named there — so a
	 * caller passing it through watched it vanish. It is a first-class key now.
	 * 0.49.0: Email\Layout gains a header SLOT — `banner_html` renders
	 * full-bleed in place of the default band, `hide_header` removes it
	 * outright. The header row spans the card edge to edge while the body cell
	 * carries 40px of padding, so a block can never be full-bleed from where it
	 * sits; a studio who wanted her own header art got it inset by 40px under a
	 * green band she could not switch off. Supplying a banner is now what
	 * removes the default one, so the two cannot collide.
	 * 0.48.2: the email media query gains `.gg-stack` / `.gg-card-pad` hooks a
	 * plugin's own content template can opt into. The shell's padding was only
	 * the first layer: a Booking roster nests a detail card, the widths
	 * compound, and a `width:36%` label column left the VALUE ~134px on a
	 * phone — which no amount of shrinking padding fixes. Below 600px a
	 * `.gg-stack` row puts label above value, full width.
	 * 0.48.1: Email\SafeImage picks PNG for a transparent source — 0.48.0
	 * always wrote JPEG, which has no alpha channel, so a studio's transparent
	 * logo went out on a black rectangle. Layout gains a colour-scheme
	 * declaration and one media query (40px of padding left ~278px of text on a
	 * phone). Brand\ElementorGlobals::colors() exposes the kit palette as
	 * VALUES, so email can finally honour the middle tier of the documented
	 * cascade — no email client resolves var(), so a CSS-only bridge meant
	 * every studio without an explicit Brand setting sent Grove-green mail.
	 * 0.48.0: Email\SafeImage — every image in a Gather Grove email is now
	 * guaranteed drawable by classic Outlook, and the header logo finally
	 * states pixel dimensions Outlook honours. Both were live bugs: an
	 * optimiser had made a studio's whole library WebP-canonical (a newsletter
	 * went out with fourteen undrawable images), and Layout's logo carried only
	 * `max-height`/`max-width`, which the Word engine ignores — a 300x300 logo
	 * drew 80px tall in browsers and 300px tall in Outlook. Resolved inside
	 * Layout::render() so a consumer cannot forget to.
	 * 0.47.5: Async\DeadLetterLog binds its table name as a `%i` identifier
	 * placeholder in every query (wp.org Round 12 — the vendored copy was the
	 * last six PreparedSQL findings on Booking's shipped tree). No behaviour
	 * change.
	 * 0.64.4: Bundled Action Scheduler 4.0.0 → 4.2.0 (the current release: atomic
	 *         unique-action inserts, an escaped admin notice, the 4.1.0
	 *         object-injection guard on stored schedules). 🚨 AS 4.2.0 requires
	 *         WordPress 6.9, so every consumer that re-vendors this copy raises
	 *         its "Requires at least" to 6.9 in the same release — the same
	 *         lockstep the 4.0.0 bump (0.17.0, WP 6.8) needed. WordPress.org
	 *         reviewers flag a bundled library behind its latest release.
	 * 0.64.5: The Gather Grove menus stay together in the sidebar
	 *         (`Admin\Shell\MenuOrder`, on `menu_order` at priority 5). Each
	 *         plugin registers its own top-level position (Booking and Forms
	 *         at 30, Courses 31, Pulse 58, …), so on a site with other plugins
	 *         (WooCommerce, Elementor) the suite was scattered. The block keeps
	 *         a fixed order and sits where the first Gather Grove item was;
	 *         a menu-editor plugin still has the last word. Carries AS 4.2.0
	 *         from 0.64.4, so the WP 6.9 floor applies to any consumer.
	 * 0.64.6: `MenuOrder` registers `custom_menu_order` with a closure instead of
	 *         `'__return_true'`, which a consumer's unit-test stubs reject as not
	 *         callable. No behaviour change on a real site.
	 * 0.65.0: Security hardening on by default for every GG site.
	 *         `Security\UserEnumeration`: logged-out visitors no longer get
	 *         the account list — `/wp/v2/users` answers 401, `?author=N`
	 *         goes home, the core users sitemap is dropped (signed-in
	 *         editors are untouched). `Security\LoginThrottle`: after 10
	 *         failed logins from one address in 15 minutes, WordPress's own
	 *         login (wp-login.php, XML-RPC, wp_signon) refuses that address
	 *         until the window ends. Found on chakrabreathing.org: Tor exit
	 *         nodes read the owner's login names off `/wp/v2/users`
	 *         (2026-09-26). Opt-outs: `gather_grove/security/hide_user_list`,
	 *         `gather_grove/security/throttle_logins`. `Support\ClientIp`
	 *         now recognises Cloudflare by itself: a request arriving FROM a
	 *         Cloudflare edge range is attributed to its `CF-Connecting-IP`
	 *         (a forged header from a direct client is still ignored), so
	 *         orange-cloud studios get per-visitor limits with no setup.
	 *         Ranges: `gather_grove/cloudflare_ip_ranges`.
	 * 0.65.1: Sharper email images. `Email\SafeImage` makes its email copy
	 *         1200px wide (twice the 600px card; was 1040), at JPEG quality
	 *         90 (was 82) with full colour detail (4:4:4) on Imagick, which
	 *         removes the ringing around lettering in Canva-style graphics.
	 *         It now also bounds a PNG/JPEG attachment wider than 1200px
	 *         instead of mailing the full-size original. New cache key and
	 *         filename (`-ggemail-1200`), so every image is re-made once on
	 *         its next render under a new URL. Found on Inspire Roots'
	 *         newsletters (2026-09-27).
	 * 0.66.0: The message registry (`Messages\MessageRegistry`) — Pulse
	 *         "Promote This" phase 1 foundations. Plugins declare the emails
	 *         they send (`register()`, kind marketing|operational) inside the
	 *         lazy `gather_grove/messages/register` action; a plugin that can
	 *         send another's message COVERS it with an `is_active` callback,
	 *         and while that answers true the owner stays quiet
	 *         (`is_covered()`), so Booking's no-show follow-up and Pulse's
	 *         no-show automation never both go out. A studio can hand a
	 *         message back to its owner (`gather_grove_messages_handback`).
	 *         Plus the suite-wide marketing frequency seam:
	 *         `marketing_allowed()` (filter, default true) and
	 *         `report_marketing_sent()` (action), answered by Pulse when
	 *         active. See bundle-handshakes §2.16.
	 * 0.67.0: The Promotable registry (`Promotable\PromotableRegistry`) —
	 *         Pulse "Promote This" phase 2. An owner (Booking) registers a
	 *         `Promotable` provider per item type (`booking.class`) inside the
	 *         lazy `gather_grove/promotable/register` action: item facts as a
	 *         readonly `PromotableItem` (series | recurring | event; a
	 *         drop-in class promotes ONE chosen occurrence), occurrences,
	 *         registrations incl. household, audiences, participants and
	 *         discount codes (`PromotableDiscounts`). The promoter (Pulse)
	 *         announces itself with `set_promoter()` and answers the owner
	 *         over filters: `can_promote()` (default false), `promote_url()`,
	 *         `promotion_for()` / `promotions_for()` (batch). Owners fire
	 *         `changed()` when dates, price, status or seats move. See
	 *         bundle-handshakes §2.17.
	 * 0.68.0: Promote This phase 3 — results. Two OPTIONAL interfaces,
	 *         detected with `instanceof` (never methods added to the 0.67
	 *         ones, which newest-wins loading would fatal):
	 *         `Promotable\PromotableResults` (the provider lists an item's
	 *         registrations since a time: ref, status, seats, user_ids, net
	 *         amount, paid_with, discount_id — keyset-paged) and
	 *         `Promotable\PromotableDiscountUpdates` (move a code's expiry).
	 *         `PromotableRegistry::results()`, `registrations()` (sanitised
	 *         rows; null — not [] — when it cannot read) and
	 *         `discount_updates()`. `promotion_for()` documents the results
	 *         keys (reached, signups, signups_reached, revenue_label,
	 *         code_uses). `MessageRegistry`: optional `is_enabled` callable
	 *         at register() + `is_enabled()` (?bool), and
	 *         `marketing_paused()` over `gather_grove/messages/marketing_paused`
	 *         (default false). See bundle-handshakes §2.16 / §2.17.
	 * 0.69.0: Pulse → Messages — one control room for every email.
	 *         `MessageRegistry::register()` gains `group` / `topic` /
	 *         `audience` (members|staff), defaulted, in `all()` / `get()`.
	 *         OPTIONAL `Messages\ManageableMessages` (one per owning plugin:
	 *         describe, set_enabled, template, save_template, reset_template,
	 *         preview, send_test — writes land in the OWNER's own option) +
	 *         `manage()` / `manager()` / `set_manager_ui()` / `managed_url()`
	 *         (throw-safe) and `ACTION_CHANGED`. `Messages\EditLog` (last 10
	 *         edits per key, non-autoloaded, one option per plugin).
	 *         `MessageRegistry::tag()` + `Messages\SentTracker`: tagged
	 *         wp_mail() is announced on `ACTION_SENT` after it succeeds; the
	 *         X-GG-Message* lines are stripped on the `wp_mail` filter so they
	 *         never reach a provider or PHPMailer. `Mail\Router` now fires
	 *         `SENT_ACTION` BEFORE `wp_mail_succeeded`. See
	 *         bundle-handshakes §2.16 / §2.18.
	 * 0.70.0: every email has a record. `Messages\SentTracker` announces
	 *         UNTAGGED sends (`MessageRegistry::ACTION_SENT_UNTAGGED`) and
	 *         failures, tagged or not (`ACTION_FAILED`, with the provider's or
	 *         PHPMailer's reason), and catches a send another plugin's
	 *         `pre_wp_mail` callback answered for (`provider` = 'other') on
	 *         `pre_wp_mail` at PHP_INT_MAX. New `Messages\WordPressMail` tags
	 *         WordPress's own emails `wordpress.*` (password reset, new user,
	 *         password/email changed, update and privacy notices, …) through
	 *         their own filters; `types()` gives labels + audience.
	 *         `Mail\Router`'s refusal names its provider in the error data
	 *         (`Router::ERROR_PROVIDER_KEY`). See bundle-handshakes §2.16.
	 *         Also: core is clean under wp.org's scanner (`--ignore-annotations`)
	 *         — the email layout's slots, the Wording notices, the PWA head
	 *         tags (`Pwa\Install::print_tags()`, new) and offline page are
	 *         escaped AT the echo; the service worker's JS body is the one
	 *         baselined finding (`bin/wporg/sniff-baseline.txt`), gated in
	 *         core's CI. The offline page's retry is a link, not `onclick`.
	 * 0.71.0: a key change no longer switches site email off (#193). Live
	 *         incident, Inspire Roots, 2026-09-30: a studio re-saved its
	 *         Postmark key without the setup-only Account token — same server —
	 *         and `Onboarding::save_key()` restarted setup and turned routing
	 *         off, so every `wp_mail()` fell back to the web server's own mail.
	 *         NEW optional `Mail\Provider\KnowsSendingAccount`
	 *         (`sending_account()` → `server:<ID>`, `sending_key()` → the
	 *         Server token alone), implemented by `PostmarkProvider`; kept off
	 *         `Provider` so existing provider classes still load. `save_key()`
	 *         keeps state, records and routing when the new key reaches the
	 *         SAME account (connection field `sending_account`; a pre-#193
	 *         connection is identified with the key it still holds); a
	 *         different or unidentifiable account restarts as before and now
	 *         says site email has fallen back. NEW
	 *         `Onboarding::shed_setup_credentials()` drops the Account token
	 *         once the domain is verified (after a verified domain check, after
	 *         the finishing test send, and once per pre-#193 connection via
	 *         `shed_legacy_setup_credentials()` when the Email delivery card is
	 *         opened) — straight to the vault, never through `save_key()`.
	 *         `check_domain()` without the Account token on a verified domain
	 *         answers verified and asks for the token, never downgrades. The
	 *         card gains "Replace key" (step `replace`), so rotating a key no
	 *         longer means Disconnect.
	 * 0.71.1: the dashboard widget no longer restyles the WordPress Dashboard
	 *         (wp.org review, Communities Round 1). `DashboardWidget::enqueue()`
	 *         dropped tokens.css, the shell sheet and the studio's FRONT-END
	 *         palette (`StyleBridge::inline_css()`, `:root`) on index.php. The
	 *         widget's rules moved to their own sheet,
	 *         `assets/admin/css/gg-dashboard-widget.css` (handle
	 *         `DashboardWidget::STYLE_HANDLE`), every selector under the
	 *         postbox id `#gg_admin_shell_dashboard`; the admin-safe accent
	 *         (`StyleBridge::admin_vars()`) is declared on that id only
	 *         (`DashboardWidget::scoped_accent_css()`). Shell pages unchanged.
	 *         Also for the reviewer's permission_callback scanner (no
	 *         behaviour change): the `/dashboard` route's gate and the mail
	 *         webhook's token gate are inline closures, and `/nonce`'s
	 *         `__return_true` says why it is public.
	 *         And no hand-written `<script>` / `<style>` left in src/ (same
	 *         review: "use wp_enqueue commands"; the zip ships core). The PWA
	 *         install prompt, worker start-up and push control are registered
	 *         files (`gg-pwa-install`, `gg-pwa-worker`, `gg-push-subscribe`,
	 *         under assets/js + assets/css), their per-site values one-line
	 *         `wp_add_inline_script()`s, printed via `wp_print_scripts()` /
	 *         `wp_print_styles()` for standalone documents; the offline page's
	 *         rules ride a source-less `gg-pwa-offline` style handle;
	 *         `Nonce::print_inline_boot()` prints its registered handle. NEW
	 *         `Subscribe::print_control()`; the `*_html()` getters still
	 *         return exactly what the printers print. NEW gate
	 *         `tooling/check-raw-tags.php` (CI + unit suite; email layout
	 *         allowed — an email cannot enqueue).
	 *         And core names no plugin's paid feature or edition (same
	 *         review, Guideline 5 read off the words). ⚠ `Pwa\Push\Notifier`
	 *         no longer listens for Communities' two conversation hooks or
	 *         runs the four `gather_grove/push/*` recipient/sender/url
	 *         filters: NEW `Notifier::register_conversation_source( $hook,
	 *         $resolve, $accepted_args )` — the plugin registers its own hook
	 *         and answers recipient / sender / url; core still composes the
	 *         fixed "%s sent you a message" push (empty body, per-sender tag),
	 *         and NEW `Notifier::conversation_message()` is that one shape.
	 *         Communities registers its sources itself (same release). NEW
	 *         gate `tooling/check-free-vocabulary.php` (CI + unit suite; same
	 *         terms as Communities' gate; the one provider-contract directory
	 *         is excluded because every --org build deletes it).
	 * 0.71.2: tooling only, no runtime change. `tooling/check-raw-tags.php`
	 *         reads a plugin's own exceptions from
	 *         `bin/wporg/raw-tags-allowed.txt` (`path | reason`, reason
	 *         required; a line whose file no longer carries a tag fails), so
	 *         a plugin with one genuine non-page document (Companion's PDF
	 *         stylesheet) can run the gate in CI. StyleBridge's admin-reset
	 *         comment now says Companion scoped its palette in 1.0.3.
	 * 0.72.0: NEW payload `Interactive` (courses-interactive spec Part 1,
	 *         P1a + P1b). Live, scripted widgets authors pick and configure
	 *         and never paste: `WidgetRegistry` (filled on
	 *         `gather_grove/interactive/register`; handles, never code),
	 *         `OptionSchema` + `Config` (number/select/bool/text/html/note/
	 *         list/attachment/items, 32 KB cap), `Renderer` (config in a
	 *         `data-gg-config` attribute, never a script tag; media resolved
	 *         server-side), the `gg-interactive` runtime (`window
	 *         .ggInteractive`: define, one shared AudioContext, tokens,
	 *         complete, state), the `[gather_grove_interactive]` shortcode,
	 *         and a per-member progress store (`StateStore`, table
	 *         `gg_core_widget_state` created on first write; `StateRest`
	 *         `gather-grove/core/v1/widget-state` with HMAC-signed contexts;
	 *         privacy exporter + eraser). Four built-in widgets:
	 *         `gg/flashcards`, `gg/hotspots`, `gg/compare`, `gg/steps`.
	 *         Tier-neutral; nothing loads on a page with no widget. Additive.
	 * 0.73.0: Interactive P3 surfaces (spec §7.2). The Elementor widget
	 *         **Interactive** (`gg_interactive`, in the `gather-grove`
	 *         category, with controls generated from each widget's options
	 *         via `ControlMap`), the block-editor block
	 *         `gather-grove/interactive` (server-rendered, with a settings
	 *         form generated from the schema and a live canvas preview, no
	 *         build step), `PreviewRest` (`POST interactive/preview`,
	 *         `edit_posts`), `Assets::enqueue_all()` for editing surfaces,
	 *         `Renderer::allowed_html()` for `wp_kses` echoes, and the runtime
	 *         mounting widgets on Elementor's `element_ready`. Additive.
	 * 0.74.0: NEW payload `Player` (courses-interactive spec Part 3): the
	 *         audio and video player moved out of Courses so any plugin or
	 *         page gets it. `Player\Renderer` (Courses' render_embed, same
	 *         markup), `MediaUrl` (direct file vs provider), `gg-player.js`
	 *         and `gg-player.css` (the control strip, speed, keyboard,
	 *         fullscreen, rate preference; it announces `gg:player:mount` so
	 *         a host can layer its own behaviour, as Courses does for
	 *         lessons), `[gather_grove_video]` / `[gather_grove_audio]`, and
	 *         the Elementor Video Player / Audio Player widgets under their
	 *         Courses names and control ids, registered only while
	 *         `gather_grove/player/elementor_widgets` is true. The
	 *         interactive runtime now also mounts widgets inserted after the
	 *         first scan (a MutationObserver; Elementor's init is a jQuery
	 *         event `addEventListener` never hears). Additive.
	 * 0.74.1: `gg-player.css` gives every design token it reads a fallback
	 *         (tokens.css's own defaults), so the player keeps its round
	 *         buttons and spacing on a surface that never loads tokens.css.
	 *         Found on a Communities space page: --gg-radius-pill was
	 *         undefined and the control strip went square. Not loading
	 *         tokens.css from the player on purpose: a later copy at :root
	 *         could override a plugin's studio-brand variables. CSS only.
	 * 0.75.0: Every channel of a send has a record (bundle-handshakes §2.16
	 *         step 10). `MessageRegistry::report_delivery()` fires the new
	 *         `ACTION_DELIVERY` (`gather_grove/messages/delivery`) for what
	 *         `wp_mail()` never sees — an account notice written / read /
	 *         dismissed, a channel deliberately skipped and why (`SKIP_*`
	 *         slugs), a future SMS. `tag()` takes a `group`
	 *         (`new_send_group()`, header `X-GG-Message-Group`, stripped like
	 *         the rest) and `SentTracker` announces it as `send_group` on
	 *         ACTION_SENT / ACTION_FAILED, which also gain `channel` ('email'),
	 *         so a log can fold an email and its account notice into one
	 *         row. Additive: new keys at the end of the payload.
	 * 0.75.1: the Admin Shell buffers every `dashboard_panel` call
	 *         (`Contract::call_dashboard_panel()`, used by the REST feed and
	 *         the Dashboard page). A callback that prints instead of
	 *         returning its array no longer leaks HTML into the widget's JSON
	 *         or onto the Dashboard page; the output is discarded and reported
	 *         through `_doing_it_wrong()`. Defensive only — Communities 1.77.1
	 *         and Pulse 0.77.1 fix the two modules that printed.
	 * 0.76.0: NEW payload `Reports` — the Reports hub frame (ADR 0018 phase
	 *         2, `reports-hub-spec-draft.md`). Core owns the frame; each
	 *         plugin owns its numbers. A module adds an optional
	 *         `report_sections` callable to its shell registration (lazy,
	 *         like `dashboard_panel`); `Reports\Sections` validates each
	 *         section against contract 1 and logs and drops a bad one.
	 *         `Query` (immutable, UTC bounds) over `DateRange` (Booking's 12
	 *         presets, named comparison periods, DST-safe day arithmetic),
	 *         `LocationContext` (switcher from two locations), per-section
	 *         `Cache` (5 minutes, query-hash keyed, `per_viewer` never cached,
	 *         `gather_grove/reports/flush`), `Rest` (`gather-grove/core/v1/
	 *         reports/groups` + `/sections/{id}`), `Export` (CSV via
	 *         admin-post through `Csv`, Booking's formula guard moved here),
	 *         `gg_view_reports` granted to `manage_options`, and the hub page
	 *         `page=gg-reports` — Gather Grove → Reports after Dashboard when
	 *         the parent renders and a module declares sections, or hosted by
	 *         a plugin through `Hub::render( [ 'module' => … ] )`. Chart.js
	 *         4.5.1 moves from Booking to `assets/js/vendor/` behind the
	 *         `gg-chart` wrapper; `gg-reports` loads below-the-fold sections
	 *         single-flight. Free in every build. Additive.
	 * 0.76.1: wp.org Communities Round 2. Every `window.x = {json};` inline
	 *         config encodes with `JSON_HEX_TAG | JSON_HEX_AMP`, so a value
	 *         holding a closing script tag cannot end the script block
	 *         (Player, Interactive, PWA worker, Push, Reports). NEW
	 *         `Portal\Shell\Bar::STYLE_HANDLE` + `register_style()`: the
	 *         strip's CSS as `assets/css/gg-portal-bar.css`, so a host enqueues
	 *         a file instead of passing generated CSS to
	 *         `wp_add_inline_style()`. `Bar::styles()` stays for older hosts.
	 *         Additive.
	 * 0.76.2: Reports hub polish. The metric "?" tooltip opens ABOVE its
	 *         button, in its own `gg-reports-help-wrap`, and flips to anchor
	 *         on its right edge near the viewport's edge; it used to drop
	 *         down over the value it explains. A metric with no value shows
	 *         one calm line (its new optional `empty` text, else "Nothing in
	 *         this range") instead of an em-dash value with a second em-dash
	 *         delta under it. Two more optional, additive keys: a metric item's
	 *         `compare => false` (a count "as of today" has no comparison
	 *         period, so no delta line) and a string `day_zero` (the section's
	 *         own welcome sentence). Contract 1 unchanged. Fixes a fatal on
	 *         Gather Grove → Reports: WordPress calls a page callback with
	 *         `''`, and `Hub::render()` typed its argument `array`. And on a
	 *         site with plain permalinks every lazily loaded section 404'd:
	 *         `gg-reports.js` appended `?range=…` to a `rest_url()` that
	 *         already carries `?rest_route=`; it joins with `&` now.
	 *         Also additive: list `row_actions` (a callable run at render,
	 *         per-action capability, escaped buttons or links) with row
	 *         `meta`; table/list `export_order` and row `csv` (a cell's CSV value when
	 *         the screen shows a formatted one); and a delta never draws a
	 *         lone em-dash — nothing to compare draws no line, an unchanged
	 *         value reads "Same as April", a zero baseline "No earlier data".
	 * 0.77.0: Team (team-and-roles spec T1+T2). NEW `Admin\Team\`: Gather
	 *         Grove → Team lists everyone holding a staff role, each with
	 *         role CHECKBOXES diffed into add_role()/remove_role() (never
	 *         set_role(); other plugins' roles shown read-only and never
	 *         touched), plus "Add a team member" for an existing account.
	 *         Roles come from the new `gather_grove/team/assignable_roles`
	 *         filter; one that can administer the site is never offered. A
	 *         site administrator's row is read-only; the last person who can
	 *         manage the team keeps it; every change fires
	 *         `gather_grove/activity` kind `team.role_changed` (passive). NEW
	 *         capability `gg_manage_team` for administrator + gg_admin,
	 *         granted once per role the first time it exists. With no Gather
	 *         Grove parent menu (one plugin) Team sits under Users. Additive.
	 * 0.78.0: `Portal\Shell\Contract::ROLE_STAFF` (`staff`) — a third viewer
	 *         hat for studio staff who do not teach (Booking's Front Desk).
	 *         The host still answers ONE hat, most specific first: instructor
	 *         beats staff beats member, so a teacher at the desk keeps every
	 *         instructor section. `VALID_ROLES` gains it (Sections::role() and
	 *         Tabs::for_role() accept it); the nav-menu picker now merges
	 *         every valid role, so "Front Desk" can be placed in a menu.
	 *         Additive: nothing scopes a section to `=== member`.
	 * 0.80.0: `Identity\AccountKind` — ONE answer to "is this account staff?"
	 *         (`of()` → member | staff | site_admin, `is_staff()`, `is_member()`,
	 *         pure `classify()`). Folds the suite's four disagreeing rules into
	 *         one: manage_options → site_admin; any STAFF_CAPS or STAFF_ROLES
	 *         (every Gather Grove role but Client) → staff; any capability not
	 *         registered through `gather_grove/member/member_capabilities` →
	 *         staff (fail-closed); the existing `gather_grove/member/is_staff_account`
	 *         filter can only add staff. `WpAccountDirectory::is_staff()` (the
	 *         email-change guard) now asks it. Member lifecycle spec §3.6.
	 *         And `Identity\Names`: `split()` a typed name (first word / the
	 *         rest; "Last, First" with a comma), `display()` a name that is
	 *         never an email ("New member" when there is none),
	 *         `search_user_ids()` over first name, last name, "First Last" and
	 *         "Last, First" (spec §3.7). Additive.
	 * 0.79.0: `Identity\EmailChange` — ONE path for a member's login-email
	 *         change and ONE event for every plugin
	 *         (docs/member-email-change-spec.md, phase 1). `apply( $user_id,
	 *         $new, [actor_role, source, notify] )` validates (format, taken,
	 *         a staff account is never changed by a member or the desk,
	 *         filter `gather_grove/member/email_change_allowed` for a plugin's
	 *         own records), saves the account WITHOUT WordPress's own notice,
	 *         writes one `gg_core_email_changes` audit row (lazy table), sends
	 *         `Identity\EmailChangeNotice` to the OLD and the NEW address
	 *         (security mail; studio name + styles via the `gather_grove/member/email_change_studio_name` / `_styles` filters; tagged `wordpress.email_changed` /
	 *         `wordpress.email_changed_new`, never registered, so never
	 *         switched off; styles via `gather_grove/member/email_change_styles`),
	 *         (`notify => EmailChange::NOTIFY_NEW_ONLY` skips the old address — a typo fix, where it may be a stranger's), then fires `gather_grove/member/email_changed` ( $user_id, $old,
	 *         $new, $context ) once. A bridge on `profile_update` fires the same
	 *         event for any change made another way (wp-admin, a direct
	 *         wp_update_user()). Before this, nothing told the suite's copies
	 *         of an address that it changed — Stripe receipts went to the old
	 *         address (Booking 1.246.1). Additive.
	 * 0.81.0: Site identity, D1 (docs/site-identity-spec-draft.md). NEW
	 *         `Site\KeyCanary`: one HMAC fingerprint per wp-config.php key
	 *         and salt (never the value; wp_salt() when a constant is
	 *         undefined), baseline on first check, checked on admin_init and
	 *         at every cron run; a change fires `gather_grove/site/keys_changed`
	 *         once per new set and shows a non-dismissible notice listing the
	 *         `gather_grove/site/key_dependents` rows until the keys match
	 *         again or "I've reconnected everything". NEW `Site\Identity`:
	 *         the canonical address (raw `home` option, normalized), copy mode
	 *         (a new address, or a staging/development/local environment,
	 *         without a person's "live"; `GATHER_GROVE_SITE_LIVE` overrides),
	 *         `gather_grove/site/copy_detected` + ONE admin email per entry,
	 *         `gather_grove/site/url_changed` on "This is the live site now".
	 *         NEW `Site\CronGate`: in copy mode due `gather_grove*` / `gg_*`
	 *         cron events are dropped from `pre_get_ready_cron_jobs` (they stay
	 *         scheduled) and claimed Action Scheduler suite actions are
	 *         re-scheduled and cancelled before they run;
	 *         `gather_grove/site/paused_hooks` / `always_run_hooks` adjust the
	 *         list. `Async\JobRunner` handlers are held too
	 *         (`JobRunner::is_registered()` is new). Additive on a live site.
	 * 0.82.0: `Identity\MemberDeletion` — deleting a member, phase A4 of the
	 *         member lifecycle spec (§3.2). A "before you delete" check for
	 *         every Gather Grove delete button (`CHECK_FILTER`, entries in
	 *         the member-merge check's shape: plugin, code, message, plus
	 *         `severity` block | warn; `hard()` keeps the blocks).
	 *         `gather_grove/member/deleting( $user_id, $context )` fires on
	 *         `delete_user` / `wpmu_delete_user` at priority 5, the account
	 *         still readable, and core snapshots email, display name, first
	 *         and last name; `gather_grove/member/deleted( $user_id, $snapshot,
	 *         $context )` fires on `deleted_user`. Context: actor_id, reason
	 *         (admin_delete | merge | erase | plugin — `expect()` / `delete()`
	 *         declare it; `gather_grove/member/merged` marks a merge),
	 *         reassign_to, scope (account | site | network). wp-admin's
	 *         delete-confirmation screen (`delete_user_form`) lists every
	 *         entry as a warning and still lets the delete happen (spec §9
	 *         Q1 (a)). Removing a member from one site of a network fires
	 *         nothing. Additive.
	 * 0.83.0: core is translatable. `I18n\Translations` loads the
	 *         `gather-grove-core` domain on `init`:1 from the WINNING copy's
	 *         `languages/` (`load_textdomain()`, not `load_plugin_textdomain()`:
	 *         core is a library with no wp.org project, so no language pack
	 *         will ever exist for it) — after a file in
	 *         `wp-content/languages/plugins/`, and never over a domain already
	 *         loaded. Ships `languages/gather-grove-core.pot` (gated by
	 *         check-conventions against this VERSION), Italian (`it_IT` .po/.mo
	 *         + script JSON), `bin/generate-pot.sh` and `bin/make-json.sh`.
	 *         `gg-reports` and `gg-interactive-block` declare `wp-i18n` and get
	 *         `wp_set_script_translations()`. bin/vendor-core.sh now copies
	 *         `languages/`. Additive; English sites see no change.
	 * 0.84.0: consent changed + the suppression list — phase A2 of the member
	 *         lifecycle spec (§3.5). `Consent` fires
	 *         `gather_grove/consent/changed( $user_id, $channel, $purpose,
	 *         $status, $source, $context )` once, after the write, only when
	 *         the effective status moved (granted | withdrawn | opted_out;
	 *         context: from, to, email, address, source_kind, actor_id,
	 *         changed_at). NEW `Consent\Suppressions` (+ `SuppressionStore`,
	 *         `DbSuppressionStore`, `MemorySuppressionStore`): a network-wide
	 *         `gg_core_suppressions` table of sha256(normalized address) ×
	 *         channel × reason (unsubscribed | complained | bounced), made on
	 *         `init` (so on an update) and back-filled once from existing
	 *         email opt-outs. Every marketing withdrawal / stop lands on it;
	 *         the account holder's own grant lifts it (never a bounce;
	 *         `grant( …, $person_said_yes = false )` for an import);
	 *         `may_send()` checks it for email marketing, so an opt-out
	 *         outlives a deleted or erased account (spec §9 Q7). NEW
	 *         `Consent::opt_out_address()`, `is_suppressed()`,
	 *         `may_send_to_address()`, `email_of()`. Listeners: a provider's
	 *         permanent bounce, spam complaint or recipient unsubscribe
	 *         (`gather_grove/mail/event`); `gather_grove/member/deleting`
	 *         keeps a refusal as a hash; `pre_wp_mail` (5) refuses a
	 *         marketing wp_mail() whose every recipient is suppressed
	 *         (`gather_grove/consent/suppressed_send`). Never gates
	 *         transactional mail. Additive.
	 * 0.85.0: after a move — site identity D4 (docs/site-identity-spec-draft.md
	 *         §4). "This is the live site now" at a new address records
	 *         `moved` ( old, new, at ) on the identity; `Site\Notices` shows
	 *         "This site moved from … to …" with one line per row of the NEW
	 *         filter `gather_grove/site/url_dependents` ( label, status
	 *         done | todo | failed, detail, fix_url ) until "Got it"
	 *         (`Identity::moved()`, `acknowledge_move()`, `url_dependents()`).
	 *         NEW `Mail\Webhooks\SiteMove`: on `site/url_changed` it re-points
	 *         core's Postmark webhook from the old address
	 *         (`PostmarkWebhooks::ensure()` / `status()` and
	 *         `Onboarding::repair_webhooks()` take `$previous` addresses: a
	 *         webhook there is ours and is updated in place, never a second
	 *         one beside it) and reports the outcome. Additive.
	 * 0.86.0: double opt-in before an unsubscribe is undone (member lifecycle
	 *         spec §3.5, Rob 2026-10-18). `Consent::grant( …,
	 *         $person_said_yes = true )` on an address suppressed as
	 *         `unsubscribed` or `complained` no longer lifts it: it records
	 *         the grant (and fires `consent/changed` as before) and NEW
	 *         `Consent\Reconfirm` emails the person one link (security mail,
	 *         `wordpress.marketing_reconfirm` in the message log; sha256 of the
	 *         token in user meta `gg_consent_reconfirm`, 7 days; at most one
	 *         per 10 minutes and 3 a day). The link opens a page with a button
	 *         and only its POST lifts the address — mail scanners open every
	 *         link. `gather_grove/consent/reconfirmed( $user_id, $channel )`
	 *         fires then. A bounce is never offered one. `Reconfirm::pending()`
	 *         for a UI. Behaviour change: until the click, `may_send()` stays
	 *         false for that member's marketing email.
	 * 0.87.0: one sender and a home for the postal address — audit CS-5 /
	 *         CS-6 (Phase C slice). `Mail\Router::align_from()`: with routing
	 *         on, a From (header or `wp_mail_from` filter) that isn't on the
	 *         verified domain is sent as the connection's address, display
	 *         name kept, the original in Reply-To unless the call set one;
	 *         the replaced address is noted on the connection
	 *         (`sender_replaced`, once a day) and the Email delivery card
	 *         explains it. Before this Postmark refused every Booking receipt
	 *         whose sender was the owner's Gmail. NEW "Marketing email
	 *         details" section on the Email delivery page (always shown, even
	 *         unconnected): postal address, sender name, receiving note,
	 *         saved by NEW `MarketingFooter::save()`, which verifies the
	 *         address against the stored option (not the cache). Additive.
	 * 0.88.0: privacy export / erase — member lifecycle spec §3.4, phase A6
	 *         (audit ID-5, ID-14). NEW `Identity\MemberPrivacy`: ONE
	 *         "Gather Grove" exporter and eraser for WordPress's Export /
	 *         Erase Personal Data. `who( $email )` = the account whose
	 *         CURRENT email it is (never one found by an old address — after a
	 *         typo fix that is a stranger's) + every address in
	 *         `EmailChangeLog`, + ids a plugin adds on
	 *         `gather_grove/member/who`. Plugins answer
	 *         `gather_grove/member/export` ( {data, done}, $who, $page ) and
	 *         `gather_grove/member/erase` ( {items_removed, items_retained,
	 *         messages, done}, $who, $context ) — `merge_erase()` helps;
	 *         `gather_grove/member/erased( $who, $context )` fires once after
	 *         the last page (outside copies: Kit, Mailchimp, Notion, Stripe);
	 *         a subscriber reports a failure with `MemberPrivacy::note()`.
	 *         Core's own rows: push-notification devices and a pending
	 *         re-subscribe link. The suppression list is never erased (Q7).
	 *         Additive.
	 * 0.89.0: a wp.org build's copy can win without taking the site down.
	 *         Those builds delete some folders from their copy of core; when
	 *         such a copy was the highest offered, any sibling plugin needing
	 *         a deleted class fataled (HVIA, 2026-10-19: Notion Sync 0.54.0's
	 *         copy, 0.86.0, out-versioned the others). The bootstrap
	 *         autoloader now loads a class missing from the winning copy from
	 *         a sibling plugin's copy that has it (NEW
	 *         `Support\SiblingCopies`; safe because core is append-only).
	 *         Additive.
	 * 0.90.0: a light brand primary gets a dark label (core#136). Every
	 *         plugin labels a `--gg-color-primary` fill with the fixed pale
	 *         `--gg-color-text-inverse`; on a site whose primary is a light
	 *         page ground (goldenturtlesound.com, `#F4F3EA`) every CTA read
	 *         about 1.06:1. `StyleBridge::inline_vars()` now emits
	 *         `--gg-color-on-primary` (dark ink) when the pale label fails AA
	 *         on the primary the page paints, and NEW public
	 *         `StyleBridge::on_primary()` answers the same for an emitter that
	 *         prints its own palette (Booking). The brand colour is never
	 *         changed. Dark primaries emit nothing new. `Palettes::inline_vars()`
	 *         now also declares its preset's own `--gg-color-on-primary` (NEW
	 *         `Palettes::ON_PRIMARY`), so a form or widget that re-scopes the
	 *         primary never inherits a light site's dark ink. Additive.
	 * 0.92.0: an operator's "no" is not an unsubscribe (core#245).
	 *         `Consent::withdraw()` gains `bool $person_said_no = true`; only
	 *         true files the address in `Consent\Suppressions` as
	 *         unsubscribed. An import's / sheet's / unticked form's "no"
	 *         (Pulse MemberAdder passes false) still records the account as
	 *         withdrawn, so the person's own later yes takes effect without a
	 *         Reconfirm email. Reconfirm and every person-made withdrawal are
	 *         unchanged. New `wp gather-grove consent lift-operator-suppressions
	 *         --source=<import> [--dry-run]` (`Suppressions::lift_operator_rows()`,
	 *         `SuppressionStore::source()`) lifts rows an import filed before
	 *         this. Additive (default argument).
	 * 0.91.0: the player's back 15 / forward 15 buttons (Courses practice
	 *         audio card). `gg-player.js` wraps Back 15 · Play · Forward 15 in
	 *         a NEW `.gg-courses-media-player__transport` group at the head of
	 *         the strip, on audio and video alike; each is a seek, never a
	 *         play(). Two new `i18n` keys (`back`, `forward`). Below 480px the
	 *         scrubber takes its own row so the extra buttons never squeeze
	 *         it. Additive.
	 * 0.93.0: a plain buy button while a trial runs (a studio on a trial
	 *         couldn't find where to buy, 2026-12-02). NEW
	 *         `TrialBuyPrompt::register()`: a plugin passes its product name,
	 *         price label, its gathergrove.io `/buy/` URL and two readers (in
	 *         trial? ends when?). Core prints a notice on that plugin's own
	 *         screens only (days left, the button) and adds a menu item, both
	 *         only while the trial runs and only for manage_options. Lives in
	 *         the folder every wp.org build deletes, so the free zip never
	 *         carries it. Callers guard with class_exists(). Additive.
	 */
	public const VERSION = '0.93.0';

	/**
	 * Whether boot() has already announced readiness.
	 *
	 * @var bool
	 */
	private static $booted = false;

	/**
	 * Filesystem dir of the winning vendored copy (set by bootstrap.php). The
	 * anchor for resolving this copy's bundled asset URLs.
	 *
	 * @var string
	 */
	private static $dir = '';

	/**
	 * Record the winning copy's package directory. Called once by bootstrap.php
	 * with its __DIR__ before boot().
	 *
	 * @param string $dir Absolute path to the gather-grove-core package root.
	 * @return void
	 */
	public static function set_dir( string $dir ): void {
		self::$dir = rtrim( $dir, '/\\' );
	}

	/**
	 * Absolute path to the winning copy's package root.
	 *
	 * @return string
	 */
	public static function dir(): string {
		return self::$dir;
	}

	/**
	 * Public URL for a bundled core asset (e.g. 'assets/admin/css/...').
	 *
	 * Resolved from THIS copy's location under the host plugin's directory, so
	 * the winning copy's own assets load regardless of which plugin vendored it.
	 *
	 * @param string $relative Path relative to the package root.
	 * @return string
	 */
	public static function asset_url( string $relative ): string {
		return plugins_url( ltrim( $relative, '/' ), self::$dir . '/gather-grove-core.php' );
	}

	/**
	 * Announce that core is live so payloads can attach. Called once by
	 * bootstrap.php, from the winning vendored copy only. Idempotent.
	 *
	 * @return void
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		if ( function_exists( 'do_action' ) ) {
			/**
			 * Fires once, early (plugins_loaded:0), when the winning
			 * gather-grove-core copy is live. Payloads — the Admin Shell host,
			 * the Elementor Widget Kit, the Brand/StyleBridge bridge — hook
			 * here to register against the active core version.
			 *
			 * @param string $version The active core version (Core::VERSION).
			 */
			do_action( 'gather_grove/core/loaded', self::VERSION );

			/**
			 * Fires once, right after `gather_grove/core/loaded`, for Portal
			 * Shell consumers that would rather register imperatively than
			 * filter (`Portal\Shell\Contract::HOOK_SHELL_READY`). No payload —
			 * it is a "you may now add_filter" signal.
			 *
			 * ⚠ Declared in the contract since 0.24.0 but never fired until
			 * 0.46.0; a consumer that hung off it never ran.
			 */
			do_action( 'gather_grove/portal_shell_ready' );
		}
	}

	/**
	 * The active core version.
	 *
	 * @return string
	 */
	public static function version(): string {
		return self::VERSION;
	}
}
