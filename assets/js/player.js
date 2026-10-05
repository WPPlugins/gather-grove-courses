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
		var status = document.createElement( 'p' );
		status.className = 'gg-courses-lesson__status is-complete';
		status.innerHTML = '<span aria-hidden="true">✓</span> ' + escapeText( i18n.completed || 'Completed' );
		if ( actions && actions.parentNode ) {
			actions.parentNode.replaceChild( status, actions );
		}

		var navLesson = document.querySelector( '.gg-courses-nav__lesson.is-current' );
		if ( navLesson ) {
			navLesson.classList.add( 'is-complete' );
			var check = navLesson.querySelector( '.gg-courses-nav__check' );
			if ( check ) {
				check.textContent = '✓';
			}
		}

		if ( data && typeof data.percent === 'number' ) {
			updateRing( data.percent, data.label );
		}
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

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', restoreModules );
	} else {
		restoreModules();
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
