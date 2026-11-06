/**
 * Gather Grove Courses — lesson player (frontend behavior).
 *
 * One job at this phase: the "Mark complete / Mark as watched" button posts to
 * the progress/complete REST route as the cookie-authenticated current Member,
 * then reflects the result inline (button → completed status, sidebar ✓, ring %).
 *
 * Config arrives via wp_localize_script as `gatherGroveCoursesPlayer`
 * ({ restUrl, nonce, i18n }). Vanilla JS, no dependencies — the script enqueues
 * with no deps and the player markup is server-rendered.
 *
 * Progressive enhancement: with JS off, the button is inert but every lesson is
 * still reachable (server-rendered links) — completion just requires JS, which
 * is acceptable for an explicit action.
 *
 * This file owns PAINTING a completion. `media.js` can produce one without a
 * click (a watch-gated lesson completing itself); it hands the result here via
 * the `gg-courses:lesson-completed` event rather than duplicating the UI work.
 */
( function () {
	'use strict';

	var cfg = window.gatherGroveCoursesPlayer || {};
	if ( ! cfg.restUrl ) {
		return;
	}

	var i18n = cfg.i18n || {};

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '[data-gather-grove-courses-complete]' );
		if ( ! button || button.disabled ) {
			return;
		}

		event.preventDefault();
		markComplete( button );
	} );

	/**
	 * Paint a completion this script did not post.
	 *
	 * `media.js` completes watch-gated lessons on its own, from the media
	 * signal, and needs the same result painted — status swap, sidebar tick,
	 * progress ring. It dispatches this instead of clicking the button, because
	 * a synthetic click would send a SECOND request without the media claim,
	 * which the server refuses on exactly the lessons this fires for.
	 *
	 * Painting stays here, in one place, rather than being reimplemented there
	 * and drifting.
	 *
	 * @param {CustomEvent} event detail is the REST payload.
	 */
	document.addEventListener( 'gg-courses:lesson-completed', function ( event ) {
		var button = document.querySelector( '[data-gather-grove-courses-complete]' );
		if ( ! button ) {
			return;
		}

		onCompleted( button, parseInt( button.getAttribute( 'data-lesson-id' ), 10 ), event.detail || {} );
	} );

	/**
	 * Interactive blocks (courses-interactive spec §1.6).
	 *
	 * PlayerView renders the button disabled with `data-gg-interactive-gated`
	 * naming every block that must finish first. Each widget announces itself
	 * with `gg:interactive:complete` (core's runtime fires it once per block,
	 * and again on a later visit when the widget restores finished progress).
	 * When the last one arrives the gate opens — unless a watch gate still
	 * holds it, which media.js lifts. The click then carries the claim.
	 */
	var interactiveDone = {};

	function interactiveGated( button ) {
		try {
			var ids = JSON.parse( button.getAttribute( 'data-gg-interactive-gated' ) || '[]' );
			return Array.isArray( ids ) ? ids : [];
		} catch ( e ) {
			return [];
		}
	}

	function claimInteractive( block ) {
		var button = document.querySelector( '[data-gather-grove-courses-complete][data-gg-interactive-gated]' );
		if ( ! button || ! block ) {
			return;
		}
		var gated = interactiveGated( button );
		if ( gated.indexOf( block ) === -1 ) {
			return;
		}
		interactiveDone[ block ] = true;

		var open = gated.every( function ( id ) {
			return interactiveDone[ id ];
		} );
		if ( ! open ) {
			return;
		}

		button.removeAttribute( 'data-gg-interactive-gated' );
		if ( ! button.hasAttribute( 'data-gg-watch-gated' ) ) {
			button.disabled = false;
		}
		var hint = document.querySelector( '.gg-courses-lesson__interactive-hint' );
		if ( hint ) {
			hint.remove();
		}
	}

	document.addEventListener( 'gg:interactive:complete', function ( event ) {
		claimInteractive( event.detail && event.detail.block );
	} );

	// A widget that finished before this script loaded marked its figure.
	Array.prototype.forEach.call( document.querySelectorAll( '[data-gg-interactive][data-gg-completed]' ), function ( figure ) {
		claimInteractive( figure.getAttribute( 'data-gg-block' ) );
	} );

	/**
	 * POST the completion and update the UI on success.
	 *
	 * @param {HTMLButtonElement} button The clicked mark-complete button.
	 */
	function markComplete( button ) {
		var lessonId = parseInt( button.getAttribute( 'data-lesson-id' ), 10 );
		if ( ! lessonId ) {
			return;
		}

		button.disabled = true;

		var payload = { lesson_id: lessonId };

		// A watch-gated lesson whose media could not load has its gate released by
		// media.js, which leaves the blocks it counted as satisfied on the button.
		// Forwarding them is what makes the manual click acceptable to the server —
		// otherwise a released gate would hand back a button that only ever 403s.
		// This script does not interpret the value; it carries it.
		var blocks = button.getAttribute( 'data-gg-media-blocks' );
		if ( blocks ) {
			try {
				payload.media_blocks = JSON.parse( blocks );
			} catch ( e ) {
				// Malformed: send the completion without a claim and let the server
				// answer, rather than throwing inside a click handler.
			}
		}

		// Interactive blocks the member finished on this page (see below).
		var finished = Object.keys( interactiveDone );
		if ( finished.length ) {
			payload.claimed_interactive_blocks = finished;
		}

		fetch( cfg.restUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': cfg.nonce || ''
			},
			body: JSON.stringify( payload )
		} )
			.then( function ( response ) {
				if ( ! response.ok ) {
					throw new Error( 'HTTP ' + response.status );
				}
				return response.json();
			} )
			.then( function ( data ) {
				onCompleted( button, lessonId, data );
			} )
			.catch( function () {
				button.disabled = false;
				announce( i18n.error || 'Could not save — please try again.' );
			} );
	}

	/**
	 * Reflect a successful completion: swap the action for a completed status,
	 * tick the lesson in the sidebar, and repaint the progress ring.
	 *
	 * @param {HTMLButtonElement} button   The button that was clicked.
	 * @param {number}            lessonId The completed lesson id.
	 * @param {Object}            data     REST payload ({ completed, total, percent, label }).
	 */
	function onCompleted( button, lessonId, data ) {
		var actions = button.parentNode;
		if ( actions && actions.parentNode ) {
			actions.parentNode.replaceChild( finishedBar( actions ), actions );
		}

		var navLesson = document.querySelector( '.gg-courses-nav__lesson.is-current' );
		if ( navLesson ) {
			navLesson.classList.add( 'is-complete' );
			var check = navLesson.querySelector( '.gg-courses-nav__check' );
			if ( check ) {
				check.textContent = '✓';
			}
			// A completed lesson needs no "3/8" — the tick says it all.
			var steps = navLesson.querySelector( '.gg-courses-nav__steps' );
			if ( steps ) {
				steps.remove();
			}
		}

		if ( data && typeof data.percent === 'number' ) {
			updateRing( data.percent, data.label );
		}
	}

	/**
	 * The finished bar, as PlayerView::render_finished_bar() prints it: the
	 * completed state plus a Next button when the bar we replace named the
	 * lesson after this one (`data-gg-next-url` / `data-gg-next-title`).
	 *
	 * @param {HTMLElement} actions The unfinished bar being replaced.
	 * @return {HTMLElement}
	 */
	function finishedBar( actions ) {
		var bar = document.createElement( 'div' );
		bar.className = 'gg-courses-lesson__status is-complete gg-courses-finish gg-courses-finish--done';
		var url = actions.getAttribute( 'data-gg-next-url' );
		var title = actions.getAttribute( 'data-gg-next-title' );
		var upNext = url && title
			? '<p class="gg-courses-finish__sub">' + escapeText( ( i18n.upNext || 'Up next: %s' ).replace( '%s', title ) ) + '</p>'
			: '';
		bar.innerHTML = '<span class="gg-courses-finish__icon" aria-hidden="true">✓</span>' +
			'<div class="gg-courses-finish__text"><p class="gg-courses-finish__title">' +
			escapeText( i18n.lessonComplete || i18n.completed || 'Completed' ) + '</p>' + upNext + '</div>';

		if ( upNext ) {
			var next = document.createElement( 'a' );
			next.className = 'gg-courses-button gg-courses-finish__next';
			next.href = url;
			next.innerHTML = escapeText( i18n.nextLesson || 'Next lesson' ) + ' <span aria-hidden="true">→</span>';
			bar.appendChild( next );
		}

		return bar;
	}

	/**
	 * Repaint the progress ring + label.
	 *
	 * @param {number} percent Completion percentage.
	 * @param {string} text    "1 of 27 lessons complete" from the REST payload.
	 */
	function updateRing( percent, text ) {
		var ring = document.querySelector( '.gg-courses-progress__ring' );
		if ( ring ) {
			ring.style.setProperty( '--gg-courses-progress', String( percent ) );
		}
		var pct = document.querySelector( '.gg-courses-progress__pct' );
		if ( pct ) {
			pct.textContent = percent + '%';
		}
		var wrap = document.querySelector( '.gg-courses-progress' );
		if ( wrap ) {
			wrap.setAttribute( 'aria-label', percent + '% complete' );
		}
		// Server-rendered sentence (studio wording + plurals); older payloads lack it.
		var label = document.querySelector( '.gg-courses-progress__label' );
		if ( label && typeof text === 'string' && text ) {
			label.textContent = text;
		}
	}

	/**
	 * Lightweight status announcement (also the error fallback).
	 *
	 * @param {string} message
	 */
	function announce( message ) {
		var region = document.querySelector( '.gg-courses-lesson__actions' );
		if ( ! region ) {
			return;
		}
		var note = region.querySelector( '.gg-courses-lesson__error' );
		if ( ! note ) {
			note = document.createElement( 'span' );
			note.className = 'gg-courses-lesson__error';
			note.setAttribute( 'role', 'alert' );
			region.appendChild( note );
		}
		note.textContent = message;
	}

	// ── Step check-offs ─────────────────────────────────────────────────

	/**
	 * The Done toggle under each video of a multi-video lesson (PlayerView,
	 * when the course has step check-offs on). The toggle flips at once and
	 * the server's answer repaints the lesson's "3 of 8", the nav's "3/8" and
	 * the ring; a failed save flips it back.
	 *
	 * Ticking the LAST step presses the lesson's own Mark complete button —
	 * only when the page offers it enabled, so a watch gate, an interactive
	 * block, a quiz or a live lesson still decides exactly as before. The
	 * server never completes a lesson from a tick (StepChecksController).
	 */
	document.addEventListener( 'click', function ( event ) {
		var toggle = event.target.closest( '[data-gg-step]' );
		if ( ! toggle || toggle.getAttribute( 'aria-busy' ) === 'true' ) {
			return;
		}

		event.preventDefault();
		saveStep( toggle );
	} );

	/**
	 * @param {HTMLButtonElement} toggle
	 */
	function saveStep( toggle ) {
		var article = toggle.closest( '[data-lesson-id]' );
		var lessonId = article ? parseInt( article.getAttribute( 'data-lesson-id' ), 10 ) : 0;
		if ( ! lessonId || ! cfg.stepsUrl ) {
			return;
		}

		var done = toggle.getAttribute( 'aria-pressed' ) !== 'true';
		paintStep( toggle, done );
		toggle.setAttribute( 'aria-busy', 'true' );

		fetch( cfg.stepsUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': cfg.nonce || ''
			},
			body: JSON.stringify( {
				lesson_id: lessonId,
				block_id: toggle.getAttribute( 'data-gg-step' ),
				done: done
			} )
		} )
			.then( function ( response ) {
				if ( ! response.ok ) {
					throw new Error( 'HTTP ' + response.status );
				}
				return response.json();
			} )
			.then( function ( data ) {
				toggle.removeAttribute( 'aria-busy' );
				onStepSaved( data || {} );
			} )
			.catch( function () {
				toggle.removeAttribute( 'aria-busy' );
				paintStep( toggle, ! done );
				announce( i18n.error || 'Could not save — please try again.' );
			} );
	}

	/**
	 * @param {HTMLButtonElement} toggle
	 * @param {boolean}           done
	 */
	function paintStep( toggle, done ) {
		toggle.setAttribute( 'aria-pressed', done ? 'true' : 'false' );
		toggle.classList.toggle( 'is-done', done );
		var box = toggle.querySelector( '.gg-courses-step__box' );
		if ( box ) {
			box.textContent = done ? '✓' : '';
		}
		var label = toggle.querySelector( '.gg-courses-step__label' );
		if ( label ) {
			label.textContent = done ? ( i18n.done || 'Done' ) : ( i18n.markDone || 'Mark done' );
		}
	}

	/**
	 * Repaint from the `/steps` response, and complete the lesson when the
	 * last step was just ticked.
	 *
	 * @param {Object} data { done, steps_done, steps_total, all_done, summary, percent, label }
	 */
	function onStepSaved( data ) {
		var done = parseInt( data.steps_done, 10 ) || 0;
		var total = parseInt( data.steps_total, 10 ) || 0;

		var summary = document.querySelector( '[data-gg-steps-summary]' );
		if ( summary ) {
			var text = summary.querySelector( '.gg-courses-lesson__steps-text' );
			if ( text && typeof data.summary === 'string' ) {
				text.textContent = data.summary;
			}
			var bar = summary.querySelector( '.gg-courses-lesson__steps-bar > span' );
			if ( bar && total > 0 ) {
				bar.style.width = Math.round( 100 * Math.min( done, total ) / total ) + '%';
			}
		}

		var navLesson = document.querySelector( '.gg-courses-nav__lesson.is-current' );
		if ( navLesson && ! navLesson.classList.contains( 'is-complete' ) ) {
			paintNavSteps( navLesson, done, total );
		}

		if ( typeof data.percent === 'number' ) {
			updateRing( data.percent, data.label );
		}

		if ( data.done && data.all_done ) {
			var button = document.querySelector( '[data-gather-grove-courses-complete]' );
			if ( button && ! button.disabled ) {
				markComplete( button );
			}
		}
	}

	/**
	 * The nav's "3/8" beside the current lesson; gone again at 0.
	 *
	 * @param {Element} navLesson
	 * @param {number}  done
	 * @param {number}  total
	 */
	function paintNavSteps( navLesson, done, total ) {
		var link = navLesson.querySelector( 'a' );
		var badge = navLesson.querySelector( '.gg-courses-nav__steps' );
		if ( done <= 0 ) {
			if ( badge ) {
				badge.remove();
			}
			return;
		}
		if ( ! badge && link ) {
			badge = document.createElement( 'span' );
			badge.className = 'gg-courses-nav__steps';
			// The duration badge makes way, as it does in the server markup.
			var duration = link.querySelector( '.gg-courses-nav__duration' );
			if ( duration ) {
				duration.remove();
			}
			link.appendChild( badge );
		}
		if ( badge ) {
			badge.textContent = done + '/' + total;
		}
	}

	// ── Collapsible modules ──────────────────────────────────────────────

	/**
	 * Which modules the member has collapsed, as `{ "course:module": 1 }`.
	 * Only collapsed ones are stored, because open is the default — so a member
	 * who never touches this stores nothing at all.
	 */
	var MODULES_KEY = 'ggCourses.modules';

	/**
	 * Entries to keep. Modules per course are few, but a member working through a
	 * large catalogue would otherwise accumulate them forever. Object key order is
	 * insertion order, so dropping from the front drops the least recently added.
	 */
	var MODULES_LIMIT = 400;

	/**
	 * Restore collapse state, and keep it up to date as the member toggles.
	 *
	 * The markup ships every module `open` (see PlayerView::module_open_tag), so
	 * this only ever closes things — which is what makes the whole feature
	 * progressive enhancement. If this never runs, the nav behaves exactly as it
	 * did before it existed.
	 */
	function restoreModules() {
		var nav = document.querySelector( '.gg-courses-nav[data-gg-course]' );
		if ( ! nav ) {
			return;
		}

		var course = nav.getAttribute( 'data-gg-course' ) || '0';
		var stored = readModules();

		var modules = nav.querySelectorAll( '[data-gg-module]' );
		for ( var i = 0; i < modules.length; i++ ) {
			bindModule( modules[ i ], course, stored );
		}
	}

	/**
	 * @param {HTMLDetailsElement}  module
	 * @param {string}              course
	 * @param {Object}              stored
	 */
	function bindModule( module, course, stored ) {
		var key = course + ':' + ( module.getAttribute( 'data-gg-module' ) || '' );

		// The module holding the lesson being read stays open regardless of what
		// was stored. Collapsing the thing you are currently looking at is not a
		// preference worth honoring on arrival — and the member can still close it
		// by hand once they are here.
		var holdsCurrent = !! module.querySelector( '.gg-courses-nav__lesson.is-current' );

		if ( stored[ key ] && ! holdsCurrent ) {
			module.open = false;
		}

		module.addEventListener( 'toggle', function () {
			var all = readModules();

			if ( module.open ) {
				delete all[ key ];
			} else {
				all[ key ] = 1;
			}

			var keys = Object.keys( all );
			for ( var i = 0; i < keys.length - MODULES_LIMIT; i++ ) {
				delete all[ keys[ i ] ];
			}

			writeModules( all );
		} );
	}

	/**
	 * @return {Object} The stored collapse map, `{}` when unreadable.
	 */
	function readModules() {
		try {
			var raw = window.localStorage.getItem( MODULES_KEY );
			var parsed = raw ? JSON.parse( raw ) : null;
			return ( parsed && typeof parsed === 'object' ) ? parsed : {};
		} catch ( e ) {
			// localStorage throws outright in Safari private browsing and wherever
			// site data is blocked. A forgotten preference is not worth breaking
			// navigation over.
			return {};
		}
	}

	/**
	 * @param {Object} value
	 */
	function writeModules( value ) {
		try {
			window.localStorage.setItem( MODULES_KEY, JSON.stringify( value ) );
		} catch ( e ) {
			// Quota, private mode, or storage disabled — see readModules().
		}
	}

	// ── Sidebar scroll ───────────────────────────────────────────────────

	/**
	 * Bring the current lesson into view inside the nav's own scroll box.
	 *
	 * The nav scrolls independently of the page (player.css), so on Week 9 of a
	 * long course the highlighted lesson would otherwise sit below the fold of
	 * the sidebar. Only the nav's scrollTop moves — never scrollIntoView(), which
	 * would also scroll the page away from the lesson the member just opened.
	 * Runs after restoreModules(), because closing modules moves everything.
	 *
	 * Measured against the part of the nav that is actually on screen: on
	 * arrival the page is at the top, the sidebar has not stuck yet, and the
	 * bottom of the nav (sized for its stuck position) is below the fold — on
	 * chakrabreathing a late lesson "revealed" against clientHeight landed there.
	 */
	function revealCurrentLesson() {
		var nav = document.querySelector( '.gg-courses-player__sidebar > .gg-courses-nav' );
		var current = nav && nav.querySelector( '.gg-courses-nav__lesson.is-current' );
		if ( ! current || nav.scrollHeight <= nav.clientHeight ) {
			return;
		}

		var navTop = nav.getBoundingClientRect().top;
		var visible = Math.min( nav.clientHeight, window.innerHeight - navTop );
		if ( visible <= 0 ) {
			return;
		}

		var top = current.getBoundingClientRect().top - navTop + nav.scrollTop;
		var bottom = top + current.offsetHeight;
		if ( top >= nav.scrollTop && bottom <= nav.scrollTop + visible ) {
			return;
		}

		// A third of the way down the visible part, so the lessons just before
		// it stay in view too.
		nav.scrollTop = Math.max( 0, top - visible / 3 );
	}

	/**
	 * Fit the sticky sidebar to the screen space below it.
	 *
	 * player.css caps the sidebar at the viewport minus its STUCK offset, which
	 * is right once it has stuck — but until the page scrolls past the theme's
	 * header and the course title, the sidebar starts lower, and that cap put
	 * the bottom of the lesson list below the fold (~140px on chakrabreathing).
	 * CSS cannot know where the sidebar starts, so while it is still moving we
	 * size it here; once stuck, the value stops changing and nothing is written.
	 * Under 860px the sidebar is not sticky and the CSS lets it grow.
	 */
	var sidebar = null;
	var bottomGap = null;
	var fitQueued = false;

	function fitSidebar() {
		fitQueued = false;
		var style = window.getComputedStyle( sidebar );
		if ( 'sticky' !== style.position ) {
			sidebar.style.maxHeight = '';
			return;
		}

		var stuckTop = parseFloat( style.top ) || 0;
		if ( null === bottomGap ) {
			// The CSS cap is viewport - stuck top - gap; recover the gap from it
			// (once, before any inline height) so the fitted sidebar keeps the
			// same breathing room at the bottom. Read lazily: a page opened
			// under 860px has no sticky sidebar to measure until it widens.
			bottomGap = Math.max( 0, window.innerHeight - stuckTop - ( parseFloat( style.maxHeight ) || window.innerHeight ) );
		}

		// Above its stuck offset means the player's end is pushing it off the
		// top. Growing it then would lengthen a short lesson's page while the
		// member scrolls it, so leave it as it is.
		var top = sidebar.getBoundingClientRect().top;
		if ( top < stuckTop - 1 ) {
			return;
		}

		var room = Math.max( 0, Math.round( window.innerHeight - Math.max( top, stuckTop ) - bottomGap ) ) + 'px';
		if ( sidebar.style.maxHeight !== room ) {
			sidebar.style.maxHeight = room;
		}
	}

	function queueFit() {
		if ( ! fitQueued ) {
			fitQueued = true;
			window.requestAnimationFrame( fitSidebar );
		}
	}

	function bindSidebar() {
		sidebar = document.querySelector( '.gg-courses-player__sidebar' );
		if ( ! sidebar ) {
			return;
		}

		fitSidebar();
		window.addEventListener( 'scroll', queueFit, { passive: true } );
		window.addEventListener( 'resize', queueFit );
	}

	function initNav() {
		restoreModules();
		bindSidebar();
		revealCurrentLesson();
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', initNav );
	} else {
		initNav();
	}

	/**
	 * Escape text for safe innerHTML interpolation.
	 *
	 * @param {string} value
	 * @return {string}
	 */
	function escapeText( value ) {
		var div = document.createElement( 'div' );
		div.textContent = value;
		return div.innerHTML;
	}
} )();
