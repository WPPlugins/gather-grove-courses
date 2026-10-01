/**
 * Gather Grove Courses — native media control strip (frontend behavior).
 *
 * Takes over playback UI for the `<video>`/`<audio>` elements the renderer emits
 * for direct-URL media (`[data-gg-media]`). Provider embeds (YouTube, Vimeo) are
 * iframes we do not own and are never touched — see LessonContentRenderer's
 * render_embed() for why.
 *
 * **Progressive enhancement is the whole contract here.** The server ships the
 * element with the native `controls` attribute, which is a complete, working
 * player on its own. This script removes it ONLY after the custom strip is in
 * the DOM and bound, so a 404, a syntax error on an old browser, or a blocking
 * extension leaves the member with the browser's own controls rather than a
 * video they cannot play. Every early return below is a deliberate bail-out to
 * that floor. Same bargain player.js makes for mark-complete.
 *
 * Config arrives via wp_localize_script as `gatherGroveCoursesMedia` ({ rates, i18n }).
 * Vanilla JS, no dependencies, no build step — same as player.js and quiz.js.
 *
 * Deliberately NOT here:
 *   - Autoplay. Never call play() on mount: browsers block it unmuted and the
 *     rejected promise is a silent trap. Playback always starts from a gesture.
 *   - Audio that survives navigation (courses-spec Appendix A.4). Today's lesson
 *     nav is server-rendered <a href> full page loads, so the element is
 *     destroyed on every move no matter what this file does. A.4 needs
 *     client-side nav or an element hoisted outside the swapped region — its own
 *     slice, its own ADR. Do not grow it into this file.
 *   - Anything about HOW something was watched leaving the page. Since D13 the
 *     member's account keeps exactly two facts per media block — whether its
 *     watch gate was satisfied, and the last position — so both follow them
 *     across devices. No timeline, no heartbeat log, no coverage buckets: those
 *     stay in the page (D7).
 */
( function () {
	'use strict';

	var cfg = window.gatherGroveCoursesMedia || {};
	var i18n = cfg.i18n || {};

	/** Playback rates, newest-first preference order. Filtered server-side. */
	var RATES = Array.isArray( cfg.rates ) && cfg.rates.length ? cfg.rates : [ 0.75, 1, 1.25, 1.5, 1.75, 2 ];

	/** Seconds the arrow keys jump. */
	var SEEK_STEP = 5;

	/** Volume step for the up/down arrows. */
	var VOLUME_STEP = 0.05;

	/**
	 * Mount every un-mounted media element on the page.
	 */
	function mountAll() {
		var elements = document.querySelectorAll( '[data-gg-media]' );
		for ( var i = 0; i < elements.length; i++ ) {
			mount( elements[ i ] );
		}
	}

	/**
	 * Wrap one media element in the custom strip and bind it.
	 *
	 * Order matters: the strip is built and inserted FIRST, and native controls
	 * are only surrendered on the last line, once there is something to replace
	 * them with. If anything above throws, the element keeps `controls` and the
	 * member still has a player.
	 *
	 * @param {HTMLMediaElement} media The <video> or <audio> element.
	 */
	function mount( media ) {
		if ( ! media || media.getAttribute( 'data-gg-media-mounted' ) ) {
			return;
		}

		var kind = media.getAttribute( 'data-gg-media' ) === 'audio' ? 'audio' : 'video';
		var isVideo = kind === 'video';

		var wrapper = el( 'div', 'gg-courses-media-player gg-courses-media-player--' + kind );
		var parent = media.parentNode;
		if ( ! parent ) {
			return;
		}

		parent.insertBefore( wrapper, media );

		if ( isVideo ) {
			// The stage is the fullscreen target and the click-to-play surface.
			var stage = el( 'div', 'gg-courses-media-player__stage' );
			stage.appendChild( media );
			wrapper.appendChild( stage );
		} else {
			wrapper.appendChild( media );
		}

		// The rate preference is applied BEFORE the controls are built, so the menu
		// paints with the right item checked instead of flashing 1× first. It
		// follows the member across every lesson in every course (D4).
		//
		// ⚠ `defaultPlaybackRate` is not redundant with `playbackRate`. Loading a
		// resource resets playbackRate to defaultPlaybackRate per spec, and with
		// `preload="metadata"` that load is already in flight when we mount — so
		// setting playbackRate alone is silently undone a moment later, which is
		// exactly how this shipped before it was caught on the dev site.
		var preferred = storedRate( kind );
		if ( null !== preferred ) {
			media.defaultPlaybackRate = preferred;
			media.playbackRate = preferred;
		}

		var controls = buildControls( wrapper, media, isVideo );
		wrapper.appendChild( controls.root );

		bind( wrapper, media, controls, isVideo );

		// Watch gating, if this block carries a threshold. Absent = ungated, which
		// is every media block authored before this shipped, permanently (D6).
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

			// A member who already watched every gated block (on an earlier
			// visit, or before a reload) must not face a disabled button again.
			restoreSatisfiedGate();
		}

		media.setAttribute( 'data-gg-media-mounted', '1' );

		// The takeover is complete — only now is the native player redundant.
		media.controls = false;
	}

	/**
	 * Build the control strip.
	 *
	 * Every control is a real <button> with an aria-label and the scrubber is a
	 * real <input type="range">, so keyboard and screen-reader support come from
	 * the platform rather than being reimplemented (badly) here.
	 *
	 * @param {HTMLElement}      wrapper The player wrapper.
	 * @param {HTMLMediaElement} media   The media element.
	 * @param {boolean}          isVideo Whether to include video-only controls.
	 * @return {Object} The control references.
	 */
	function buildControls( wrapper, media, isVideo ) {
		var root = el( 'div', 'gg-courses-media-player__controls' );

		var play = button( 'gg-courses-media-player__button gg-courses-media-player__play', i18n.play || 'Play' );
		play.innerHTML = icon( 'play' );
		root.appendChild( play );

		// Scrub track. The buffered bar is painted behind the range input via a
		// custom property so there is one element to move, not a second slider.
		var scrub = el( 'div', 'gg-courses-media-player__scrub' );
		var buffered = el( 'div', 'gg-courses-media-player__buffered' );
		var seek = document.createElement( 'input' );
		seek.type = 'range';
		seek.className = 'gg-courses-media-player__seek';
		seek.min = '0';
		seek.max = '100';
		seek.step = '0.1';
		seek.value = '0';
		seek.setAttribute( 'aria-label', i18n.seek || 'Seek' );
		// Until metadata lands there is nothing to seek within.
		seek.disabled = true;
		scrub.appendChild( buffered );
		scrub.appendChild( seek );
		root.appendChild( scrub );

		var time = el( 'span', 'gg-courses-media-player__time' );
		var elapsed = el( 'span', 'gg-courses-media-player__elapsed' );
		elapsed.textContent = '0:00';
		var duration = el( 'span', 'gg-courses-media-player__duration' );
		duration.textContent = '0:00';
		time.appendChild( elapsed );
		time.appendChild( document.createTextNode( ' / ' ) );
		time.appendChild( duration );
		root.appendChild( time );

		var mute = button( 'gg-courses-media-player__button gg-courses-media-player__mute', i18n.mute || 'Mute' );
		mute.innerHTML = icon( 'volume' );
		root.appendChild( mute );

		var volume = document.createElement( 'input' );
		volume.type = 'range';
		volume.className = 'gg-courses-media-player__volume';
		volume.min = '0';
		volume.max = '1';
		volume.step = '0.05';
		volume.value = String( media.volume );
		volume.setAttribute( 'aria-label', i18n.volume || 'Volume' );
		root.appendChild( volume );

		var speed = buildSpeedMenu( media );
		root.appendChild( speed.root );

		var fullscreen = null;
		if ( isVideo && supportsFullscreen( wrapper, media ) ) {
			fullscreen = button( 'gg-courses-media-player__button gg-courses-media-player__fullscreen', i18n.fullscreen || 'Full screen' );
			fullscreen.innerHTML = icon( 'expand' );
			root.appendChild( fullscreen );
		}

		return {
			root: root,
			play: play,
			seek: seek,
			buffered: buffered,
			elapsed: elapsed,
			duration: duration,
			mute: mute,
			volume: volume,
			speed: speed,
			fullscreen: fullscreen
		};
	}

	/**
	 * Build the playback-speed menu — the control this whole component exists
	 * for. WordPress's bundled MediaElement build ships no speed feature at all,
	 * so on self-hosted media there is no way to offer one short of owning the
	 * strip.
	 *
	 * @param {HTMLMediaElement} media
	 * @return {Object} { root, label, items, open, close }
	 */
	function buildSpeedMenu( media ) {
		var root = el( 'div', 'gg-courses-media-player__speed' );

		var toggle = button( 'gg-courses-media-player__button gg-courses-media-player__speed-toggle', i18n.speed || 'Playback speed' );
		toggle.setAttribute( 'aria-haspopup', 'true' );
		toggle.setAttribute( 'aria-expanded', 'false' );
		toggle.textContent = rateLabel( media.playbackRate );
		root.appendChild( toggle );

		var list = el( 'ul', 'gg-courses-media-player__speed-list' );
		list.setAttribute( 'role', 'menu' );
		list.hidden = true;

		var items = [];
		RATES.forEach( function ( rate ) {
			var item = el( 'li', 'gg-courses-media-player__speed-item' );
			var choice = button( 'gg-courses-media-player__speed-choice', rateLabel( rate ) );
			choice.setAttribute( 'role', 'menuitemradio' );
			choice.setAttribute( 'aria-checked', 'false' );
			choice.textContent = rateLabel( rate );
			choice.setAttribute( 'data-rate', String( rate ) );
			item.appendChild( choice );
			list.appendChild( item );
			items.push( choice );
		} );

		root.appendChild( list );

		function open() {
			list.hidden = false;
			toggle.setAttribute( 'aria-expanded', 'true' );
		}

		function close() {
			list.hidden = true;
			toggle.setAttribute( 'aria-expanded', 'false' );
		}

		toggle.addEventListener( 'click', function () {
			if ( list.hidden ) {
				open();
				var checked = list.querySelector( '[aria-checked="true"]' );
				( checked || items[ 0 ] ).focus();
			} else {
				close();
			}
		} );

		// Click-away and Escape both close it — a menu that can only be dismissed
		// by re-clicking its own toggle is a trap for pointer and keyboard alike.
		document.addEventListener( 'click', function ( event ) {
			if ( ! list.hidden && ! root.contains( event.target ) ) {
				close();
			}
		} );

		list.addEventListener( 'keydown', function ( event ) {
			if ( event.key === 'Escape' ) {
				close();
				toggle.focus();
			}
		} );

		return {
			root: root,
			toggle: toggle,
			list: list,
			items: items,
			open: open,
			close: close
		};
	}

	/**
	 * Wire the element's events to the strip and the strip's events back.
	 *
	 * @param {HTMLElement}      wrapper
	 * @param {HTMLMediaElement} media
	 * @param {Object}           c       Control references.
	 * @param {boolean}          isVideo
	 */
	function bind( wrapper, media, c, isVideo ) {
		var scrubbing = false;
		var lastPositionMark = -1;
		var sync = positionSync( media );

		// ── Element → strip ──────────────────────────────────────────────

		media.addEventListener( 'loadedmetadata', function () {
			if ( ! playable( media ) ) {
				return;
			}
			c.seek.disabled = false;
			c.seek.max = String( media.duration );
			c.duration.textContent = formatTime( media.duration );

			// Resume. Only here — before metadata, duration is unknown and
			// assigning currentTime is either ignored or throws. The position is
			// the newer of this device's and the member's account (D13), so
			// picking up on a laptop where the phone left off just works. It is
			// a seek, never a play() — playback still starts from a gesture.
			var resumeAt = resumePosition( media );
			if ( resumeAt >= POSITION_MIN && ! nearEnd( resumeAt, media.duration ) ) {
				media.currentTime = resumeAt;
				c.elapsed.textContent = formatTime( resumeAt );
				c.seek.value = String( resumeAt );
				paintSeek( c.seek, resumeAt, media.duration );
			}
		} );

		media.addEventListener( 'timeupdate', function () {
			c.elapsed.textContent = formatTime( media.currentTime );
			if ( ! scrubbing && playable( media ) ) {
				c.seek.value = String( media.currentTime );
				paintSeek( c.seek, media.currentTime, media.duration );
			}

			// `timeupdate` fires ~4x a second; writing that often would serialize
			// and re-store the whole position map every 250ms for the length of
			// every lesson. Once every POSITION_INTERVAL seconds of playback is
			// plenty for a resume point, and the throttle is on the MEDIA clock,
			// not the wall clock, so it does not tick while paused.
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
		// other device, rather than resuming a few seconds before the end (or
		// being skipped by the end-margin rule and looking like the resume
		// silently failed).
		media.addEventListener( 'ended', function () {
			clearPosition( media );
			sync.flush( false );
		} );

		// Pausing is the natural "I'll come back to this" moment — save both
		// copies now rather than up to a throttle interval late.
		media.addEventListener( 'pause', function () {
			if ( media.ended ) {
				return; // `ended` already saved; the pause that follows is noise.
			}
			if ( media.currentTime >= POSITION_MIN ) {
				savePosition( media, media.currentTime, positionStamp++ );
			}
			sync.flush( false );
		} );

		media.addEventListener( 'progress', function () {
			paintBuffered( c.buffered, media );
		} );

		media.addEventListener( 'play', function () {
			wrapper.classList.add( 'is-playing' );
			c.play.innerHTML = icon( 'pause' );
			c.play.setAttribute( 'aria-label', i18n.pause || 'Pause' );
		} );

		media.addEventListener( 'pause', function () {
			wrapper.classList.remove( 'is-playing' );
			c.play.innerHTML = icon( 'play' );
			c.play.setAttribute( 'aria-label', i18n.play || 'Play' );
		} );

		media.addEventListener( 'volumechange', function () {
			var level = media.muted ? 0 : media.volume;
			c.volume.value = String( level );
			// The volume track is painted from the same custom property as the
			// scrub track; without this it renders as an empty groove.
			paintSeek( c.volume, level, 1 );
			c.mute.innerHTML = icon( media.muted || media.volume === 0 ? 'muted' : 'volume' );
			c.mute.setAttribute( 'aria-label', media.muted ? ( i18n.unmute || 'Unmute' ) : ( i18n.mute || 'Mute' ) );
		} );

		// Paints only — it must NOT persist. This handler also runs from the
		// priming dispatch below and from the element's own reset-on-load, and
		// writing from here meant simply opening a lesson saved the default rate
		// over whatever the member had chosen. Persistence lives in setRate(),
		// which is the only path a member's choice travels.
		media.addEventListener( 'ratechange', function () {
			c.speed.toggle.textContent = rateLabel( media.playbackRate );
			c.speed.items.forEach( function ( item ) {
				var isCurrent = Number( item.getAttribute( 'data-rate' ) ) === media.playbackRate;
				item.setAttribute( 'aria-checked', isCurrent ? 'true' : 'false' );
			} );
		} );

		// A dead CDN link must never look like a broken page. The strip steps
		// aside and the browser's own error UI (and the fallback download link
		// inside the element) takes over.
		media.addEventListener( 'error', function () {
			wrapper.classList.add( 'is-errored' );
			c.root.hidden = true;
			media.controls = true;
		} );

		// ── Strip → element ──────────────────────────────────────────────

		c.play.addEventListener( 'click', function () {
			togglePlay( media );
		} );

		c.seek.addEventListener( 'input', function () {
			scrubbing = true;
			c.elapsed.textContent = formatTime( Number( c.seek.value ) );
			paintSeek( c.seek, Number( c.seek.value ), media.duration );
		} );

		c.seek.addEventListener( 'change', function () {
			scrubbing = false;
			if ( playable( media ) ) {
				media.currentTime = Number( c.seek.value );
			}
		} );

		c.mute.addEventListener( 'click', function () {
			media.muted = ! media.muted;
		} );

		c.volume.addEventListener( 'input', function () {
			media.volume = Number( c.volume.value );
			// Moving the slider off zero is an unmute; nobody drags a volume
			// slider expecting silence.
			media.muted = media.volume === 0;
		} );

		c.speed.items.forEach( function ( item ) {
			item.addEventListener( 'click', function () {
				setRate( media, Number( item.getAttribute( 'data-rate' ) ) );
				c.speed.close();
				c.speed.toggle.focus();
			} );
		} );

		if ( isVideo ) {
			// Click the picture to play/pause — the gesture everyone already has.
			media.addEventListener( 'click', function () {
				togglePlay( media );
			} );
		}

		if ( c.fullscreen ) {
			c.fullscreen.addEventListener( 'click', function () {
				toggleFullscreen( wrapper, media );
			} );
			document.addEventListener( 'fullscreenchange', function () {
				var active = document.fullscreenElement === wrapper;
				wrapper.classList.toggle( 'is-fullscreen', active );
				if ( active ) {
					verifyFullscreen( wrapper, media );
				} else {
					wrapper.classList.remove( 'is-fullscreen-clipped' );
				}
				c.fullscreen.innerHTML = icon( active ? 'collapse' : 'expand' );
				c.fullscreen.setAttribute(
					'aria-label',
					active ? ( i18n.exitFullscreen || 'Exit full screen' ) : ( i18n.fullscreen || 'Full screen' )
				);
			} );
		}

		bindKeys( wrapper, media, c, isVideo );

		// Paint the initial volume/rate state (no events have fired yet).
		media.dispatchEvent( new Event( 'volumechange' ) );
		media.dispatchEvent( new Event( 'ratechange' ) );

		// Metadata may already be in by the time this runs (cache, fast network).
		if ( media.readyState >= 1 ) {
			media.dispatchEvent( new Event( 'loadedmetadata' ) );
		}
	}

	/**
	 * Keyboard shortcuts, scoped to the player so they never fight the page.
	 *
	 * Native behavior wins where the platform already does the right thing: the
	 * range inputs handle their own arrows, and a focused <button> handles its
	 * own Space/Enter. Hijacking either would break the accessible defaults these
	 * controls were chosen for.
	 *
	 * @param {HTMLElement}      wrapper
	 * @param {HTMLMediaElement} media
	 * @param {Object}           c
	 * @param {boolean}          isVideo
	 */
	function bindKeys( wrapper, media, c, isVideo ) {
		wrapper.addEventListener( 'keydown', function ( event ) {
			var target = event.target;
			var isRange = target && target.tagName === 'INPUT' && target.type === 'range';
			var isButton = target && target.tagName === 'BUTTON';

			if ( event.altKey || event.ctrlKey || event.metaKey ) {
				return;
			}

			switch ( event.key ) {
				case ' ':
				case 'k':
					if ( isButton ) {
						return; // Space activates the focused button — leave it alone.
					}
					event.preventDefault();
					togglePlay( media );
					break;
				case 'ArrowLeft':
					if ( isRange ) {
						return;
					}
					event.preventDefault();
					nudgeTime( media, -SEEK_STEP );
					break;
				case 'ArrowRight':
					if ( isRange ) {
						return;
					}
					event.preventDefault();
					nudgeTime( media, SEEK_STEP );
					break;
				case 'ArrowUp':
					if ( isRange ) {
						return;
					}
					event.preventDefault();
					nudgeVolume( media, VOLUME_STEP );
					break;
				case 'ArrowDown':
					if ( isRange ) {
						return;
					}
					event.preventDefault();
					nudgeVolume( media, -VOLUME_STEP );
					break;
				case '<':
					event.preventDefault();
					stepRate( media, -1 );
					break;
				case '>':
					event.preventDefault();
					stepRate( media, 1 );
					break;
				case 'm':
					event.preventDefault();
					media.muted = ! media.muted;
					break;
				case 'f':
					if ( isVideo && c.fullscreen ) {
						event.preventDefault();
						toggleFullscreen( wrapper, media );
					}
					break;
				default:
					break;
			}
		} );
	}

	// ── Playback helpers ─────────────────────────────────────────────────

	/**
	 * Play or pause. The play() promise is caught rather than left to reject
	 * unhandled — a browser refusing playback is a normal outcome, not a bug.
	 *
	 * @param {HTMLMediaElement} media
	 */
	function togglePlay( media ) {
		if ( media.paused ) {
			var started = media.play();
			if ( started && typeof started.catch === 'function' ) {
				started.catch( function () {} );
			}
		} else {
			media.pause();
		}
	}

	/**
	 * Seek by a relative number of seconds, clamped to the media.
	 *
	 * @param {HTMLMediaElement} media
	 * @param {number}           delta
	 */
	function nudgeTime( media, delta ) {
		if ( ! playable( media ) ) {
			return;
		}
		media.currentTime = Math.min( Math.max( media.currentTime + delta, 0 ), media.duration );
	}

	/**
	 * Adjust volume by a relative amount, clamped to 0–1.
	 *
	 * @param {HTMLMediaElement} media
	 * @param {number}           delta
	 */
	function nudgeVolume( media, delta ) {
		var next = Math.min( Math.max( media.volume + delta, 0 ), 1 );
		media.volume = next;
		media.muted = next === 0;
	}

	/**
	 * Move one step along the rate list.
	 *
	 * @param {HTMLMediaElement} media
	 * @param {number}           direction -1 slower, 1 faster.
	 */
	function stepRate( media, direction ) {
		var index = RATES.indexOf( media.playbackRate );
		if ( index === -1 ) {
			index = RATES.indexOf( 1 );
		}
		var next = RATES[ Math.min( Math.max( index + direction, 0 ), RATES.length - 1 ) ];
		setRate( media, next );
	}

	/**
	 * Apply a playback rate.
	 *
	 * @param {HTMLMediaElement} media
	 * @param {number}           rate
	 */
	function setRate( media, rate ) {
		if ( ! rate || RATES.indexOf( rate ) === -1 ) {
			return;
		}

		// Both, for the same reason as at mount: playbackRate alone does not
		// survive the element reloading its resource.
		media.defaultPlaybackRate = rate;
		media.playbackRate = rate;

		// The one place a rate is persisted. Every member-driven change — the
		// speed menu and the < > keys — funnels through here, and nothing else
		// does, which keeps the element's own internal rate resets out of storage.
		var kind = media.tagName === 'AUDIO' ? 'audio' : 'video';
		writeStore( RATE_KEY + kind, rate );
	}

	/**
	 * Whether the media has a usable timeline. Streams and broken sources report
	 * a non-finite duration, and every seek/scrub path checks this first — an
	 * Infinity duration silently produces NaN positions otherwise.
	 *
	 * @param {HTMLMediaElement} media
	 * @return {boolean}
	 */
	function playable( media ) {
		return isFinite( media.duration ) && media.duration > 0;
	}

	// ── Fullscreen ───────────────────────────────────────────────────────

	/**
	 * Whether any fullscreen path exists — the standard API on the wrapper, or
	 * iOS Safari's element-only `webkitEnterFullscreen`.
	 *
	 * @param {HTMLElement}      wrapper
	 * @param {HTMLMediaElement} media
	 * @return {boolean}
	 */
	function supportsFullscreen( wrapper, media ) {
		return !! ( wrapper.requestFullscreen || media.webkitEnterFullscreen );
	}

	/**
	 * Enter or leave fullscreen.
	 *
	 * The wrapper is the target, not the element, so the strip goes fullscreen
	 * with the picture. iOS Safari has no element-in-fullscreen API for
	 * arbitrary nodes and hands video to its own native player, where it ignores
	 * `controls = false` outright — so on iOS our strip governs inline playback
	 * and Apple's governs fullscreen. That split is accepted rather than fought.
	 *
	 * @param {HTMLElement}      wrapper
	 * @param {HTMLMediaElement} media
	 */
	function toggleFullscreen( wrapper, media ) {
		if ( document.fullscreenElement ) {
			if ( document.exitFullscreen ) {
				document.exitFullscreen().catch( function () {} );
			}
			return;
		}

		if ( wrapper.requestFullscreen ) {
			// This catch is for an outright REFUSAL (permissions policy, no user
			// activation). A theme clipping the fullscreen element is a different
			// failure and does not reject — see verifyFullscreen().
			wrapper.requestFullscreen().catch( function () {
				if ( media.webkitEnterFullscreen ) {
					media.webkitEnterFullscreen();
				}
			} );
			return;
		}

		if ( media.webkitEnterFullscreen ) {
			media.webkitEnterFullscreen();
		}
	}

	/**
	 * Confirm the wrapper actually filled the screen, and back out to the bare
	 * video element if it did not.
	 *
	 * **Why measuring is the only way to catch this.** A theme that sets
	 * `transform`, `filter` or `will-change` on an ancestor makes that ancestor a
	 * containing block, and older engines then render the fullscreen element
	 * clipped or scaled to the ancestor's box instead of the screen. The request
	 * **succeeds** — the promise resolves, `fullscreenElement` is set, no error is
	 * thrown anywhere — so there is nothing to catch. The only evidence is the
	 * geometry, which is why this compares against the viewport rather than
	 * trusting the API.
	 *
	 * Modern browsers render the fullscreen element in the top layer, where
	 * ancestor transforms no longer reach it, so on an up-to-date engine this
	 * check simply passes. It is here for the ones where it does not, and it costs
	 * one rect read per fullscreen entry.
	 *
	 * The fallback re-requests on the media element itself, which browsers give
	 * their own native fullscreen treatment. If that is refused too, we exit
	 * rather than leave the member staring at a clipped frame — inline playback
	 * still works, which is the floor this whole file keeps returning to.
	 *
	 * ⚠ **MEASURED INERT ON CHROME — do not mistake this for active protection.**
	 * Tested 2026-08-22 on a real hello-elementor + Elementor site
	 * (inspirerootstaos.org) by deliberately applying `transform` + `filter` +
	 * `will-change` to an ancestor, which is precisely the condition this guards
	 * against. The fullscreen element still matched the viewport exactly —
	 * 1470x867 against 1470x867, both with and without the transformed ancestor.
	 * Chrome renders the fullscreen element in the top layer, where ancestor
	 * transforms no longer reach it, so the failure this was written for does not
	 * occur there any more.
	 *
	 * It stays because that measurement covers one engine: Safari and Firefox were
	 * not tested, and neither were older Chromes. Keep it, but do not count on it,
	 * and do not tighten the threshold to make it "work" — it is written loose so
	 * that when it is wrong it stays inert, and on Chrome it never runs at all.
	 *
	 * @param {HTMLElement}      wrapper
	 * @param {HTMLMediaElement} media
	 */
	function verifyFullscreen( wrapper, media ) {
		// A settle delay, not a frame. Entering fullscreen resizes the viewport and
		// relayouts the page, and on a slow machine one rAF can land mid-transition
		// with a stale rect — which would read as clipping and throw the member
		// straight back out. A false positive here is worse than the bug it
		// guards, so this waits until the layout is unambiguous.
		window.setTimeout( function () {
			if ( document.fullscreenElement !== wrapper ) {
				return;
			}

			// A genuinely clipped wrapper renders at roughly its inline size —
			// around half the viewport in a normal lesson layout — so the
			// threshold is deliberately loose. It separates "clipped to the
			// ancestor's box" from "a few pixels off", and only the first is worth
			// acting on.
			var rect = wrapper.getBoundingClientRect();
			if ( rect.width >= window.innerWidth * 0.75 ) {
				return;
			}

			wrapper.classList.add( 'is-fullscreen-clipped' );

			if ( ! document.exitFullscreen ) {
				return;
			}

			document.exitFullscreen().then( function () {
				// Transient activation from the original click is still live, so
				// the second request is allowed.
				if ( media.requestFullscreen ) {
					return media.requestFullscreen();
				}
				if ( media.webkitEnterFullscreen ) {
					media.webkitEnterFullscreen();
				}
			} ).catch( function () {} );
		}, 150 );
	}

	// ── Painting ─────────────────────────────────────────────────────────

	/**
	 * Paint the filled portion of the scrub track behind the thumb.
	 *
	 * @param {HTMLInputElement} seek
	 * @param {number}           current
	 * @param {number}           duration
	 */
	function paintSeek( seek, current, duration ) {
		var percent = duration > 0 ? ( current / duration ) * 100 : 0;
		seek.style.setProperty( '--gg-courses-seek', String( percent ) );
	}

	/**
	 * Paint the buffered-ahead bar. Only the range containing the playhead is
	 * drawn: a seek far ahead can leave several disjoint buffered ranges, and
	 * painting their union would claim content is ready that is not.
	 *
	 * @param {HTMLElement}      bar
	 * @param {HTMLMediaElement} media
	 */
	function paintBuffered( bar, media ) {
		if ( ! playable( media ) || ! media.buffered || ! media.buffered.length ) {
			return;
		}

		var end = 0;
		for ( var i = 0; i < media.buffered.length; i++ ) {
			if ( media.buffered.start( i ) <= media.currentTime && media.buffered.end( i ) >= media.currentTime ) {
				end = media.buffered.end( i );
				break;
			}
		}

		bar.style.setProperty( '--gg-courses-buffered', String( ( end / media.duration ) * 100 ) );
	}

	/**
	 * Seconds → `m:ss`, or `h:mm:ss` past an hour. Non-finite input reads as
	 * `0:00` rather than `NaN:NaN`.
	 *
	 * @param {number} seconds
	 * @return {string}
	 */
	function formatTime( seconds ) {
		if ( ! isFinite( seconds ) || seconds < 0 ) {
			seconds = 0;
		}

		var total = Math.floor( seconds );
		var hours = Math.floor( total / 3600 );
		var minutes = Math.floor( ( total % 3600 ) / 60 );
		var secs = total % 60;

		if ( hours > 0 ) {
			return hours + ':' + pad( minutes ) + ':' + pad( secs );
		}

		return minutes + ':' + pad( secs );
	}

	/**
	 * @param {number} value
	 * @return {string}
	 */
	function pad( value ) {
		return value < 10 ? '0' + value : String( value );
	}

	/**
	 * A rate as its button label — `1×`, `1.5×`.
	 *
	 * @param {number} rate
	 * @return {string}
	 */
	function rateLabel( rate ) {
		return String( rate ) + '×';
	}

	// ── Preferences + resume (localStorage) ──────────────────────────────

	/**
	 * Per-member playback rate, stored **separately for audio and video** — people
	 * listen faster than they watch, and one shared key makes both wrong.
	 */
	var RATE_KEY = 'ggCourses.rate.';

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
	 * The member's stored rate for this media kind, or null.
	 *
	 * Validated against the current rate list rather than trusted: the list is
	 * filterable server-side, so a rate stored months ago may no longer be on
	 * offer, and a stale value would show a menu with nothing checked.
	 *
	 * @param {string} kind 'audio' or 'video'.
	 * @return {number|null}
	 */
	function storedRate( kind ) {
		var rate = readStore( RATE_KEY + kind );
		return ( typeof rate === 'number' && RATES.indexOf( rate ) !== -1 ) ? rate : null;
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
		button.disabled = false;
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
		button.disabled = false;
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

	// ── DOM helpers ──────────────────────────────────────────────────────

	/**
	 * @param {string} tag
	 * @param {string} className
	 * @return {HTMLElement}
	 */
	function el( tag, className ) {
		var node = document.createElement( tag );
		node.className = className;
		return node;
	}

	/**
	 * A control button. Always type="button" — inside a theme that wraps content
	 * in a form, a bare <button> submits it.
	 *
	 * @param {string} className
	 * @param {string} label
	 * @return {HTMLButtonElement}
	 */
	function button( className, label ) {
		var node = document.createElement( 'button' );
		node.type = 'button';
		node.className = className;
		node.setAttribute( 'aria-label', label );
		return node;
	}

	/**
	 * Inline SVG for a control. Marked aria-hidden because the button already
	 * carries the accessible name; announcing both would double up.
	 *
	 * @param {string} name
	 * @return {string}
	 */
	function icon( name ) {
		var paths = {
			play: '<path d="M8 5v14l11-7z"/>',
			pause: '<path d="M6 5h4v14H6zm8 0h4v14h-4z"/>',
			volume: '<path d="M3 9v6h4l5 5V4L7 9H3zm13.5 3a4.5 4.5 0 0 0-2.5-4v8a4.5 4.5 0 0 0 2.5-4z"/>',
			muted: '<path d="M3 9v6h4l5 5V4L7 9H3zm18 .4L19.6 8 17 10.6 14.4 8 13 9.4l2.6 2.6L13 14.6 14.4 16 17 13.4 19.6 16 21 14.6 18.4 12 21 9.4z"/>',
			expand: '<path d="M4 4h6v2H6v4H4V4zm10 0h6v6h-2V6h-4V4zM4 14h2v4h4v2H4v-6zm14 0h2v6h-6v-2h4v-4z"/>',
			collapse: '<path d="M10 4v6H4V8h4V4h2zm4 0h2v4h4v2h-6V4zM4 14h6v6H8v-4H4v-2zm10 0h6v2h-4v4h-2v-6z"/>'
		};

		return '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false" width="20" height="20" fill="currentColor">' +
			( paths[ name ] || '' ) +
			'</svg>';
	}

	// ── Boot ─────────────────────────────────────────────────────────────

	/*
	 * Last statement on purpose. `var` declarations hoist but their ASSIGNMENTS do
	 * not, so bootstrapping from the top of this IIFE would mount against
	 * undefined storage keys on any load where readyState is already past
	 * 'loading' — a deferred script, or a dynamically injected one. It happens to
	 * work from the top for a plain footer script, which is exactly what makes it
	 * the kind of bug that surfaces later and somewhere else.
	 */
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', mountAll );
	} else {
		mountAll();
	}

	window.addEventListener( 'pagehide', flushAll );
	document.addEventListener( 'visibilitychange', function () {
		if ( document.visibilityState === 'hidden' ) {
			flushAll();
		}
	} );

	/*
	 * Media that arrives after the initial sweep still gets a player.
	 *
	 * The case that made this necessary is the Elementor editor: it injects a
	 * widget's markup long after DOM ready, so a studio placing the Video Player
	 * widget saw the browser's default controls on the canvas — the generic player
	 * this whole component exists to replace, shown at the exact moment they are
	 * choosing to use ours. It renders correctly on the published page either way,
	 * which is precisely what would make it a confusing bug report.
	 *
	 * An observer rather than an Elementor hook because `elementor/frontend/init`
	 * is a jQuery event, and jQuery-triggered custom events are invisible to
	 * `addEventListener` — hooking it would mean taking a jQuery dependency for
	 * one callback. This also covers any other late insertion without knowing
	 * about it.
	 *
	 * Cheap by construction: it does nothing unless an added subtree actually
	 * contains media, and mount() is idempotent per element.
	 */
	if ( window.MutationObserver && document.body ) {
		new window.MutationObserver( function ( mutations ) {
			for ( var i = 0; i < mutations.length; i++ ) {
				var added = mutations[ i ].addedNodes;
				for ( var j = 0; j < added.length; j++ ) {
					var node = added[ j ];
					if ( node.nodeType !== 1 ) {
						continue;
					}
					if ( node.matches( '[data-gg-media]' ) || node.querySelector( '[data-gg-media]' ) ) {
						mountAll();
						return;
					}
				}
			}
		} ).observe( document.body, { childList: true, subtree: true } );
	}
} )();
