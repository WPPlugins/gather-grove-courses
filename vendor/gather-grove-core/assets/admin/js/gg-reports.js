/**
 * gg-reports — the Reports hub (reports-hub spec §4.9).
 *
 *  - The date bar: choosing a preset applies it; "Custom range" opens the
 *    two date fields instead.
 *  - The location switcher applies on change.
 *  - Tooltips: the "?" buttons toggle on click or tap; Escape closes. A tip
 *    opens above its "?" (CSS) and is flipped to anchor on its right edge
 *    when it would run off the viewport.
 *  - Lazy sections: a card the server left as a placeholder loads its body
 *    from GET gather-grove/core/v1/reports/sections/{id} when it scrolls into
 *    view. 🚨 Single-flight (ecosystem-conventions §5.1): ONE request at a
 *    time for the whole page, queued in page order, never aborted and
 *    re-fired. The one abort is a hard 20-second timeout. A 429 waits and
 *    retries with a doubling pause; any other failure shows a retry button.
 *  - Charts mount through window.ggChart, including in lazy bodies.
 *  - "Export PNG" downloads the section's chart.
 *
 * The REST body carries server-rendered, escaped HTML (Reports\Renderer), so
 * this script never formats a number itself.
 */
( function () {
	'use strict';

	var config = window.ggReportsConfig || {};
	var i18n = config.i18n || {};
	// 0.83.0: the fallbacks below translate too (wp-i18n + core's JSON), for
	// the page that prints the hub without its config. Identity without wp.i18n.
	var __ = window.wp && window.wp.i18n ? window.wp.i18n.__ : function ( text ) {
		return text;
	};

	var TIMEOUT_MS = 20000;
	var BACKOFF_START_MS = 1000;
	var BACKOFF_MAX_MS = 10000;

	var queue = [];
	var inFlight = false;
	var backoff = BACKOFF_START_MS;
	var stats = { sent: 0, aborted: 0, peak: 0, active: 0 };

	function root() {
		return document.querySelector( '.gg-reports' );
	}

	/* -------------------------------------------------------------- *
	 * Date bar + location switcher
	 * -------------------------------------------------------------- */

	function submit( form ) {
		if ( 'function' === typeof form.requestSubmit ) {
			form.requestSubmit();
		} else {
			form.submit();
		}
	}

	function initRange( scope ) {
		Array.prototype.forEach.call( scope.querySelectorAll( '[data-gg-reports-range]' ), function ( form ) {
			var select = form.querySelector( 'select[name="range"]' );
			var custom = form.querySelector( '[data-gg-reports-custom]' );
			if ( ! select ) {
				return;
			}
			select.addEventListener( 'change', function () {
				if ( 'custom' === select.value ) {
					if ( custom ) {
						custom.hidden = false;
						var first = custom.querySelector( 'input' );
						if ( first ) {
							first.focus();
						}
					}
					return;
				}
				if ( custom ) {
					custom.hidden = true;
				}
				submit( form );
			} );
		} );

		Array.prototype.forEach.call( scope.querySelectorAll( '[data-gg-reports-autosubmit]' ), function ( form ) {
			var hide = form.querySelector( '[data-gg-reports-js-hide]' );
			if ( hide ) {
				hide.hidden = true;
			}
			Array.prototype.forEach.call( form.querySelectorAll( 'select' ), function ( select ) {
				select.addEventListener( 'change', function () {
					submit( form );
				} );
			} );
		} );
	}

	/* -------------------------------------------------------------- *
	 * Tooltips
	 * -------------------------------------------------------------- */

	/**
	 * Keep a shown tooltip inside the viewport: anchor it on the right of
	 * its "?" when the default (left) anchor would run off-screen.
	 */
	function placeTip( tip ) {
		if ( ! tip || ! tip.getBoundingClientRect ) {
			return;
		}
		tip.classList.remove( 'is-end' );
		var rect = tip.getBoundingClientRect();
		var width = window.innerWidth || document.documentElement.clientWidth || 0;
		if ( width > 0 && rect.right > width - 8 ) {
			tip.classList.add( 'is-end' );
		}
	}

	function tipFor( button ) {
		return button ? document.getElementById( button.getAttribute( 'aria-controls' ) ) : null;
	}

	function onHover( event ) {
		var target = event.target;
		var help = target && target.closest ? target.closest( '[data-gg-reports-help]' ) : null;
		if ( help ) {
			placeTip( tipFor( help ) );
		}
	}

	function closeTips( except ) {
		Array.prototype.forEach.call( document.querySelectorAll( '[data-gg-reports-help][aria-expanded="true"]' ), function ( button ) {
			if ( button === except ) {
				return;
			}
			button.setAttribute( 'aria-expanded', 'false' );
			var tip = document.getElementById( button.getAttribute( 'aria-controls' ) );
			if ( tip ) {
				tip.hidden = true;
			}
		} );
	}

	function onClick( event ) {
		var target = event.target;
		if ( ! target || ! target.closest ) {
			return;
		}

		var help = target.closest( '[data-gg-reports-help]' );
		if ( help ) {
			event.preventDefault();
			var open = 'true' !== help.getAttribute( 'aria-expanded' );
			closeTips( help );
			help.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
			var tip = tipFor( help );
			if ( tip ) {
				tip.hidden = ! open;
				if ( open ) {
					placeTip( tip );
				}
			}
			return;
		}
		closeTips( null );

		var png = target.closest( '[data-gg-chart-png]' );
		if ( png ) {
			event.preventDefault();
			var section = png.closest( '[data-gg-report-section]' );
			var canvas = section ? section.querySelector( 'canvas[data-gg-chart]' ) : null;
			if ( canvas && window.ggChart ) {
				window.ggChart.toPng( canvas, png.getAttribute( 'data-gg-chart-png' ) );
			}
			return;
		}

		var retry = target.closest( '[data-gg-report-retry]' );
		if ( retry ) {
			event.preventDefault();
			var body = retry.closest( '[data-gg-report-body]' );
			if ( body ) {
				enqueue( body );
			}
		}
	}

	function onKey( event ) {
		if ( 'Escape' === event.key ) {
			closeTips( null );
		}
	}

	/* -------------------------------------------------------------- *
	 * Lazy sections — single-flight
	 * -------------------------------------------------------------- */

	function enqueue( body ) {
		if ( ! body || body.getAttribute( 'data-gg-report-state' ) === 'queued' ) {
			return;
		}
		body.setAttribute( 'data-gg-report-state', 'queued' );
		body.setAttribute( 'aria-busy', 'true' );
		queue.push( body );
		pump();
	}

	function pump() {
		if ( inFlight || ! queue.length ) {
			return;
		}
		load( queue.shift() );
	}

	function finish() {
		inFlight = false;
		stats.active--;
		pump();
	}

	function showError( body ) {
		body.classList.remove( 'is-loading' );
		body.setAttribute( 'aria-busy', 'false' );
		body.setAttribute( 'data-gg-report-state', 'error' );
		body.innerHTML = '';
		var p = document.createElement( 'p' );
		p.className = 'gg-reports-empty gg-reports-empty--error';
		p.textContent = i18n.error || __( 'This report could not load. Try again in a moment.', 'gather-grove-core' );
		var button = document.createElement( 'button' );
		button.type = 'button';
		button.className = 'button button-small';
		button.setAttribute( 'data-gg-report-retry', '' );
		button.textContent = i18n.retry || __( 'Try again', 'gather-grove-core' );
		body.appendChild( p );
		body.appendChild( button );
	}

	function load( body ) {
		var id = body.getAttribute( 'data-gg-report-id' );
		var params = body.getAttribute( 'data-gg-report-params' ) || '';
		// With plain permalinks rest_url() is `…/index.php?rest_route=/…/`, so
		// the query string joins with '&' (0.76.2; '?' made every lazy section 404).
		var base = ( config.restUrl || '' ) + 'reports/sections/' + encodeURIComponent( id );
		var url = base + ( params ? ( -1 === base.indexOf( '?' ) ? '?' : '&' ) + params : '' );

		inFlight = true;
		stats.sent++;
		stats.active++;
		stats.peak = Math.max( stats.peak, stats.active );
		body.setAttribute( 'data-gg-report-state', 'loading' );

		var controller = 'function' === typeof window.AbortController ? new window.AbortController() : null;
		var timer = setTimeout( function () {
			// The one legitimate abort: a hard timeout, so a hung request
			// cannot end the page's loading for good.
			if ( controller ) {
				stats.aborted++;
				controller.abort();
			}
		}, TIMEOUT_MS );

		window
			.fetch( url, {
				credentials: 'same-origin',
				headers: { 'X-WP-Nonce': config.nonce || '', Accept: 'application/json' },
				signal: controller ? controller.signal : undefined,
			} )
			.then( function ( response ) {
				clearTimeout( timer );
				if ( 429 === response.status ) {
					// Slow down, then try the same card again (first in line).
					var wait = backoff;
					backoff = Math.min( backoff * 2, BACKOFF_MAX_MS );
					body.setAttribute( 'data-gg-report-state', 'queued' );
					setTimeout( function () {
						queue.unshift( body );
						finish();
					}, wait );
					return null;
				}
				if ( ! response.ok ) {
					throw new Error( 'HTTP ' + response.status );
				}
				return response.json().then( function ( json ) {
					backoff = BACKOFF_START_MS;
					body.innerHTML = json && 'string' === typeof json.html ? json.html : '';
					body.classList.remove( 'is-loading' );
					body.removeAttribute( 'data-gg-report-lazy' );
					body.setAttribute( 'aria-busy', 'false' );
					body.setAttribute( 'data-gg-report-state', 'done' );
					try {
						if ( window.ggChart ) {
							window.ggChart.mountAll( body );
						}
					} catch ( e ) {
						// A chart that cannot draw leaves its accessible table.
					}
					finish();
				} );
			} )
			.catch( function () {
				clearTimeout( timer );
				showError( body );
				finish();
			} );
	}

	function initLazy( scope ) {
		var bodies = scope.querySelectorAll( '[data-gg-report-lazy]' );
		if ( ! bodies.length ) {
			return;
		}

		if ( 'function' !== typeof window.IntersectionObserver ) {
			Array.prototype.forEach.call( bodies, enqueue );
			return;
		}

		var observer = new window.IntersectionObserver(
			function ( entries ) {
				entries.forEach( function ( entry ) {
					if ( entry.isIntersecting ) {
						observer.unobserve( entry.target );
						enqueue( entry.target );
					}
				} );
			},
			{ rootMargin: '200px 0px' }
		);
		Array.prototype.forEach.call( bodies, function ( body ) {
			observer.observe( body );
		} );
	}

	/* -------------------------------------------------------------- *
	 * Boot
	 * -------------------------------------------------------------- */

	function init() {
		var scope = root();
		if ( ! scope ) {
			return;
		}
		initRange( scope );
		if ( window.ggChart ) {
			window.ggChart.mountAll( scope );
		}
		initLazy( scope );
	}

	document.addEventListener( 'click', onClick );
	document.addEventListener( 'keydown', onKey );
	document.addEventListener( 'mouseover', onHover );
	document.addEventListener( 'focusin', onHover );

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}

	window.ggReports = {
		enqueue: enqueue,
		init: init,
		stats: stats,
		queueLength: function () {
			return queue.length;
		},
	};
} )();
