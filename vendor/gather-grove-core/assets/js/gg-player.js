/**
 * The Gather Grove media player — `window.ggPlayer` (core 0.74.0).
 *
 * Moved from Gather Grove Courses' `media.js` (courses-interactive spec
 * Part 3) so every Gather Grove plugin and any page gets the same player:
 * Communities posts, Booking pages, Forms screens, and the
 * `[gather_grove_video]` / `[gather_grove_audio]` shortcodes, as well as
 * lessons.
 *
 * Takes over playback UI for the `<video>`/`<audio>` elements
 * `Player\Renderer` emits for direct-URL media (`[data-gg-media]`). Provider
 * embeds (YouTube, Vimeo) are iframes we don't own and are never touched.
 *
 * **Progressive enhancement is the whole contract here.** The server ships
 * the element with the native `controls` attribute, which is a complete,
 * working player on its own. This script removes it ONLY after the custom
 * strip is in the DOM and bound, so a 404, a syntax error on an old browser,
 * or a blocking extension leaves the viewer with the browser's own controls.
 *
 * What stays with a host: anything about a lesson. Courses' lesson layer
 * (its `media.js`) listens to the element's own media events for the resume
 * position, the account sync and the watch gate; the player only announces
 * `gg:player:mount` on the element once its strip is in place. One player,
 * lesson features layered on top, not baked in.
 *
 * The CSS classes keep their `gg-courses-media-player` names: saved Elementor
 * styles on studios' pages target them.
 *
 * Config: `window.ggPlayerConfig` ({ rates, i18n }); a page Courses set up
 * still passes `gatherGroveCoursesMedia`, which is read the same way.
 * Vanilla JS, no dependencies, no build step.
 *
 * Deliberately NOT here:
 *   - Autoplay. Never call play() on mount: browsers block it unmuted and the
 *     rejected promise is a silent trap. Playback always starts from a gesture.
 *   - Anything that leaves the page about HOW something was played.
 */
( function () {
	'use strict';

	if ( window.ggPlayer ) {
		return; // Two copies on one page: the first one serves.
	}

	var cfg = window.ggPlayerConfig || window.gatherGroveCoursesMedia || {};
	var i18n = cfg.i18n || {};

	/** Playback rates, newest-first preference order. Filtered server-side. */
	var RATES = Array.isArray( cfg.rates ) && cfg.rates.length ? cfg.rates : [ 0.75, 1, 1.25, 1.5, 1.75, 2 ];

	/** Seconds the arrow keys jump. */
	var SEEK_STEP = 5;

	/**
	 * Seconds the back / forward buttons jump (core 0.91.0). Fifteen is the
	 * podcast-app convention members already know, and long enough to replay
	 * a missed cue in a practice recording without hunting on the scrubber.
	 */
	var SKIP_STEP = 15;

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

		media.setAttribute( 'data-gg-media-mounted', '1' );

		// The takeover is complete — only now is the native player redundant.
		media.controls = false;

		// A host layering behaviour on the element (Courses' lesson layer)
		// hears that the strip is in place.
		media.dispatchEvent( new CustomEvent( 'gg:player:mount', { bubbles: true, detail: { wrapper: wrapper } } ) );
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

		// Back 15 · Play · Forward 15, as one group: the three transport
		// controls sit together so a card layout can centre them as a unit.
		var transport = el( 'div', 'gg-courses-media-player__transport' );

		var back = button( 'gg-courses-media-player__button gg-courses-media-player__skip gg-courses-media-player__skip--back', i18n.back || 'Back 15 seconds' );
		back.innerHTML = icon( 'back' );
		transport.appendChild( back );

		var play = button( 'gg-courses-media-player__button gg-courses-media-player__play', i18n.play || 'Play' );
		play.innerHTML = icon( 'play' );
		transport.appendChild( play );

		var forward = button( 'gg-courses-media-player__button gg-courses-media-player__skip gg-courses-media-player__skip--forward', i18n.forward || 'Forward 15 seconds' );
		forward.innerHTML = icon( 'forward' );
		transport.appendChild( forward );

		root.appendChild( transport );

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
			back: back,
			forward: forward,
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

		// ── Element → strip ──────────────────────────────────────────────

		media.addEventListener( 'loadedmetadata', function () {
			if ( ! playable( media ) ) {
				return;
			}
			c.seek.disabled = false;
			c.seek.max = String( media.duration );
			c.duration.textContent = formatTime( media.duration );

		} );

		media.addEventListener( 'timeupdate', function () {
			c.elapsed.textContent = formatTime( media.currentTime );
			if ( ! scrubbing && playable( media ) ) {
				c.seek.value = String( media.currentTime );
				paintSeek( c.seek, media.currentTime, media.duration );
			}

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

		// A seek, never a play(): skipping while paused stays paused. The
		// scrubber and a host's resume layer repaint from the `timeupdate`
		// the seek fires, exactly as for the arrow keys.
		c.back.addEventListener( 'click', function () {
			nudgeTime( media, -SKIP_STEP );
		} );

		c.forward.addEventListener( 'click', function () {
			nudgeTime( media, SKIP_STEP );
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

	// ── Preferences (localStorage) ───────────────────────────────────────

	/**
	 * Playback rate per media kind, so a viewer who listens at 1.5× keeps it
	 * on every page (D4). The key keeps its Courses name, so a preference saved
	 * before the player moved to core still applies.
	 */
	var RATE_KEY = 'ggCourses.rate.';

	/**
	 * @param {string} key
	 * @return {*} The parsed value, or null when absent or unreadable.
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
	 * @param {string} kind 'video' or 'audio'.
	 * @return {number|null}
	 */
	function storedRate( kind ) {
		var rate = readStore( RATE_KEY + kind );
		return ( typeof rate === 'number' && RATES.indexOf( rate ) !== -1 ) ? rate : null;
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
			collapse: '<path d="M10 4v6H4V8h4V4h2zm4 0h2v4h4v2h-6V4zM4 14h6v6H8v-4H4v-2zm10 0h6v2h-4v4h-2v-6z"/>',
			// A circular arrow around the number of seconds it jumps.
			back: '<path d="M12 5V1L7 6l5 5V7a6 6 0 1 1-6 6H4a8 8 0 1 0 8-8z"/>' + skipLabel(),
			forward: '<path d="M12 5V1l5 5-5 5V7a6 6 0 1 0 6 6h2a8 8 0 1 1-8-8z"/>' + skipLabel()
		};

		return '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false" width="20" height="20" fill="currentColor">' +
			( paths[ name ] || '' ) +
			'</svg>';
	}

	/**
	 * The "15" inside the skip icons, drawn from SKIP_STEP so the picture can
	 * never disagree with the jump.
	 *
	 * @return {string}
	 */
	function skipLabel() {
		return '<text x="12" y="15.9" text-anchor="middle" font-size="7.5" font-weight="700" font-family="system-ui, sans-serif">' + SKIP_STEP + '</text>';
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
	window.ggPlayer = { mount: mount, mountAll: mountAll };

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', mountAll );
	} else {
		mountAll();
	}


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
