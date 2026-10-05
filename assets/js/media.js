/**
 * Gather Grove Courses — the lesson layer on the media player.
 *
 * The player itself (the control strip, speed, keyboard, fullscreen, the
 * rate preference) moved to Gather Grove core as `gg-player.js` (core 0.74.0,
 * courses-interactive spec Part 3), so any page can have it. What stays here
 * is what only a lesson has, layered on the element's own media events:
 *
 *   - the **resume position**, this device's and the member's account's (D13);
 *   - the **watch gate**: coverage tracking, the release on dead media (D11),
 *     restoring a satisfied gate on arrival, completing by watching (D6, D12).
 *
 * Only elements carrying `data-gg-lesson` + `data-gg-block` are touched, so a
 * Video Player widget, a shortcode or a Resources replay persists nothing and
 * gates nothing, exactly as before the move.
 *
 * Config: `window.gatherGroveCoursesMedia`. Vanilla JS, no build step.
 */
( function () {
	'use strict';

	var cfg = window.gatherGroveCoursesMedia || {};

	/**
	 * @param {HTMLMediaElement} media
	 * @return {boolean} Whether the duration is known and usable.
	 */
	function playable( media ) {
		return isFinite( media.duration ) && media.duration > 0;
	}

	/**
	 * Layer the lesson's behaviour on one media element, once.
	 *
	 * @param {HTMLMediaElement} media
	 */
	function bindLesson( media ) {
		if ( ! media || media.getAttribute( 'data-gg-lesson-bound' ) ) {
			return;
		}
		media.setAttribute( 'data-gg-lesson-bound', '1' );

		var lastPositionMark = -1;
		var sync = positionSync( media );

		function resume() {
			if ( ! playable( media ) ) {
				return;
			}
			// Resume. Only once metadata is in — before it, duration is unknown
			// and assigning currentTime is either ignored or throws. The position
			// is the newer of this device's and the member's account (D13). It is
			// a seek, never a play(); the player's strip repaints from the
			// `timeupdate` the seek fires.
			var resumeAt = resumePosition( media );
			if ( resumeAt >= POSITION_MIN && ! nearEnd( resumeAt, media.duration ) ) {
				media.currentTime = resumeAt;
			}
		}

		if ( media.readyState >= 1 ) {
			resume();
		} else {
			media.addEventListener( 'loadedmetadata', resume );
		}

		media.addEventListener( 'timeupdate', function () {
			// Once every POSITION_INTERVAL seconds of playback is plenty for a
			// resume point; the throttle is on the MEDIA clock, so it does not
			// tick while paused.
			var mark = Math.floor( media.currentTime / POSITION_INTERVAL );
			if ( mark !== lastPositionMark && media.currentTime >= POSITION_MIN ) {
				lastPositionMark = mark;
				savePosition( media, media.currentTime, positionStamp++ );
			}

			// The account copy is throttled on the WALL clock instead (~15 s):
			// what it costs is requests, and those happen in real time.
			sync.tick();
		} );

		// Played to the end: start from the top next time, here and on every
		// other device.
		media.addEventListener( 'ended', function () {
			clearPosition( media );
			sync.flush( false );
		} );

		// Pausing is the natural "I'll come back to this" moment.
		media.addEventListener( 'pause', function () {
			if ( media.ended ) {
				return; // `ended` already saved; the pause that follows is noise.
			}
			if ( media.currentTime >= POSITION_MIN ) {
				savePosition( media, media.currentTime, positionStamp++ );
			}
			sync.flush( false );
		} );

		// Watch gating, if this block carries a threshold. Absent = ungated,
		// which is every media block authored before it shipped (D6).
		var threshold = parseInt( media.getAttribute( 'data-gg-watch-percent' ), 10 );
		if ( threshold >= 1 && threshold <= 100 ) {
			trackCoverage(
				media,
				threshold,
				function () {
					// Tell the member's account first (D13), so a lesson with two
					// gated videos can be finished on another device even when
					// this completion attempt is refused for the other one.
					reportSatisfied( media );
					completeByWatching( media );
				},
				function () {
					releaseGate( media );
				}
			);

			// A member who already watched every gated block must not face a
			// disabled button again.
			restoreSatisfiedGate();
		}
	}

	/**
	 * Every lesson media element on the page: one with a lesson and a block
	 * id. Anything else is not a lesson's, and is left to the player alone.
	 */
	function bindAll() {
		var elements = document.querySelectorAll( '[data-gg-media][data-gg-lesson][data-gg-block]' );
		for ( var i = 0; i < elements.length; i++ ) {
			bindLesson( elements[ i ] );
		}
	}

	// ── Preferences + resume (localStorage) ──────────────────────────────


	/**
	 * Resume positions, all of them in ONE key as a `{ "lesson:block": [seconds,
	 * stamp, savedAtMs] }` map rather than a key per block. A key per block cannot
	 * be pruned without enumerating everything the origin has ever stored, and a
	 * member who works through a large catalogue would accumulate them forever.
	 *
	 * Since D13 this is the device's fast/offline copy; the member's account holds
	 * the other one. `savedAtMs` (wall clock) is only for choosing the newer of the
	 * two — pruning still orders by `stamp`. Entries written before it existed
	 * have no third element and read as older than anything the account holds.
	 */
	var POSITION_KEY = 'ggCourses.positions';

	/** Most recent positions to keep. Older entries are dropped oldest-first. */
	var POSITION_LIMIT = 200;

	/** Don't write a position below this — a few seconds in is "not started". */
	var POSITION_MIN = 5;

	/** Seconds of playback between position writes. */
	var POSITION_INTERVAL = 5;

	/**
	 * Ordering value for pruning. A counter rather than a clock: pruning only
	 * needs relative order within a page, and Date.now() moves backwards across a
	 * DST change or a clock correction, which would evict the wrong entries.
	 * Seeded from the largest stamp already stored so ordering survives a reload.
	 */
	var positionStamp = ( function () {
		var all = readStore( POSITION_KEY );
		var max = 0;
		if ( all ) {
			Object.keys( all ).forEach( function ( key ) {
				var stamp = all[ key ] && all[ key ][ 1 ];
				if ( typeof stamp === 'number' && stamp > max ) {
					max = stamp;
				}
			} );
		}
		return max + 1;
	}() );

	/**
	 * Treat this close to the end as finished, and resume from the start instead.
	 * Dropping somebody at 11:58 of a 12:00 lesson is not resuming, it is a
	 * puzzle.
	 */
	var POSITION_END_MARGIN = 10;

	/** …or past this fraction of the whole. Either rule means "finished". */
	var POSITION_END_FRACTION = 0.95;

	/**
	 * Milliseconds of playback between saves to the member's account. Positions
	 * also go on pause, on `ended` and when the page is hidden or left, so this
	 * only bounds what a crash or a dead battery can lose.
	 */
	var SERVER_SAVE_INTERVAL = 15000;

	/**
	 * Whether a position counts as the end of the media — within the last
	 * POSITION_END_MARGIN seconds or past POSITION_END_FRACTION of it.
	 *
	 * @param {number} seconds
	 * @param {number} duration
	 * @return {boolean}
	 */
	function nearEnd( seconds, duration ) {
		if ( ! isFinite( duration ) || duration <= 0 ) {
			return false;
		}
		return seconds >= duration - POSITION_END_MARGIN || seconds >= duration * POSITION_END_FRACTION;
	}

	/**
	 * Read a JSON value from localStorage.
	 *
	 * Every access is wrapped: localStorage **throws** on access in Safari private
	 * browsing and wherever site data is blocked, and it is not worth breaking the
	 * player over a preference. A failed read is simply "no preference".
	 *
	 * @param {string} key
	 * @return {*} The parsed value, or null.
	 */
	function readStore( key ) {
		try {
			var raw = window.localStorage.getItem( key );
			return raw ? JSON.parse( raw ) : null;
		} catch ( e ) {
			return null;
		}
	}

	/**
	 * Write a JSON value to localStorage, ignoring failure (see readStore).
	 *
	 * @param {string} key
	 * @param {*}      value
	 */
	function writeStore( key, value ) {
		try {
			window.localStorage.setItem( key, JSON.stringify( value ) );
		} catch ( e ) {
			// Quota exceeded, private mode, or storage disabled. A lost preference
			// is not worth a thrown error in a playback handler.
		}
	}


	/**
	 * The identity of one media block: block ids are unique only WITHIN a lesson,
	 * so the pair is the key. Returns '' when the markup carries neither, which is
	 * the signal not to persist anything.
	 *
	 * @param {HTMLMediaElement} media
	 * @return {string}
	 */
	function positionKey( media ) {
		var lesson = media.getAttribute( 'data-gg-lesson' ) || '';
		var block = media.getAttribute( 'data-gg-block' ) || '';
		return ( lesson && block ) ? lesson + ':' + block : '';
	}

	/**
	 * Where to resume this block, in seconds, or 0: the NEWER of this device's
	 * stored position and the one the member's account holds (D13).
	 *
	 * Newer, not larger. Somebody who finished a video on their phone (position
	 * 0, saved just now) must not be dropped back at 8:40 by a laptop that last
	 * saw them there yesterday. The comparison uses each copy's own save time —
	 * the device clock for this one, the server clock for the account — so a
	 * device whose clock is badly wrong can pick the older copy; the cost of that
	 * is a resume point, never progress.
	 *
	 * @param {HTMLMediaElement} media
	 * @return {number}
	 */
	function resumePosition( media ) {
		var key = positionKey( media );
		if ( ! key ) {
			return 0;
		}

		var all = readStore( POSITION_KEY );
		var entry = all && all[ key ];
		var local = ( entry && typeof entry[ 0 ] === 'number' ) ? entry[ 0 ] : null;
		var localAt = ( entry && typeof entry[ 2 ] === 'number' ) ? entry[ 2 ] : 0;

		var remote = serverEntry( media );
		var remotePosition = ( remote && typeof remote.position === 'number' ) ? remote.position : null;
		var remoteAt = ( remote && typeof remote.updated === 'number' ) ? remote.updated * 1000 : 0;

		if ( null === local && null === remotePosition ) {
			return 0;
		}
		if ( null === local ) {
			return remotePosition;
		}
		if ( null === remotePosition ) {
			return local;
		}

		return remoteAt > localAt ? remotePosition : local;
	}

	/**
	 * Record where the member is, pruning the map back to POSITION_LIMIT.
	 *
	 * This is the DEVICE copy. Since D13 the member's account keeps the other one
	 * in its own table (`wp_gg_courses_watch_state`), saved far less often — see
	 * positionSync(). It is still never a column on `wp_gg_courses_progress`: that
	 * is the completion ledger, read on every player render (D5).
	 *
	 * @param {HTMLMediaElement} media
	 * @param {number}           seconds
	 * @param {number}           stamp   Monotonic-enough ordering value for pruning.
	 */
	function savePosition( media, seconds, stamp ) {
		var key = positionKey( media );
		if ( ! key ) {
			return;
		}

		var all = readStore( POSITION_KEY ) || {};
		all[ key ] = [ Math.floor( seconds ), stamp, Date.now() ];

		var keys = Object.keys( all );
		if ( keys.length > POSITION_LIMIT ) {
			keys.sort( function ( a, b ) {
				return ( all[ a ][ 1 ] || 0 ) - ( all[ b ][ 1 ] || 0 );
			} );
			var excess = keys.length - POSITION_LIMIT;
			for ( var i = 0; i < excess; i++ ) {
				delete all[ keys[ i ] ];
			}
		}

		writeStore( POSITION_KEY, all );
	}

	/**
	 * Reset a block's position to the start — used when it plays to the end, so
	 * the next visit starts clean instead of resuming two seconds before the
	 * credits.
	 *
	 * Written as a dated 0 rather than deleted (D13): an absent entry would let
	 * an older position from the member's account win the "newer of the two"
	 * comparison and resume them near the end of something they just finished.
	 *
	 * @param {HTMLMediaElement} media
	 */
	function clearPosition( media ) {
		if ( ! positionKey( media ) ) {
			return;
		}

		savePosition( media, 0, positionStamp++ );
	}

	// ── Account sync (D13) ───────────────────────────────────────────────

	/**
	 * The member's saved state for this block, as the player rendered it into
	 * `data-gg-watch-state` on the lesson, or null. Only the lesson player emits
	 * it; a standalone widget has no lesson and never gets one.
	 *
	 * @param {HTMLMediaElement} media
	 * @return {Object|null} { satisfied, position, updated } or null.
	 */
	function serverEntry( media ) {
		var block = media.getAttribute( 'data-gg-block' ) || '';
		var host = media.closest ? media.closest( '[data-gg-watch-state]' ) : null;
		if ( ! block || ! host ) {
			return null;
		}

		try {
			var state = JSON.parse( host.getAttribute( 'data-gg-watch-state' ) || '{}' );
			var entry = state && state[ block ];
			return ( entry && typeof entry === 'object' ) ? entry : null;
		} catch ( e ) {
			return null;
		}
	}

	/**
	 * Where to save to the member's account, or null when this page cannot (no
	 * lesson player config, a logged-out visitor with no nonce, or media with no
	 * lesson/block identity — the standalone widgets), or when the lesson says
	 * its viewer has nothing to save (`data-gg-watch-sync="off"` — a member who
	 * only teaches the course; the server would refuse every save with a 403).
	 *
	 * @param {HTMLMediaElement} media
	 * @return {Object|null} { url, nonce, lessonId, blockId }
	 */
	function syncTarget( media ) {
		if ( media.closest && media.closest( '[data-gg-watch-sync="off"]' ) ) {
			return null;
		}
		var cfgPlayer = window.gatherGroveCoursesPlayer || {};
		var lessonId = parseInt( media.getAttribute( 'data-gg-lesson' ), 10 );
		var blockId = media.getAttribute( 'data-gg-block' ) || '';
		if ( ! cfgPlayer.watchUrl || ! cfgPlayer.nonce || ! lessonId || ! blockId ) {
			return null;
		}

		return { url: cfgPlayer.watchUrl, nonce: cfgPlayer.nonce, lessonId: lessonId, blockId: blockId };
	}

	/**
	 * POST one block's state to the member's account. Fire-and-forget: a failed
	 * save costs a resume point, never playback, so nothing is surfaced.
	 *
	 * `beacon` is for the page going away. `sendBeacon` is the one request a
	 * browser reliably lets outlive the page (iOS Safari included), but it cannot
	 * set headers — hence the nonce in the query string, which WordPress's REST
	 * cookie check reads just as it reads `X-WP-Nonce`. Everything else uses a
	 * `keepalive` fetch, which survives a navigation that starts mid-request.
	 *
	 * @param {Object}  target  From syncTarget().
	 * @param {Object}  fields  { position?, satisfied? }
	 * @param {boolean} beacon
	 */
	function sendWatch( target, fields, beacon ) {
		var body = { lesson_id: target.lessonId, block_id: target.blockId };
		Object.keys( fields ).forEach( function ( key ) {
			body[ key ] = fields[ key ];
		} );
		var json = JSON.stringify( body );

		try {
			if ( beacon && window.navigator && typeof window.navigator.sendBeacon === 'function' ) {
				var url = target.url + ( target.url.indexOf( '?' ) === -1 ? '?' : '&' ) + '_wpnonce=' + encodeURIComponent( target.nonce );
				if ( window.navigator.sendBeacon( url, new window.Blob( [ json ], { type: 'application/json' } ) ) ) {
					return;
				}
				// Refused (payload queue full): fall through to a keepalive fetch.
			}

			if ( typeof window.fetch !== 'function' ) {
				return;
			}

			var sent = window.fetch( target.url, {
				method: 'POST',
				credentials: 'same-origin',
				keepalive: true,
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce': target.nonce
				},
				body: json
			} );
			if ( sent && typeof sent.catch === 'function' ) {
				sent.catch( function () {} );
			}
		} catch ( e ) {
			// Offline, blocked, or a browser without Blob/fetch. The device copy
			// in localStorage still has the position.
		}
	}

	/**
	 * Every media element with a live position sync, so leaving the page can
	 * flush them all at once.
	 */
	var syncs = [];

	/**
	 * Position sync to the member's account for one element.
	 *
	 * Nothing is sent until the member has actually PLAYED this element: the
	 * resume seek at mount moves `currentTime` too, and echoing a seeded position
	 * back to the server on every page view would be a write per visit for
	 * nothing. After that, at most one save per SERVER_SAVE_INTERVAL while
	 * playing (`tick`), plus an immediate one on pause / ended / page hide
	 * (`flush`) — and never the same position twice in a row.
	 *
	 * @param {HTMLMediaElement} media
	 * @return {Object} { tick(), flush( beacon ) }
	 */
	function positionSync( media ) {
		var target = syncTarget( media );
		var played = false;
		var lastSentAt = 0;
		var lastSent = null;

		function position() {
			if ( ! playable( media ) || media.ended || nearEnd( media.currentTime, media.duration ) ) {
				return 0;
			}
			return media.currentTime >= POSITION_MIN ? Math.floor( media.currentTime ) : 0;
		}

		function flush( beacon ) {
			// A detached element (a widget the Elementor editor removed) has
			// nothing left to resume into.
			if ( ! target || ! played || ! media.isConnected ) {
				return;
			}
			var at = position();
			if ( at === lastSent ) {
				return;
			}
			lastSent = at;
			lastSentAt = Date.now();
			sendWatch( target, { position: at }, beacon );
		}

		var api = {
			tick: function () {
				if ( ! target || ! played || media.paused ) {
					return;
				}
				if ( Date.now() - lastSentAt >= SERVER_SAVE_INTERVAL ) {
					flush( false );
				}
			},
			flush: flush
		};

		if ( target ) {
			media.addEventListener( 'play', function () {
				played = true;
				// The first play starts the interval rather than saving at once:
				// a position a few seconds in is not worth a request.
				if ( ! lastSentAt ) {
					lastSentAt = Date.now();
				}
			} );
			syncs.push( api );
		}

		return api;
	}

	/**
	 * Flush every element's position as the page goes away. `pagehide` is the
	 * reliable one on iOS Safari (which may never fire `unload`), and a tab
	 * switched away from — `visibilitychange` to hidden — is frequently the last
	 * event a mobile page ever gets before it is discarded.
	 */
	function flushAll() {
		for ( var i = 0; i < syncs.length; i++ ) {
			syncs[ i ].flush( true );
		}
	}

	/**
	 * Tell the member's account that this block's watch threshold was reached,
	 * so the gate stays satisfied on every device. The server keeps the flag
	 * only for a block the lesson genuinely gates, and it is sticky there.
	 *
	 * Only a REACHED threshold is reported. A released gate (dead media, D11) is
	 * deliberately kept on this device alone: a CDN outage on one phone is not
	 * something the member watched.
	 *
	 * @param {HTMLMediaElement} media
	 */
	function reportSatisfied( media ) {
		var target = syncTarget( media );
		if ( ! target ) {
			return;
		}
		var known = serverEntry( media );
		if ( known && known.satisfied ) {
			return;
		}

		var fields = { satisfied: true };
		if ( playable( media ) ) {
			fields.position = nearEnd( media.currentTime, media.duration ) ? 0 : Math.floor( media.currentTime );
		}
		sendWatch( target, fields, false );
	}

	// ── Watch gating (D6, D7, D11, D12) ──────────────────────────────────

	/**
	 * Blocks whose threshold this member has already met, `{ "lesson:block": 1 }`.
	 * Persisted for the same reason positions are: a lesson can hold two gated
	 * videos, and somebody who watches one today and the other tomorrow has
	 * genuinely watched both. Without this the page would forget the first one the
	 * moment they navigated away, and the lesson could never be completed.
	 */
	var SATISFIED_KEY = 'ggCourses.watched';

	/**
	 * Coverage is measured in whole seconds WATCHED, not in furthest point
	 * reached. `currentTime / duration` makes the gate decorative — dragging the
	 * scrubber to the end clears it instantly. A set of one-second buckets costs
	 * a few lines and stops the accidental trivial bypass.
	 *
	 * It is still fakeable from devtools, and that is fine (D7): so is clicking
	 * "Mark complete" without reading. This is a friendlier default, not proof of
	 * attention. **Nothing about how something was watched ever leaves the page** —
	 * the buckets live here, and the only thing that crosses the wire is the list
	 * of block ids that reached their threshold.
	 *
	 * @param {HTMLMediaElement} media
	 * @param {number}           threshold Percent of the media that must be covered.
	 * @param {Function}         onReached Called once, when coverage crosses it.
	 */
	function trackCoverage( media, threshold, onReached, onReleased ) {
		var seen = {};
		var count = 0;
		var done = false;

		media.addEventListener( 'timeupdate', function () {
			if ( done || ! playable( media ) ) {
				return;
			}

			var bucket = Math.floor( media.currentTime );
			if ( ! seen[ bucket ] ) {
				seen[ bucket ] = 1;
				count++;
			}

			if ( ( count / Math.floor( media.duration ) ) * 100 >= threshold ) {
				done = true;
				onReached();
			}
		} );

		// D11's self-heal, and it is load-bearing rather than defensive: a member
		// must never be trapped behind a lesson by a dead CDN link. A source that
		// errors, or that reports a duration we cannot measure against, releases
		// the gate instead of holding it closed forever.
		//
		// ⚠ Releasing is NOT completing. An earlier draft routed this through the
		// same callback as reaching the threshold, which meant simply opening a
		// lesson whose video 404s marked it complete for a member who had watched
		// nothing. The gate comes off and the manual button comes back; the
		// decision stays theirs.
		function release() {
			if ( ! done ) {
				done = true;
				onReleased();
			}
		}

		media.addEventListener( 'error', release );

		media.addEventListener( 'loadedmetadata', function () {
			if ( ! playable( media ) ) {
				release();
			}
		} );

		// 🚨 **The state may already have happened.** Both listeners above are
		// attached during mount(), which runs at DOMContentLoaded — but
		// `preload="metadata"` starts the request while the document is still
		// parsing. A 404 that resolves first fires `error` with nobody
		// listening, and a cached source's `loadedmetadata` lands the same way.
		// The member was then left on a broken video behind a disabled button
		// and the hint "Watch to the end to mark this complete", permanently:
		// exactly the D11 trap this release path exists to prevent, wired one
		// call too late. bind() already handles the same race for the control
		// strip by re-dispatching a synthetic `loadedmetadata` at mount — but
		// it does so BEFORE these listeners exist, so it cannot cover them.
		//
		// ⚠ readyState >= 1 is HAVE_METADATA: only then is `duration` a real
		// answer rather than the NaN every element reports before load, which
		// would otherwise release every gate on the page immediately.
		if ( media.error || ( media.readyState >= 1 && ! playable( media ) ) ) {
			release();
		}
	}

	/**
	 * Record that a block's threshold has been met, and return every satisfied
	 * block id for this lesson.
	 *
	 * @param {HTMLMediaElement} media
	 * @return {Array<string>}
	 */
	function markSatisfied( media ) {
		var lesson = media.getAttribute( 'data-gg-lesson' ) || '';
		var block = media.getAttribute( 'data-gg-block' ) || '';
		if ( ! lesson || ! block ) {
			return [];
		}

		var all = readStore( SATISFIED_KEY ) || {};
		all[ lesson + ':' + block ] = 1;
		writeStore( SATISFIED_KEY, all );

		var prefix = lesson + ':';
		return Object.keys( all )
			.filter( function ( key ) {
				return key.indexOf( prefix ) === 0;
			} )
			.map( function ( key ) {
				return key.slice( prefix.length );
			} );
	}

	/**
	 * Take the gate off without completing anything: re-enable the manual button
	 * and drop the hint, leaving the decision with the member.
	 *
	 * The block is recorded as satisfied on the way through, because it *cannot*
	 * be watched — and the button carries the satisfied set with it, so the manual
	 * click that follows arrives with a claim the server will accept. Without
	 * that, a released gate would hand the member a button that answers 403, which
	 * is a worse trap than the disabled one it replaced.
	 *
	 * @param {HTMLMediaElement} media
	 */
	function releaseGate( media ) {
		var button = document.querySelector( '[data-gather-grove-courses-complete]' );
		if ( ! button ) {
			return;
		}

		var blocks = markSatisfied( media );

		button.removeAttribute( 'data-gg-watch-gated' );
		// An unfinished interactive block keeps it shut (player.js opens it).
		button.disabled = button.hasAttribute( 'data-gg-interactive-gated' );
		if ( blocks.length ) {
			button.setAttribute( 'data-gg-media-blocks', JSON.stringify( blocks ) );
		}

		var hint = document.querySelector( '.gg-courses-lesson__watch-hint' );
		if ( hint ) {
			hint.remove();
		}
	}

	/**
	 * Re-open the gate on arrival when every gated block on the page is already
	 * in the stored satisfied set.
	 *
	 * THE BUG (chakrabreathing.org, 2026-09): satisfied state lived only in
	 * localStorage and completion fired only when a media element *crossed* its
	 * threshold during this page view. A member who watched every gated block,
	 * then reloaded (or came back later) before the lesson completed, met the
	 * disabled button and "Watch to the end…" forever: nothing would ever cross
	 * a threshold again. This does exactly what releaseGate() does — enable the
	 * button and attach the claim — so their click completes. It does not
	 * complete anything by itself; that stays a member decision on a return
	 * visit.
	 *
	 * Every gated element on the page is checked, mounted or not, since they
	 * are all in the server markup: one unwatched block keeps the gate shut.
	 * A block counts when THIS device remembers it or the member's account
	 * does (D13) — so watching one video on the phone and the other here adds
	 * up. (When the account alone covers every gated block, PlayerView already
	 * rendered the button enabled and this finds nothing to do.)
	 */
	function restoreSatisfiedGate() {
		var button = document.querySelector( '[data-gather-grove-courses-complete][data-gg-watch-gated]' );
		if ( ! button ) {
			return;
		}

		var gated = document.querySelectorAll( '[data-gg-media][data-gg-watch-percent]' );
		var stored = readStore( SATISFIED_KEY ) || {};
		var blocks = [];

		for ( var i = 0; i < gated.length; i++ ) {
			var threshold = parseInt( gated[ i ].getAttribute( 'data-gg-watch-percent' ), 10 );
			if ( ! ( threshold >= 1 && threshold <= 100 ) ) {
				continue;
			}

			var lesson = gated[ i ].getAttribute( 'data-gg-lesson' ) || '';
			var block = gated[ i ].getAttribute( 'data-gg-block' ) || '';
			var remote = serverEntry( gated[ i ] );
			if ( ! lesson || ! block || ! ( stored[ lesson + ':' + block ] || ( remote && remote.satisfied ) ) ) {
				return; // Something gated has not been watched (or cannot be named).
			}

			blocks.push( block );
		}

		if ( ! blocks.length ) {
			return;
		}

		button.removeAttribute( 'data-gg-watch-gated' );
		button.disabled = button.hasAttribute( 'data-gg-interactive-gated' );
		button.setAttribute( 'data-gg-media-blocks', JSON.stringify( blocks ) );

		var hint = document.querySelector( '.gg-courses-lesson__watch-hint' );
		if ( hint ) {
			hint.remove();
		}
	}

	/**
	 * Complete the lesson once its media has been watched through.
	 *
	 * Fires automatically rather than enabling a button: spec §10 q2 reads
	 * "watched ≥90% to mark complete" and handshakes §2.4 step 4 says "or the
	 * player wrapper signals ≥90% watched", so the member should not then have to
	 * click a button confirming what the player already knows.
	 *
	 * The request asserts only *which blocks were watched*. It does not name a
	 * `completion_source` and could not: the server re-reads the lesson's own
	 * content, confirms those blocks are genuinely gated, and decides for itself.
	 *
	 * @param {HTMLMediaElement} media
	 */
	function completeByWatching( media ) {
		var button = document.querySelector( '[data-gather-grove-courses-complete]' );
		if ( ! button || ! button.hasAttribute( 'data-gg-watch-gated' ) ) {
			return; // Nothing gated on this page, or already completed.
		}

		// An interactive block on this lesson is still unfinished, so the
		// server would refuse a completion now. Count the watch instead and
		// leave the click to the member once the activity is done.
		if ( button.hasAttribute( 'data-gg-interactive-gated' ) ) {
			releaseGate( media );
			return;
		}

		var blocks = markSatisfied( media );
		if ( ! blocks.length ) {
			return;
		}

		var cfgPlayer = window.gatherGroveCoursesPlayer || {};
		if ( ! cfgPlayer.restUrl ) {
			return;
		}

		var lessonId = parseInt( button.getAttribute( 'data-lesson-id' ), 10 );
		if ( ! lessonId ) {
			return;
		}

		window.fetch( cfgPlayer.restUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': cfgPlayer.nonce || ''
			},
			body: JSON.stringify( { lesson_id: lessonId, media_blocks: blocks } )
		} ).then( function ( response ) {
			// A 403 here is the normal answer when another gated block on this
			// lesson has not been watched yet — not an error to report. The member
			// simply carries on with the next video.
			return response.ok ? response.json() : null;
		} ).then( function ( data ) {
			if ( ! data ) {
				return;
			}

			// Hand the result to player.js, which already owns painting a completion
			// (status swap, sidebar tick, progress ring). Re-implementing it here
			// would leave two paintings to keep in step.
			//
			// ⚠ Dispatch, do NOT click. A synthetic click runs player.js's own
			// markComplete(), which posts a SECOND request carrying no media claim —
			// and the server refuses exactly that on a gated lesson, so the member
			// would see "Could not save" on a lesson that had just completed.
			button.removeAttribute( 'data-gg-watch-gated' );
			var hint = document.querySelector( '.gg-courses-lesson__watch-hint' );
			if ( hint ) {
				hint.remove();
			}

			document.dispatchEvent( new CustomEvent( 'gg-courses:lesson-completed', { detail: data } ) );
		} ).catch( function () {
			// Offline or blocked: the gate simply stays closed and the member can
			// try again by re-watching. Nothing to announce.
		} );
	}

	// ── Boot ─────────────────────────────────────────────────────────────

	/*
	 * Last statement on purpose: `var` assignments above do not hoist, so
	 * binding from the top would run against undefined storage keys on any
	 * load where readyState is already past 'loading'.
	 */
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', bindAll );
	} else {
		bindAll();
	}

	// Lesson media that arrives later: the player announces each mount.
	document.addEventListener( 'gg:player:mount', function ( event ) {
		var media = event.target;
		if ( media && media.getAttribute && media.getAttribute( 'data-gg-lesson' ) && media.getAttribute( 'data-gg-block' ) ) {
			bindLesson( media );
		}
	} );

	window.addEventListener( 'pagehide', flushAll );
	document.addEventListener( 'visibilitychange', function () {
		if ( document.visibilityState === 'hidden' ) {
			flushAll();
		}
	} );
} )();
